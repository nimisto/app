<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Service\WebhookService;
use App\Repository\WebhookDeliveryRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * REST v1 webhooks endpoint: `/api/v1/webhooks` list/create/show/update/delete
 * plus `/{id}/test`. Manages the caller's outbound event subscriptions (the
 * customer's own webhook endpoints).
 * All operations are scoped to the caller's own webhooks via {@see WebhookService}.
 * Scopes: `webhooks.read` / `webhooks.write`. The signing `secret` is returned
 * only once, in the create response.
 *
 * @see WebhookService webhook CRUD + delivery
 */
#[Route('/api/v1/webhooks')]
class WebhookController extends AbstractApiController
{
    public function __construct(
        private WebhookService $webhookService,
        private WebhookDeliveryRepository $deliveryRepository,
    ) {
    }

    /**
     * List the caller's webhooks (scope `webhooks.read`).
     */
    #[Route('', name: 'api_webhook_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'webhooks.read')) {
            return $denied;
        }

        $user = $this->apiUser();
        $webhooks = $this->webhookService->getWebhooksForUser($user->getId());

        $data = array_map(fn (array $wh) => $this->formatWebhook($wh), $webhooks);

        return $this->success($data);
    }

    /**
     * Create a webhook (scope `webhooks.write`). Payload: `url`, `events` (list),
     * optional `description`. Returns the new id plus the signing `secret` once.
     */
    #[Route('', name: 'api_webhook_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'webhooks.write')) {
            return $denied;
        }

        $user = $this->apiUser();
        $payload = $this->getJsonPayload($request);

        $url = trim((string) ($payload['url'] ?? ''));
        $events = is_array($payload['events'] ?? null) ? $payload['events'] : [];
        $description = trim((string) ($payload['description'] ?? ''));

        $errors = $this->webhookService->validateCreate($url, $events, $user->getId());
        if ($errors !== []) {
            return $this->validationError($this->englishErrors($errors));
        }

        $result = $this->webhookService->createWebhook(
            $user->getId(),
            $url,
            $events,
            $description !== '' ? $description : null,
        );

        return $this->created([
            'id' => $this->encodePublicId('webhook', $result['id']),
            'secret' => $result['secret'],
        ]);
    }

    /**
     * Webhook detail (scope `webhooks.read`) with its 10 most recent deliveries.
     */
    #[Route('/{id}', name: 'api_webhook_show', methods: ['GET'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function show(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'webhooks.read')) {
            return $denied;
        }

        $resolvedId = $this->resolveEntityId('webhook', $id);
        if ($resolvedId === null) {
            return $this->notFound('Webhook not found.');
        }

        $user = $this->apiUser();
        $webhook = $this->webhookService->getWebhookDetails($resolvedId, $user->getId());

        if ($webhook === null) {
            return $this->notFound('Webhook not found.');
        }

        $data = $this->formatWebhook($webhook);
        $data['recent_deliveries'] = array_map(
            fn (array $d) => $this->formatDelivery($d),
            $this->deliveryRepository->findByWebhookId($resolvedId, 10),
        );

        return $this->success($data);
    }

    /**
     * Update a webhook (scope `webhooks.write`). Requires non-empty `url` and
     * `events`; `is_active` toggles delivery. 404 if not the caller's own.
     */
    #[Route('/{id}', name: 'api_webhook_update', methods: ['PUT'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function update(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'webhooks.write')) {
            return $denied;
        }

        $resolvedId = $this->resolveEntityId('webhook', $id);
        if ($resolvedId === null) {
            return $this->notFound('Webhook not found.');
        }

        $user = $this->apiUser();
        $payload = $this->getJsonPayload($request);

        $url = trim((string) ($payload['url'] ?? ''));
        $events = is_array($payload['events'] ?? null) ? $payload['events'] : [];
        $description = trim((string) ($payload['description'] ?? ''));
        $isActive = (bool) ($payload['is_active'] ?? true);

        $errors = $this->webhookService->validateUpdate($resolvedId, $user->getId(), $url, $events, $isActive);
        if ($errors !== []) {
            return $this->validationError($this->englishErrors($errors));
        }

        $success = $this->webhookService->updateWebhook(
            $resolvedId,
            $user->getId(),
            $url,
            $events,
            $description !== '' ? $description : null,
            $isActive,
        );

        if (!$success) {
            return $this->notFound('Webhook not found.');
        }

        $webhook = $this->webhookService->getWebhookDetails($resolvedId, $user->getId());

        return $this->success($this->formatWebhook($webhook));
    }

    /**
     * Delete a webhook (scope `webhooks.write`); 204 on success, 404 if not the caller's.
     */
    #[Route('/{id}', name: 'api_webhook_delete', methods: ['DELETE'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function delete(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'webhooks.write')) {
            return $denied;
        }

        $resolvedId = $this->resolveEntityId('webhook', $id);
        if ($resolvedId === null) {
            return $this->notFound('Webhook not found.');
        }

        $user = $this->apiUser();

        if (!$this->webhookService->deleteWebhook($resolvedId, $user->getId())) {
            return $this->notFound('Webhook not found.');
        }

        return $this->noContent();
    }

    /**
     * Queue a test event for the webhook (scope `webhooks.write`); 404 if not the caller's.
     */
    #[Route('/{id}/test', name: 'api_webhook_test', methods: ['POST'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function test(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'webhooks.write')) {
            return $denied;
        }

        $resolvedId = $this->resolveEntityId('webhook', $id);
        if ($resolvedId === null) {
            return $this->notFound('Webhook not found.');
        }

        $user = $this->apiUser();

        if (!$this->webhookService->sendTestEvent($resolvedId, $user->getId())) {
            return $this->notFound('Webhook not found.');
        }

        return $this->success(['message' => 'Test event queued for delivery.']);
    }

    /**
     * @param array<string, mixed> $webhook
     * @return array<string, mixed>
     */
    private function formatWebhook(array $webhook): array
    {
        return [
            'id' => $webhook['public_id'] ?? $this->encodePublicId('webhook', (int) $webhook['id']),
            'url' => $webhook['url'],
            'description' => $webhook['description'],
            'events' => $webhook['events'],
            'is_active' => (bool) $webhook['is_active'],
            'failure_count' => (int) $webhook['failure_count'],
            'last_triggered_at' => $webhook['last_triggered_at'],
            'created_at' => $webhook['created_at'],
            'updated_at' => $webhook['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $delivery
     * @return array<string, mixed>
     */
    private function formatDelivery(array $delivery): array
    {
        return [
            'event_id' => $delivery['event_id'],
            'event_type' => $delivery['event_type'],
            'status' => $delivery['status'],
            'attempts' => (int) $delivery['attempts'],
            'last_status_code' => $delivery['last_status_code'] !== null ? (int) $delivery['last_status_code'] : null,
            'last_error' => $delivery['last_error'],
            'created_at' => $delivery['created_at'],
            'delivered_at' => $delivery['delivered_at'],
        ];
    }
}
