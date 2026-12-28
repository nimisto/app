<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\NsServerService;
use App\Service\PdnsConfigService;
use App\Service\PublicIdService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Panel UI for authoritative name servers (the PowerDNS backends NS groups draw
 * from): the `/admin/ns-servers` route group – list, create, edit, update,
 * delete, and an AJAX connection test. Thin layer over NsServerService; the list
 * also surfaces the AXFR allow-list / sync status from PdnsConfigService. Server
 * ids travel as opaque public ids (namespace `ns_server`). Operator-only
 * (`^/admin` firewall + `ROLE_ADMIN`).
 *
 * @see \App\Service\NsServerService NS-server CRUD + connection test
 * @see \App\Service\PdnsConfigService AXFR allow-list / PowerDNS config sync
 * @see \App\Service\PublicIdService opaque public-id <-> internal-id mapping
 */
#[IsGranted('ROLE_ADMIN')]
class NsServerController extends AbstractController
{
    public function __construct(
        private NsServerService $nsServerService,
        private PublicIdService $publicIdService,
        private PdnsConfigService $pdnsConfigService,
    ) {
    }

    #[Route('/admin/ns-servers', name: 'admin_ns_server_list', methods: ['GET'])]
    public function list(): Response
    {
        $servers = $this->nsServerService->getAllServers();

        return $this->render('admin/ns_server/list.html.twig', [
            'servers' => $servers,
            'axfr_ips' => $this->pdnsConfigService->getAxfrIps(),
            'axfr_status' => $this->pdnsConfigService->getSyncStatus(),
        ]);
    }

    /** Render the empty create form. */
    #[Route('/admin/ns-servers/create', name: 'admin_ns_server_create', methods: ['GET'])]
    public function create(): Response
    {
        return $this->render('admin/ns_server/form.html.twig', [
            'server' => null,
            'errors' => [],
        ]);
    }

    /**
     * Create a server. A validation-error array re-renders the form with the
     * submitted values; success redirects to the edit page (public id encoded
     * from the new int id) or the list on `save_and_close`. The `sort_order`
     * field decides the server's position in its groups' NS lists (and so which
     * hostname lands in the zones' SOA MNAME).
     */
    #[Route('/admin/ns-servers', name: 'admin_ns_server_store', methods: ['POST'])]
    public function store(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('ns_server', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_ns_server_create');
        }

        $name = $request->getPayload()->getString('name');
        $hostname = $request->getPayload()->getString('hostname');
        $ipAddress = $request->getPayload()->getString('ip_address');
        $ipv6Address = $request->getPayload()->getString('ipv6_address') ?: null;
        $apiUrl = $request->getPayload()->getString('api_url');
        $apiTlsPin = $request->getPayload()->getString('api_tls_pin') ?: null;
        $apiKey = $request->getPayload()->getString('api_key');
        $location = $request->getPayload()->getString('location') ?: null;
        $isActive = $request->getPayload()->getBoolean('is_active');
        $isMaster = $request->getPayload()->getBoolean('is_master');
        $sortOrder = $request->getPayload()->getInt('sort_order');

        $result = $this->nsServerService->createServer($name, $hostname, $ipAddress, $ipv6Address, $apiUrl, $apiKey, $location, $isActive, $isMaster, $sortOrder, $apiTlsPin);

        if (is_array($result)) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('admin/ns_server/form.html.twig', [
                'server' => null,
                'errors' => $result,
                'form' => [
                    'name' => $name,
                    'hostname' => $hostname,
                    'ip_address' => $ipAddress,
                    'ipv6_address' => $ipv6Address,
                    'api_url' => $apiUrl,
                    'api_tls_pin' => $apiTlsPin,
                    'api_key' => $apiKey,
                    'location' => $location,
                    'is_active' => $isActive,
                    'is_master' => $isMaster,
                    'sort_order' => $sortOrder,
                ],
            ]);
        }

        $this->addFlash('success', 'admin.ns_server.created');

        $action = $request->getPayload()->getString('action');
        if ($action === 'save_and_close') {
            return $this->redirectToRoute('admin_ns_server_list');
        }

        return $this->redirectToRoute('admin_ns_server_edit', ['publicId' => $this->publicIdService->encode('ns_server', $result)]);
    }

    /**
     * Render the edit form. 404s on an undecodable public id or unknown server.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id does not decode or no server matches
     */
    #[Route('/admin/ns-servers/{publicId}/edit', name: 'admin_ns_server_edit', methods: ['GET'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function edit(string $publicId): Response
    {
        $id = $this->publicIdService->decode('ns_server', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $server = $this->nsServerService->getServerById($id);

        if ($server === null) {
            throw $this->createNotFoundException();
        }

        return $this->render('admin/ns_server/form.html.twig', [
            'server' => $server,
            'errors' => [],
        ]);
    }

    /**
     * Update a server. Non-empty `errors` re-renders the form; success redirects
     * to the edit page or the list on `save_and_close`. A changed `sort_order`
     * makes the service re-sync the affected groups' zones so their NS order and
     * SOA MNAME follow immediately.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id does not decode or no server matches
     */
    #[Route('/admin/ns-servers/{publicId}', name: 'admin_ns_server_update', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function update(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('ns_server', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $server = $this->nsServerService->getServerById($id);

        if ($server === null) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('ns_server', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_ns_server_edit', ['publicId' => $publicId]);
        }

        $name = $request->getPayload()->getString('name');
        $hostname = $request->getPayload()->getString('hostname');
        $ipAddress = $request->getPayload()->getString('ip_address');
        $ipv6Address = $request->getPayload()->getString('ipv6_address') ?: null;
        $apiUrl = $request->getPayload()->getString('api_url');
        $apiTlsPin = $request->getPayload()->getString('api_tls_pin') ?: null;
        $apiKey = $request->getPayload()->getString('api_key');
        $location = $request->getPayload()->getString('location') ?: null;
        $isActive = $request->getPayload()->getBoolean('is_active');
        $isMaster = $request->getPayload()->getBoolean('is_master');
        $sortOrder = $request->getPayload()->getInt('sort_order');

        $errors = $this->nsServerService->updateServer($id, $name, $hostname, $ipAddress, $ipv6Address, $apiUrl, $apiKey, $location, $isActive, $isMaster, $sortOrder, $apiTlsPin);

        if ($errors !== []) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('admin/ns_server/form.html.twig', [
                'server' => $server,
                'errors' => $errors,
                'form' => [
                    'name' => $name,
                    'hostname' => $hostname,
                    'ip_address' => $ipAddress,
                    'ipv6_address' => $ipv6Address,
                    'api_url' => $apiUrl,
                    'api_tls_pin' => $apiTlsPin,
                    'api_key' => $apiKey,
                    'location' => $location,
                    'is_active' => $isActive,
                    'is_master' => $isMaster,
                    'sort_order' => $sortOrder,
                ],
            ]);
        }

        $this->addFlash('success', 'admin.ns_server.updated');

        $action = $request->getPayload()->getString('action');
        if ($action === 'save_and_close') {
            return $this->redirectToRoute('admin_ns_server_list');
        }

        return $this->redirectToRoute('admin_ns_server_edit', ['publicId' => $publicId]);
    }

    /**
     * Delete a server. CSRF token `delete-server-<publicId>`. Redirects to the list.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id does not decode
     */
    #[Route('/admin/ns-servers/{publicId}/delete', name: 'admin_ns_server_delete', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function delete(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('ns_server', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('delete-server-' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_ns_server_list');
        }

        $this->nsServerService->deleteServer($id);
        $this->addFlash('success', 'admin.ns_server.deleted');

        return $this->redirectToRoute('admin_ns_server_list');
    }

    /**
     * AJAX connection test against the server's PowerDNS API. Returns the
     * service result as JSON; CSRF/decoding failures answer with a JSON error and
     * 403/404 status (no exception is thrown – this is an XHR endpoint).
     */
    #[Route('/admin/ns-servers/{publicId}/test', name: 'admin_ns_server_test', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function test(Request $request, string $publicId): JsonResponse
    {
        if (!$this->isCsrfTokenValid('admin_ns_server_test', $request->getPayload()->getString('_csrf_token'))) {
            return $this->json(['success' => false, 'error' => 'Invalid CSRF token.'], 403);
        }

        $id = $this->publicIdService->decode('ns_server', $publicId);
        if ($id === null) {
            return $this->json(['success' => false, 'error' => 'Not found'], 404);
        }

        $result = $this->nsServerService->testConnection($id);

        return $this->json($result);
    }
}
