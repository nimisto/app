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
use App\Service\ZoneImportService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Panel UI for importing a BIND zone file, at `/zones/import`: the upload form
 * and its submission handler. Rate-limits the (heavy) import, accepts an uploaded
 * file or pasted text, and delegates to ZoneImportService. Input/import errors
 * re-render the form; on success redirects to the new zone.
 *
 * @see ZoneImportService parses and imports the zone file
 * @see ZoneController the zone-level UI
 */
class ZoneImportController extends AbstractController
{
    /** How many of the lines that were not imported the message names. */
    private const SHOWN_ERRORS = 5;

    public function __construct(
        private ZoneImportService $zoneImportService,
        private NsGroupService $nsGroupService,
        private PublicIdService $publicIdService,
        private TranslatorInterface $translator,
        private RateLimiterFactory $zoneImportLimiter,
    ) {
    }

    /**
     * Render the import form. A user with no available NS group is redirected back
     * to the zone list with a warning rather than shown an empty selector that
     * would fail on submit. The NS-group selector offers only the groups the user
     * may use (admins: all active), matching what ZoneService will accept.
     */
    #[Route('/zones/import', name: 'zone_import', methods: ['GET'])]
    public function show(): Response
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

        return $this->render('dns/zone_import.html.twig', [
            'ns_groups' => $nsGroups,
            'errors' => [],
            'form' => [],
        ]);
    }

    /**
     * Handle the import submission. Checks CSRF (`zone_import`),
     * and the per-user rate limit, then reads the zone source from an uploaded
     * file (size/extension-checked, max 2 MB) or the `zone_content` textarea,
     * with `domain_name` and `ns_group_id` overrides. Delegates to
     * ZoneImportService::importZone(); duplicate / exists-on-server / blacklisted /
     * cross-user-conflict / invalid-domain errors re-render the form with a
     * `domain_name` field error, an `ns_group_id` the user's user group is not
     * entitled to re-renders it with an `ns_group_id` field error (the
     * authoritative check lives in ZoneService), and quota / PowerDNS /
     * no-group-at-all errors redirect back with a flash. On success redirects to
     * the new zone's `zone_show` (with a partial-errors note when some records
     * failed).
     */
    #[Route('/zones/import', name: 'zone_import_process', methods: ['POST'])]
    public function process(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('zone_import', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('zone_import');
        }

        // Throttle bulk import – heavy parse + many PowerDNS API calls.
        if (!$this->zoneImportLimiter->create('zone_import_' . $user->getId())->consume()->isAccepted()) {
            $this->addFlash('error', 'common.rate_limit_exceeded');

            return $this->redirectToRoute('zone_import');
        }

        $domainOverride = trim($request->getPayload()->getString('domain_name'));
        $domainOverride = $domainOverride !== '' ? $domainOverride : null;
        $nsGroupIdRaw = $request->getPayload()->getString('ns_group_id');
        $nsGroupId = $nsGroupIdRaw !== '' ? (int) $nsGroupIdRaw : null;
        $nsGroupId = $nsGroupId !== null && $nsGroupId > 0 ? $nsGroupId : null;

        $zoneContent = '';

        // Check for file upload first
        $uploadedFile = $request->files->get('zone_file');
        if ($uploadedFile !== null && $uploadedFile->isValid()) {
            if ($uploadedFile->getSize() > 2 * 1024 * 1024) {
                $this->addFlash('error', $this->translator->trans('zone.import.file_too_large'));

                return $this->redirectToRoute('zone_import');
            }

            $allowedExtensions = ['txt', 'zone', 'bind', 'db', 'conf', ''];
            $extension = strtolower($uploadedFile->getClientOriginalExtension());
            if (!in_array($extension, $allowedExtensions, true)) {
                $this->addFlash('error', $this->translator->trans('zone.import.invalid_file_type'));

                return $this->redirectToRoute('zone_import');
            }

            $zoneContent = file_get_contents($uploadedFile->getPathname());
            if ($zoneContent === false) {
                $zoneContent = '';
            }
        }

        // Fall back to textarea content
        if ($zoneContent === '') {
            $zoneContent = $request->getPayload()->getString('zone_content');
        }

        // Computed once and captured by the closure: every re-render must offer
        // exactly the groups ZoneService will accept, or the form can present a
        // choice the import then rejects.
        $nsGroups = $this->nsGroupService->getAvailableForUser($user);

        $renderForm = function (array $errors) use ($nsGroups, $domainOverride, $nsGroupId, $zoneContent): Response {
            return $this->render('dns/zone_import.html.twig', [
                'ns_groups' => $nsGroups,
                'errors' => $errors,
                'form' => [
                    'domain_name' => $domainOverride ?? '',
                    'ns_group_id' => $nsGroupId,
                    'zone_content' => $zoneContent,
                ],
            ]);
        };

        if (trim($zoneContent) === '') {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['zone_content' => 'zone.import.error.content_required']);
        }

        try {
            $result = $this->zoneImportService->importZone($user, $zoneContent, $domainOverride, $nsGroupId);
        } catch (QuotaExceededException $e) {
            $this->addFlash('error', $this->translator->trans('error.quota_exceeded', [
                '%limit%' => $e->getLimit(),
                '%resource%' => $e->getResource(),
            ]));

            return $this->redirectToRoute('zone_import');
        } catch (DomainBlacklistedException) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['domain_name' => 'zone.error.domain_blacklisted']);
        } catch (ZoneAlreadyExistsException) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['domain_name' => 'zone.error.already_exists']);
        } catch (DomainConflictException) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['domain_name' => 'zone.error.domain_conflict']);
        } catch (ZoneExistsOnServerException $e) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['domain_name' => $this->translator->trans('zone.error.exists_on_server', [
                '%server%' => $e->getServerHostname(),
            ])]);
        } catch (\InvalidArgumentException) {
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['domain_name' => 'zone.import.error.domain_required']);
        } catch (PowerDnsException) {
            $this->addFlash('error', 'zone.error.creation_failed');

            return $renderForm([]);
        } catch (NsGroupUnavailableException) {
            // Before the \RuntimeException catch: it is a subclass, and PHP matches
            // the first branch that fits.
            $this->addFlash('error', 'common.validation_failed');

            return $renderForm(['ns_group_id' => 'zone.error.ns_group_unavailable']);
        } catch (\RuntimeException) {
            // "No NS group available at all" reaches here; without it the import
            // 500s, because ExceptionSubscriber only maps /api paths.
            $this->addFlash('error', 'zone.error.creation_failed');

            return $this->redirectToRoute('zone_import');
        }

        $message = $this->translator->trans('zone.import.success', [
            '%count%' => $result['records_imported'],
        ]);

        if ($result['errors'] !== []) {
            $message .= ' ' . $this->translator->trans('zone.import.partial_errors', [
                '%count%' => count($result['errors']),
            ]);
            $message .= ' ' . implode(' · ', array_slice($result['errors'], 0, self::SHOWN_ERRORS));
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('zone_show', ['publicId' => $this->publicIdService->encode('zone', (int) $result['zone_id'])]);
    }
}
