<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Repository\WebhookDeliveryRepository;
use App\Service\PublicIdService;
use App\Service\UserGroupService;
use App\Service\WebhookService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Panel UI for outgoing webhooks: `/settings/webhooks` list/create and
 * `/settings/webhooks/{publicId}` show plus toggle / regenerate-secret / test /
 * delete. Create is gated on the `api_access` feature (admins exempt); ownership
 * is enforced by scoping every read to the current user, and the raw secret is
 * stashed in the session once so the template can reveal it.
 *
 * @see WebhookService CRUD, validation, secret generation, test dispatch
 * @see WebhookDeliveryRepository the per-webhook delivery log shown on the detail page
 */
class WebhookController extends AbstractController
{
    public function __construct(
        private WebhookService $webhookService,
        private WebhookDeliveryRepository $deliveryRepository,
        private PublicIdService $publicIdService,
        private UserGroupService $userGroupService,
    ) {
    }

    /** List the user's webhooks; `has_api_access` drives the create-gate hint in the view. */
    #[Route('/settings/webhooks', name: 'webhook_list', methods: ['GET'])]
    public function list(): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $hasApiAccess = $user->isAdmin() || $this->userGroupService->hasFeature($user->getId(), 'api_access');

        return $this->render('settings/webhooks/index.html.twig', [
            'webhooks' => $this->webhookService->getWebhooksForUser($user->getId()),
            'available_events' => WebhookService::getAvailableEvents(),
            'errors' => [],
            'has_api_access' => $hasApiAccess,
        ]);
    }

    /**
     * Create a webhook from the `url` / `events[]` / `description` payload
     * (CSRF token `webhook_create`). Re-renders the list with field errors on
     * validation failure; otherwise stashes the one-time secret in the session
     * and redirects. Guarded by the `api_access` feature (admins exempt), each
     * failure flashing and redirecting.
     */
    #[Route('/settings/webhooks', name: 'webhook_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('webhook_create', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('webhook_list');
        }

        if (!$user->isAdmin() && !$this->userGroupService->hasFeature($user->getId(), 'api_access')) {
            $this->addFlash('warning', 'settings.webhooks.feature_required');

            return $this->redirectToRoute('webhook_list');
        }

        $url = trim($request->getPayload()->getString('url'));
        $events = $request->request->all('events');
        $description = trim($request->getPayload()->getString('description'));

        $errors = $this->webhookService->validateCreate($url, $events, $user->getId());

        if ($errors !== []) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('settings/webhooks/index.html.twig', [
                'webhooks' => $this->webhookService->getWebhooksForUser($user->getId()),
                'available_events' => WebhookService::getAvailableEvents(),
                'errors' => $errors,
                'form_url' => $url,
                'form_events' => $events,
                'form_description' => $description,
                'has_api_access' => true,
            ]);
        }

        $result = $this->webhookService->createWebhook($user->getId(), $url, $events, $description);

        $this->addFlash('success', 'settings.webhooks.created');
        $request->getSession()->set('_created_webhook_secret', $result['secret']);

        return $this->redirectToRoute('webhook_list');
    }

    /**
     * Webhook detail page with its recent delivery log.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException when the public id is undecodable or not the caller's
     */
    #[Route('/settings/webhooks/{publicId}', name: 'webhook_show', methods: ['GET'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function show(string $publicId): Response
    {
        $id = $this->publicIdService->decode('webhook', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        /** @var User $user */
        $user = $this->getUser();

        $webhook = $this->webhookService->getWebhookDetails($id, $user->getId());
        if ($webhook === null) {
            throw $this->createNotFoundException();
        }

        $deliveries = $this->deliveryRepository->findByWebhookId($id, 20);
        $deliveryCount = $this->deliveryRepository->countByWebhookId($id);

        return $this->render('settings/webhooks/show.html.twig', [
            'webhook' => $webhook,
            'deliveries' => $deliveries,
            'delivery_count' => $deliveryCount,
        ]);
    }

    /**
     * Flip the webhook's active flag (CSRF token `webhook-toggle-{publicId}`).
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException when the public id is undecodable
     */
    #[Route('/settings/webhooks/{publicId}/toggle', name: 'webhook_toggle', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function toggle(Request $request, string $publicId): Response
    {
        $id = $this->publicIdService->decode('webhook', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('webhook-toggle-' . $publicId, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('webhook_show', ['publicId' => $publicId]);
        }

        $newState = $this->webhookService->toggleWebhook($id, $user->getId());
        if ($newState !== null) {
            $this->addFlash('success', $newState ? 'settings.webhooks.activated' : 'settings.webhooks.deactivated');
        }

        return $this->redirectToRoute('webhook_show', ['publicId' => $publicId]);
    }

    /**
     * Mint a new signing secret and stash it once in the session (CSRF token
     * `webhook-regen-{publicId}`).
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException when the public id is undecodable
     */
    #[Route('/settings/webhooks/{publicId}/regenerate-secret', name: 'webhook_regenerate_secret', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function regenerateSecret(Request $request, string $publicId): Response
    {
        $id = $this->publicIdService->decode('webhook', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('webhook-regen-' . $publicId, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('webhook_show', ['publicId' => $publicId]);
        }

        $secret = $this->webhookService->regenerateSecret($id, $user->getId());
        if ($secret !== null) {
            $this->addFlash('success', 'settings.webhooks.secret_regenerated');
            $request->getSession()->set('_created_webhook_secret', $secret);
        }

        return $this->redirectToRoute('webhook_show', ['publicId' => $publicId]);
    }

    /**
     * Enqueue a test delivery (CSRF token `webhook-test-{publicId}`).
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException when the public id is undecodable
     */
    #[Route('/settings/webhooks/{publicId}/test', name: 'webhook_test', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function test(Request $request, string $publicId): Response
    {
        $id = $this->publicIdService->decode('webhook', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('webhook-test-' . $publicId, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('webhook_show', ['publicId' => $publicId]);
        }

        if ($this->webhookService->sendTestEvent($id, $user->getId())) {
            $this->addFlash('success', 'settings.webhooks.test_sent');
        }

        return $this->redirectToRoute('webhook_show', ['publicId' => $publicId]);
    }

    /**
     * Delete the webhook (CSRF token `webhook-delete-{publicId}`).
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException when the public id is undecodable
     */
    #[Route('/settings/webhooks/{publicId}/delete', name: 'webhook_delete', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function delete(Request $request, string $publicId): Response
    {
        $id = $this->publicIdService->decode('webhook', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('webhook-delete-' . $publicId, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('webhook_list');
        }

        if ($this->webhookService->deleteWebhook($id, $user->getId())) {
            $this->addFlash('success', 'settings.webhooks.deleted');
        }

        return $this->redirectToRoute('webhook_list');
    }
}
