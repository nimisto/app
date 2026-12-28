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
use App\Service\NsGroupService;
use App\Service\PublicIdService;
use App\Service\ReverseDnsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Panel UI for creating reverse (PTR) zones from an IP, at
 * `/zones/reverse/create`: the form and its submission handler. Delegates to
 * ReverseDnsService; input/creation errors re-render the form, success redirects
 * to the new zone.
 *
 * @see ReverseDnsService computes the reverse zone and creates it
 * @see ZoneController the zone-level UI
 */
class ReverseDnsController extends AbstractController
{
    public function __construct(
        private ReverseDnsService $reverseDnsService,
        private NsGroupService $nsGroupService,
        private PublicIdService $publicIdService,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Render the create-reverse-zone form. A user with no available NS group
     * is redirected back to the zone list with a warning rather than shown an
     * empty selector that would fail on submit. The NS-group selector offers only
     * the groups the user may use (admins: all active), matching what
     * ZoneService will accept, and the zone-size selector offers exactly the
     * prefix lengths ReverseDnsService accepts for either family, together with
     * the family of each so the form can narrow the list to the address typed.
     */
    #[Route('/zones/reverse/create', name: 'reverse_zone_create', methods: ['GET'])]
    public function create(): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $nsGroups = $this->nsGroupService->getAvailableForUser($user);

        // Same guard as Dns/ZoneController::create(): without it the form renders
        // an empty selector and the submit then 500s on the no-group \RuntimeException.
        if ($nsGroups === []) {
            $this->addFlash('warning', 'zone.creation_unavailable');

            return $this->redirectToRoute('zone_list');
        }

        return $this->render('dns/reverse_create.html.twig', [
            'ns_groups' => $nsGroups,
            'prefix_lengths' => $this->reverseDnsService->allPrefixLengths(),
            'prefix_families' => $this->reverseDnsService->prefixLengthFamilies(),
            'errors' => [],
            'form' => [],
        ]);
    }

    /**
     * Handle the create-reverse-zone submission. Validates CSRF
     * (`reverse_zone_create`), the `ip_address`, and the
     * optional `prefix_length` (which must be one the IP's family allows – the
     * authoritative check lives in ReverseDnsService), with an optional
     * `ns_group_id`; then delegates to ReverseDnsService::createReverseZone().
     * Duplicate / exists-on-server / blacklisted / cross-user-conflict /
     * invalid-prefix errors re-render the form with a field error, an
     * `ns_group_id` the user's user group is not entitled to re-renders it with an
     * `ns_group_id` field error (the authoritative check lives in ZoneService),
     * and quota / PowerDNS / no-group-at-all errors redirect back with a flash.
     * On success redirects to the new zone's `zone_show`.
     */
    #[Route('/zones/reverse/create', name: 'reverse_zone_store', methods: ['POST'])]
    public function store(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('reverse_zone_create', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('reverse_zone_create');
        }

        $ipAddress = trim($request->getPayload()->getString('ip_address'));
        $nsGroupIdRaw = $request->getPayload()->getString('ns_group_id');
        $nsGroupId = $nsGroupIdRaw !== '' ? (int) $nsGroupIdRaw : null;
        $nsGroupId = $nsGroupId !== null && $nsGroupId > 0 ? $nsGroupId : null;
        $prefixLengthRaw = $request->getPayload()->getString('prefix_length');
        $prefixLength = $prefixLengthRaw !== '' ? (int) $prefixLengthRaw : null;
        $prefixLength = $prefixLength !== null && $prefixLength > 0 ? $prefixLength : null;

        // Computed once and captured by the closure: every re-render must offer
        // exactly the groups ZoneService will accept, or the form can present a
        // choice the create then rejects.
        $nsGroups = $this->nsGroupService->getAvailableForUser($user);
        $prefixLengths = $this->reverseDnsService->allPrefixLengths();
        $prefixFamilies = $this->reverseDnsService->prefixLengthFamilies();

        $renderForm = function (array $errors) use ($nsGroups, $prefixLengths, $prefixFamilies, $ipAddress, $nsGroupId, $prefixLength): Response {
            return $this->render('dns/reverse_create.html.twig', [
                'ns_groups' => $nsGroups,
                'prefix_lengths' => $prefixLengths,
                'prefix_families' => $prefixFamilies,
                'errors' => $errors,
                'form' => [
                    'ip_address' => $ipAddress,
                    'ns_group_id' => $nsGroupId,
                    'prefix_length' => $prefixLength,
                ],
            ]);
        };

        if ($ipAddress === '' || !filter_var($ipAddress, \FILTER_VALIDATE_IP)) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['ip_address' => 'reverse.error.ip_required']);
        }

        // After the IP, because the allowed set depends on the address family.
        if ($prefixLength !== null && !in_array($prefixLength, $this->reverseDnsService->allowedPrefixLengths($ipAddress), true)) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['prefix_length' => 'reverse.error.prefix_invalid']);
        }

        try {
            $zoneId = $this->reverseDnsService->createReverseZone($user, $ipAddress, $nsGroupId, $prefixLength);
        } catch (QuotaExceededException $e) {
            $this->addFlash('error', $this->translator->trans('error.quota_exceeded', [
                '%limit%' => $e->getLimit(),
                '%resource%' => $e->getResource(),
            ]));

            return $this->redirectToRoute('reverse_zone_create');
        } catch (DomainBlacklistedException) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['ip_address' => 'zone.error.domain_blacklisted']);
        } catch (ZoneAlreadyExistsException) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['ip_address' => 'zone.error.already_exists']);
        } catch (DomainConflictException) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['ip_address' => 'zone.error.domain_conflict']);
        } catch (ZoneExistsOnServerException $e) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['ip_address' => $this->translator->trans('zone.error.exists_on_server', [
                '%server%' => $e->getServerHostname(),
            ])]);
        } catch (PowerDnsException) {
            $this->addFlash('error', 'zone.error.creation_failed');

            return $this->redirectToRoute('reverse_zone_create');
        } catch (\InvalidArgumentException) {
            // Belt and braces behind the explicit prefix validation above: the
            // service is the authoritative validator and throws this itself.
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['prefix_length' => 'reverse.error.prefix_invalid']);
        } catch (NsGroupUnavailableException) {
            // Before the \RuntimeException catch: it is a subclass, and PHP matches
            // the first branch that fits. This action had no catch for it at all,
            // so an unentitled group id escaped it and rendered a 500.
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['ns_group_id' => 'zone.error.ns_group_unavailable']);
        } catch (\RuntimeException) {
            $this->addFlash('error', 'zone.error.creation_failed');

            return $this->redirectToRoute('reverse_zone_create');
        }

        $this->addFlash('success', 'reverse.created');

        return $this->redirectToRoute('zone_show', ['publicId' => $this->publicIdService->encode('zone', $zoneId)]);
    }
}
