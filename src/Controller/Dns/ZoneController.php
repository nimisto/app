<?php

declare(strict_types=1);

namespace App\Controller\Dns;

use App\Entity\User;
use App\Exception\DomainBlacklistedException;
use App\Exception\DomainConflictException;
use App\Exception\NsGroupUnavailableException;
use App\Exception\PowerDnsException;
use App\Exception\QuotaExceededException;
use App\Exception\ZoneAlreadyExistsException;
use App\Exception\ZoneExistsOnServerException;
use App\Security\Voter\ZoneVoter;
use App\Service\DnssecService;
use App\Service\NsGroupService;
use App\Service\PublicIdService;
use App\Service\RecordService;
use App\Service\UserGroupService;
use App\Service\ZoneService;
use App\Validator\DomainNameValidator;
use App\Validator\ValidationHelper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Panel UI for a user's DNS zones: the `/zones` route group – list, create,
 * show, clone, delete (single + bulk), slave retransfer, and moving a zone into
 * another NS group. Thin layer: it
 * parses and validates the request, enforces access via ZoneVoter, delegates
 * to ZoneService, and renders Twig / redirects with flash messages. Zone ids
 * travel in URLs as opaque public ids decoded by PublicIdService.
 *
 * @see \App\Service\ZoneService all zone operations
 * @see \App\Security\Voter\ZoneVoter per-zone access / edit authorization
 * @see \App\Service\PublicIdService opaque public-id <-> internal-id mapping
 * @see \App\Controller\Api\V1\ZoneController the same operations over the REST API
 */
class ZoneController extends AbstractController
{
    public function __construct(
        private ZoneService $zoneService,
        private NsGroupService $nsGroupService,
        private RecordService $recordService,
        private DnssecService $dnssecService,
        private UserGroupService $userGroupService,
        private PublicIdService $publicIdService,
        private TranslatorInterface $translator,
        private RateLimiterFactory $zoneNsGroupLimiter,
    ) {
    }

    /**
     * Render the zone list. Reads `page` (int), `search` (free text), and
     * `status` / `type` / `sort` (whitelisted to known values) from the query
     * string. Admins see every user's zones (getAllZones), other users only their
     * own (getZonesForUser); `per_page` is passed as 0 so the service applies the
     * configured default.
     */
    #[Route('/zones', name: 'zone_list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $page = $request->query->getInt('page', 1);
        $search = $request->query->getString('search');
        $search = $search !== '' ? $search : null;
        $statusFilter = $request->query->getString('status');
        $statusFilter = in_array($statusFilter, ['active', 'suspended', 'pending_delete'], true) ? $statusFilter : '';
        $typeFilter = $request->query->getString('type');
        $typeFilter = in_array($typeFilter, ['master', 'slave'], true) ? $typeFilter : '';
        $sort = $request->query->getString('sort', 'newest');
        $sort = in_array($sort, ['newest', 'oldest', 'name_asc', 'name_desc'], true) ? $sort : 'newest';

        if ($user->isAdmin()) {
            $result = $this->zoneService->getAllZones(
                $page,
                0,
                $search,
                $statusFilter !== '' ? $statusFilter : null,
                $typeFilter !== '' ? $typeFilter : null,
                $sort,
            );
        } else {
            $result = $this->zoneService->getZonesForUser(
                $user->getId(),
                $page,
                0,
                $search,
                $statusFilter !== '' ? $statusFilter : null,
                $typeFilter !== '' ? $typeFilter : null,
                $sort,
            );
        }

        // Check if NS groups are available for zone creation
        $canCreateZones = $this->nsGroupService->getAvailableForUser($user) !== [];

        return $this->render('dns/zone_list.html.twig', [
            'zones' => $result['zones'],
            'page' => $result['page'],
            'total_pages' => $result['total_pages'],
            'total' => $result['total'],
            'search' => $search,
            'status_filter' => $statusFilter,
            'type_filter' => $typeFilter,
            'sort' => $sort,
            'is_admin' => $user->isAdmin(),
            'can_create_zones' => $canCreateZones,
        ]);
    }

    /**
     * Render the create-zone form. If no NS group is available to the user,
     * redirects back to the list with a warning. The offered NS groups are the
     * ones the user may actually use (admins: all active), and each group's AXFR
     * source IP is passed alongside it so the form can show, for a slave zone,
     * the address the customer's primary must allow. Offers the slave-zone option
     * only when the user's group grants it (admins always).
     */
    #[Route('/zones/create', name: 'zone_create', methods: ['GET'])]
    public function create(): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        // Get NS groups available to this user based on their user group
        $nsGroups = $this->nsGroupService->getAvailableForUser($user);

        // Redirect if no NS groups available
        if ($nsGroups === []) {
            $this->addFlash('warning', 'zone.creation_unavailable');

            return $this->redirectToRoute('zone_list');
        }

        // Check if slave zones feature is available (admins always have it)
        $hasSlaveZones = $user->isAdmin() || $this->userGroupService->hasFeature($user->getId(), 'slave_zones');

        return $this->render('dns/zone_create.html.twig', [
            'ns_groups' => $nsGroups,
            'ns_group_axfr_ips' => $this->nsGroupAxfrIps($nsGroups),
            'has_slave_zones' => $hasSlaveZones,
            'errors' => [],
            'form' => [],
        ]);
    }

    /**
     * Handle the create-zone form submission. Reads `_csrf_token`, `domain_name`,
     * `ns_group_id`, `zone_type` (master|slave), and `master_ip` from the POST
     * payload; validates CSRF, the slave-zones feature,
     * the domain name, and (for slave zones) a public-range master IP. Delegates
     * to ZoneService::create() / createSlaveZone(); on a domain/blacklist/already-
     * exists/exists-on-server error re-renders the form with field errors, on a
     * quota/PowerDNS/runtime error redirects back with a flash, and on success
     * redirects to `zone_list`. An `ns_group_id` the user's user group is not
     * entitled to re-renders the form with an `ns_group_id` field error; the
     * authoritative check lives in ZoneService, this action only maps it to the
     * form. Every re-render offers the same user-scoped group list as create().
     */
    #[Route('/zones', name: 'zone_store', methods: ['POST'])]
    public function store(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('zone_create', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('zone_create');
        }

        $domainName = trim($request->getPayload()->getString('domain_name'));
        $nsGroupIdRaw = $request->getPayload()->getString('ns_group_id');
        $nsGroupId = $nsGroupIdRaw !== '' ? (int) $nsGroupIdRaw : null;
        $nsGroupId = $nsGroupId !== null && $nsGroupId > 0 ? $nsGroupId : null;
        $zoneType = $request->getPayload()->getString('zone_type', 'master');
        $masterIp = trim($request->getPayload()->getString('master_ip'));

        // Check slave_zones feature for non-admin users
        if ($zoneType === 'slave' && !$user->isAdmin() && !$this->userGroupService->hasFeature($user->getId(), 'slave_zones')) {
            $this->addFlash('warning', 'zone.error.slave_zones_not_available');

            return $this->redirectToRoute('zone_create');
        }

        $errors = $this->validateZoneForm($domainName);

        // Reject private/reserved ranges so a slave master IP cannot point PowerDNS
        // AXFR at internal hosts (loopback, RFC 1918, link-local, etc.).
        if ($zoneType === 'slave' && ($masterIp === '' || !ValidationHelper::isPublicIpAddress($masterIp))) {
            $errors['master_ip'] = 'zone.error.master_ip_invalid';
        }

        $formData = [
            'domain_name' => $domainName,
            'ns_group_id' => $nsGroupId,
            'zone_type' => $zoneType,
            'master_ip' => $masterIp,
        ];

        $hasSlaveZones = $user->isAdmin() || $this->userGroupService->hasFeature($user->getId(), 'slave_zones');

        // Computed once and captured by the closure: every re-render must offer
        // exactly the groups ZoneService will accept, or the form can present a
        // choice that create() then rejects.
        $nsGroups = $this->nsGroupService->getAvailableForUser($user);
        $nsGroupAxfrIps = $this->nsGroupAxfrIps($nsGroups);

        $renderForm = function (array $errors, array $formData) use ($hasSlaveZones, $nsGroups, $nsGroupAxfrIps): Response {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('dns/zone_create.html.twig', [
                'ns_groups' => $nsGroups,
                'ns_group_axfr_ips' => $nsGroupAxfrIps,
                'has_slave_zones' => $hasSlaveZones,
                'errors' => $errors,
                'form' => $formData,
            ]);
        };

        if ($errors !== []) {
            return $renderForm($errors, $formData);
        }

        try {
            if ($zoneType === 'slave') {
                $this->zoneService->createSlaveZone($user, $domainName, $masterIp, $nsGroupId);
            } else {
                $this->zoneService->create($user, $domainName, $nsGroupId);
            }
        } catch (QuotaExceededException $e) {
            $this->addFlash('error', $this->translator->trans('error.quota_exceeded', [
                '%limit%' => $e->getLimit(),
                '%resource%' => $e->getResource(),
            ]));

            return $this->redirectToRoute('zone_create');
        } catch (DomainBlacklistedException) {
            return $renderForm(['domain_name' => 'zone.error.domain_blacklisted'], $formData);
        } catch (ZoneAlreadyExistsException) {
            return $renderForm(['domain_name' => 'zone.error.already_exists'], $formData);
        } catch (DomainConflictException) {
            return $renderForm(['domain_name' => 'zone.error.domain_conflict'], $formData);
        } catch (ZoneExistsOnServerException $e) {
            return $renderForm(
                ['domain_name' => $this->translator->trans('zone.error.exists_on_server', [
                    '%server%' => $e->getServerHostname(),
                ])],
                $formData,
            );
        } catch (PowerDnsException) {
            $this->addFlash('error', 'zone.error.creation_failed');

            return $this->redirectToRoute('zone_create');
        } catch (NsGroupUnavailableException) {
            // Must precede the \RuntimeException catch: it is a subclass, and PHP
            // matches the first branch that fits.
            return $renderForm(['ns_group_id' => 'zone.error.ns_group_unavailable'], $formData);
        } catch (\RuntimeException) {
            $this->addFlash('error', $this->translator->trans('zone.error.creation_failed'));

            return $this->redirectToRoute('zone_create');
        }

        $this->addFlash('success', $this->translator->trans('zone.created', ['%name%' => $domainName]));

        return $this->redirectToRoute('zone_list');
    }

    /**
     * Trigger an AXFR retransfer of a slave zone from its master. Decodes the
     * `publicId` route placeholder, loads the zone, enforces ZoneVoter::ACCESS,
     * and validates the per-zone CSRF token (`zone_retransfer_<publicId>`).
     * Always redirects back to `zone_show` (success or failure flash).
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone does not exist
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not access the zone
     */
    #[Route('/zones/{publicId}/retransfer', name: 'zone_retransfer', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function retransfer(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::ACCESS, $zone);

        if (!$this->isCsrfTokenValid('zone_retransfer_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        try {
            $this->zoneService->retransferZone($id);
            $this->addFlash('success', 'zone.retransfer.success');
        } catch (PowerDnsException) {
            $this->addFlash('error', 'zone.retransfer.failed');
        }

        return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
    }

    /**
     * Render a single zone with its records and DNSSEC status. Decodes the
     * `publicId` placeholder, loads the zone, and enforces ZoneVoter::ACCESS.
     * Records are fetched from PowerDNS via RecordService and sorted by type
     * priority then name; a fetch failure degrades to a flash + empty list.
     * DNSSEC status is read for master zones only. Also passes
     * `ns_group_options` (the NS groups the zone's **owner** may move it into)
     * and `ns_group_axfr_ips` (their AXFR source addresses), which drive the
     * "Change NS group" action and its slave-zone acknowledgement gate. The
     * route has priority -1 so literal sub-routes (create, bulk-delete) win over
     * the `{publicId}` match.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone does not exist
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not access the zone
     */
    #[Route('/zones/{publicId}', name: 'zone_show', methods: ['GET'], requirements: ['publicId' => '[a-zA-Z0-9]+'], priority: -1)]
    public function show(string $publicId): Response
    {
        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::ACCESS, $zone);

        $nameservers = [];
        if ($zone['ns_group_id'] !== null) {
            $servers = $this->nsGroupService->getGroupServers((int) $zone['ns_group_id']);
            $nameservers = array_map(
                fn(array $server): string => $server['hostname'],
                $servers
            );
        }

        $pdnsZoneName = $zone['domain_name'] . '.';
        $records = [];
        $recordTypes = [];
        $fetchFailed = false;

        try {
            $records = $this->recordService->getRecordsForZone($pdnsZoneName);
            $recordTypes = array_values(array_unique(array_map(
                fn(array $r): string => $r['type'],
                $records
            )));
            sort($recordTypes);

            // Sort records: by type priority, then by name
            $typePriority = [
                'SOA' => 0,
                'NS' => 1,
                'A' => 2,
                'AAAA' => 3,
                'CNAME' => 4,
                'MX' => 5,
                'TXT' => 6,
                'SRV' => 7,
                'CAA' => 8,
                'DS' => 9,
                'PTR' => 10,
            ];
            usort($records, function (array $a, array $b) use ($typePriority): int {
                $priorityA = $typePriority[$a['type']] ?? 99;
                $priorityB = $typePriority[$b['type']] ?? 99;

                if ($priorityA !== $priorityB) {
                    return $priorityA <=> $priorityB;
                }

                return strcasecmp($a['short_name'], $b['short_name']);
            });
        } catch (\Throwable) {
            $this->addFlash('error', 'record.error.fetch_failed');
            $fetchFailed = true;
        }

        // Get DNSSEC status for master zones only
        $dnssecEnabled = null;
        if (($zone['type'] ?? 'master') === 'master') {
            try {
                $dnssecStatus = $this->dnssecService->getDnssecStatus($pdnsZoneName);
                $dnssecEnabled = $dnssecStatus['enabled'];
            } catch (\Throwable) {
                // DNSSEC status unavailable, leave as null
            }
        }

        // Slave-transfer warning: an active slave zone that holds no records has
        // not (yet) transferred from its primary - almost always because the
        // customer's primary does not allow zone transfer from this instance's
        // AXFR source addresses. Surface every one of them (IPv4 and IPv6) so the
        // user can fix the allow-transfer ACL on their side: a secondary whose
        // primary is reached over IPv6 transfers from our IPv6, so naming only the
        // IPv4 would send them to write an ACL that cannot match. Suppressed when
        // the record fetch itself failed (the empty list would then be misleading
        // - a fetch-error flash already shows).
        $slaveNotTransferring = false;
        $slaveAxfrSourceIps = [];
        if (($zone['type'] ?? 'master') === 'slave' && !$fetchFailed && ($zone['status'] ?? '') === 'active' && $records === []) {
            $slaveNotTransferring = true;
            if ($zone['ns_group_id'] !== null) {
                $slaveAxfrSourceIps = $this->nsGroupService->getAxfrSourceIps((int) $zone['ns_group_id']);
            }
        }

        $canManageNs = $this->isGranted('ROLE_ADMIN');

        // The groups the zone's OWNER may move it into, so an admin inspecting a
        // customer's zone is offered exactly the customer's choice. The template
        // hides the action entirely below two options.
        $nsGroupOptions = $this->zoneService->getAvailableNsGroupsForZone($id);

        return $this->render('dns/zone_show.html.twig', [
            'zone' => $zone,
            'nameservers' => $nameservers,
            'records' => $records,
            'record_types' => $recordTypes,
            'all_record_types' => $this->recordService->getSupportedTypes(),
            'dnssec_enabled' => $dnssecEnabled,
            'is_admin' => $canManageNs,
            'slave_not_transferring' => $slaveNotTransferring,
            'slave_axfr_source_ips' => $slaveAxfrSourceIps,
            'ns_group_options' => $nsGroupOptions,
            'ns_group_axfr_ips' => $this->nsGroupAxfrIps($nsGroupOptions),
            'ns_group_drain_grace_days' => ZoneService::NS_GROUP_DRAIN_GRACE_DAYS,
        ]);
    }

    /**
     * Move the zone into another NS group. Reads `ns_group_id` and the per-zone
     * CSRF token `zone_ns_group_<publicId>` from the POST body, enforces
     * ZoneVoter::EDIT (owner + active zone; admins bypass the voter, and the
     * service's own active check is what still stops them moving a suspended
     * zone), and throttles to 3 moves per zone per day. The authoritative
     * availability check lives in ZoneService and resolves against the zone's
     * **owner**, not the acting user; this action only maps its refusals to
     * flashes. Always redirects back to `zone_show`.
     *
     * **What a partial failure reports, and why.** syncZoneToPowerDns() swallows
     * per-slave-server failures and returns false only when the master write
     * itself throws. So a failed master write gives the warning flash, the
     * existing `sync_status = failed` banner on the zone page, and an
     * app:dns:sync retry every two minutes, while a single failed slave server
     * is invisible to the customer by design - identical to zone creation - and
     * is the operator's app:dns:reconcile-group job. Do not "fix" this into a
     * per-server report.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone does not exist
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{publicId}/ns-group', name: 'zone_change_ns_group', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function changeNsGroup(string $publicId, Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);

        if (!$this->isCsrfTokenValid('zone_ns_group_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        // Per zone, not per user: an operator moving many zones is legitimate,
        // the same zone bouncing between groups is not.
        if (!$this->zoneNsGroupLimiter->create('zone_ns_group_' . $id)->consume()->isAccepted()) {
            $this->addFlash('error', 'common.rate_limit_exceeded');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        $nsGroupId = (int) $request->request->getString('ns_group_id');

        if ($nsGroupId <= 0) {
            $this->addFlash('error', 'zone.ns_group_change.invalid');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        try {
            $result = $this->zoneService->changeNsGroup($id, $nsGroupId, $user);
        } catch (NsGroupUnavailableException) {
            // Must precede the \RuntimeException catch: it is a subclass, and
            // PHP matches the first branch that fits. Without it this action
            // would answer an HTTP 500, since ExceptionSubscriber maps /api only.
            $this->addFlash('error', 'zone.error.ns_group_unavailable');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (\InvalidArgumentException) {
            $this->addFlash('error', 'zone.ns_group_change.invalid');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (PowerDnsException) {
            $this->addFlash('error', 'zone.ns_group_change.failed');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (\RuntimeException) {
            $this->addFlash('error', 'zone.ns_group_change.failed');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        if ($result['synced']) {
            $this->addFlash('success', 'zone.ns_group_change.success');
        } else {
            $this->addFlash('warning', 'zone.ns_group_change.queued');
        }

        return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
    }

    /**
     * Delete one zone. Decodes the `publicId`, loads the zone, enforces
     * ZoneVoter::EDIT, and validates the per-zone CSRF token
     * (`zone_delete_<publicId>`). On a PowerDNS failure flashes an error and
     * returns to `zone_show`; on success redirects to `zone_list`.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone does not exist
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{publicId}/delete', name: 'zone_delete', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function delete(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);

        if (!$this->isCsrfTokenValid('zone_delete_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        try {
            $this->zoneService->delete($id);
        } catch (PowerDnsException) {
            $this->addFlash('error', 'zone.error.deletion_failed');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        $this->addFlash('success', 'zone.deleted');

        return $this->redirectToRoute('zone_list');
    }

    /**
     * Clone an existing zone under a new domain name. Decodes the `publicId`,
     * loads the source zone, enforces ZoneVoter::EDIT, validates the per-zone
     * CSRF token (`zone_clone_<publicId>`), and the new
     * `domain_name` from the POST body. Delegates to ZoneService::cloneZone();
     * maps quota/already-exists/exists-on-server/blacklist/PowerDNS errors to a
     * flash + redirect to `zone_show`. On success redirects to `zone_list` with
     * a success flash, or a warning flash when records were only partially copied.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone does not exist
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{publicId}/clone', name: 'zone_clone', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function clone(string $publicId, Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);

        if (!$this->isCsrfTokenValid('zone_clone_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        $newDomainName = trim($request->request->getString('domain_name'));

        if ($newDomainName === '' || !DomainNameValidator::isValid($newDomainName)) {
            $this->addFlash('error', 'zone.clone.invalid_domain');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        try {
            $cloneResult = $this->zoneService->cloneZone($id, $newDomainName, $user);
        } catch (QuotaExceededException $e) {
            $this->addFlash('error', $this->translator->trans('error.quota_exceeded', [
                '%limit%' => $e->getLimit(),
                '%resource%' => $e->getResource(),
            ]));

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (ZoneAlreadyExistsException) {
            $this->addFlash('error', 'zone.error.already_exists');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (DomainConflictException) {
            $this->addFlash('error', 'zone.error.domain_conflict');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (ZoneExistsOnServerException $e) {
            $this->addFlash('error', $this->translator->trans('zone.error.exists_on_server', [
                '%server%' => $e->getServerHostname(),
            ]));

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (DomainBlacklistedException) {
            $this->addFlash('error', 'zone.error.domain_blacklisted');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (NsGroupUnavailableException) {
            $this->addFlash('error', 'zone.error.ns_group_unavailable');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (\InvalidArgumentException) {
            // A secondary zone has no records of its own to copy.
            $this->addFlash('error', 'zone.error.creation_failed');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        } catch (PowerDnsException) {
            $this->addFlash('error', 'zone.error.creation_failed');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        if ($cloneResult['records_cloned']) {
            $this->addFlash('success', $this->translator->trans('zone.clone.success', ['%name%' => $newDomainName]));
        } else {
            $this->addFlash('warning', $this->translator->trans('zone.clone.partial', ['%name%' => $newDomainName]));
        }

        return $this->redirectToRoute('zone_list');
    }

    /**
     * Delete several zones at once. Validates the `zone_bulk_delete` CSRF token
     * and reads the `zone_ids` array from the POST body (public ids, with a
     * numeric-id fallback). Each id is decoded, loaded, and silently skipped
     * unless the user is granted ZoneVoter::EDIT; per-zone PowerDNS failures are
     * skipped too. Redirects to `zone_list` reporting the deleted count.
     */
    #[Route('/zones/bulk-delete', name: 'zone_bulk_delete', methods: ['POST'])]
    public function bulkDelete(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('zone_bulk_delete', $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('zone_list');
        }

        /** @var list<string> $zoneIds */
        $zoneIds = $request->request->all('zone_ids');

        if ($zoneIds === []) {
            $this->addFlash('warning', $this->translator->trans('zone.bulk.none_selected'));

            return $this->redirectToRoute('zone_list');
        }

        $deletedCount = 0;

        foreach ($zoneIds as $zoneId) {
            $resolvedId = $this->publicIdService->decode('zone', $zoneId) ?? (ctype_digit($zoneId) ? (int) $zoneId : null);
            if ($resolvedId === null) {
                continue;
            }

            $zone = $this->zoneService->getZoneById($resolvedId);

            if ($zone === null || !$this->isGranted(ZoneVoter::EDIT, $zone)) {
                continue;
            }

            try {
                $this->zoneService->delete($resolvedId);
                $deletedCount++;
            } catch (PowerDnsException) {
                // Skip failed deletions
            }
        }

        $this->addFlash('success', $this->translator->trans('zone.bulk.deleted', ['%count%' => $deletedCount]));

        return $this->redirectToRoute('zone_list');
    }

    /**
     * The AXFR source addresses of each offered NS group, for the create form's
     * slave-zone hint. Groups with no address configured at all are omitted, so
     * the template can tell "no IP configured" from a real address; a group that
     * has both families contributes both, since which one a transfer leaves from
     * follows the primary's own address family.
     *
     * @param list<array<string, mixed>> $nsGroups `ns_groups` rows as returned by NsGroupService::getAvailableForUser()
     * @return array<int, list<string>> group id => AXFR source addresses (IPv4 first, then IPv6)
     */
    private function nsGroupAxfrIps(array $nsGroups): array
    {
        $ips = [];

        foreach ($nsGroups as $group) {
            $groupIps = $this->nsGroupService->getAxfrSourceIps((int) $group['id']);

            if ($groupIps !== []) {
                $ips[(int) $group['id']] = $groupIps;
            }
        }

        return $ips;
    }

    /**
     * Validate the zone-creation domain name.
     *
     * @return array<string, string> field => translation-key map of errors
     *         (empty when valid); keyed by `domain_name`
     */
    private function validateZoneForm(string $domainName): array
    {
        $errors = [];

        if ($domainName === '') {
            $errors['domain_name'] = 'zone.error.name_required';
        } elseif (!DomainNameValidator::isValid($domainName)) {
            $errors['domain_name'] = 'zone.error.name_invalid';
        }

        return $errors;
    }
}
