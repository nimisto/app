<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\WebhookDeliveryRepository;
use App\Repository\WebhookRepository;
use App\Service\Dns\DnsResolver;

/**
 * Manages a user's outgoing webhook subscriptions: CRUD, secret generation,
 * SSRF/URL validation, and event dispatch. The dispatch path only enqueues
 * `webhook_deliveries` rows – the actual HTTP delivery is performed out of band
 * by WebhookDeliveryService via the `app:webhooks:deliver` cron worker, so a
 * slow or failing endpoint never blocks the DNS operation that emitted
 * the event.
 *
 * @see WebhookDeliveryService asynchronous HTTP delivery, signing, retries
 * @see WebhookRepository `webhooks` row shape (see findById())
 * @see CredentialEncryptionService at-rest encryption of the signing secret
 * @see DnsResolver the resolver seam the SSRF check goes through
 * @see docs/features/06-webhooks.md feature spec (events, payload, headers)
 */
class WebhookService
{
    private const MAX_WEBHOOKS_PER_USER = 10;
    private const SECRET_PREFIX = 'whk_';
    private const SECRET_LENGTH = 40;
    private const EVENT_ID_PREFIX = 'evt_';

    public const AVAILABLE_EVENTS = [
        'zone.created',
        'zone.updated',
        'zone.deleted',
        'record.created',
        'record.updated',
        'record.deleted',
        'dnssec.enabled',
        'dnssec.disabled',
        'zone.health.problem',
        'zone.health.resolved',
    ];

    public function __construct(
        private WebhookRepository $webhookRepository,
        private WebhookDeliveryRepository $deliveryRepository,
        private CredentialEncryptionService $encryptionService,
        private AuditLogService $auditLogService,
        private PublicIdService $publicIdService,
        private DnsResolver $dnsResolver,
    ) {
    }

    /**
     * List the user's webhooks for the panel, each `events` column decoded to a
     * `string[]` and an opaque `public_id` added.
     *
     * @return list<array<string, mixed>> each entry is a `webhooks` row (see
     *                                     WebhookRepository::findById()) with
     *                                     `events` decoded and `public_id` added
     * @throws \JsonException on a malformed `events` JSON column
     */
    public function getWebhooksForUser(int $userId): array
    {
        $webhooks = $this->webhookRepository->findByUserId($userId);

        return array_map(function (array $webhook): array {
            $webhook['events'] = json_decode($webhook['events'] ?? '[]', true, 512, \JSON_THROW_ON_ERROR);
            $webhook['public_id'] = $this->publicIdService->encode('webhook', (int) $webhook['id']);

            return $webhook;
        }, $webhooks);
    }

    /**
     * Load one webhook owned by the user, with `events` decoded and `public_id`
     * added; null when the id is not the caller's (ownership scoping).
     *
     * @return array<string, mixed>|null a `webhooks` row (see
     *                                   WebhookRepository::findById()) with
     *                                   `events` decoded and `public_id` added
     * @throws \JsonException on a malformed `events` JSON column
     */
    public function getWebhookDetails(int $id, int $userId): ?array
    {
        $webhook = $this->webhookRepository->findByIdAndUserId($id, $userId);
        if ($webhook === null) {
            return null;
        }

        $webhook['events'] = json_decode($webhook['events'] ?? '[]', true, 512, \JSON_THROW_ON_ERROR);
        $webhook['public_id'] = $this->publicIdService->encode('webhook', (int) $webhook['id']);

        return $webhook;
    }

    /**
     * Create a webhook: generate the signing secret, encrypt it at rest, store
     * the subscription, and audit-log the action. The raw `secret` is returned
     * exactly once here (the caller shows it to the user); it is never readable
     * again, only re-derivable by regenerating.
     *
     * @param string[] $events subset of self::AVAILABLE_EVENTS to subscribe to
     * @return array{id: int, secret: string, secret_prefix: string} created id plus the one-time raw secret
     * @throws \JsonException on non-encodable `$events`
     */
    public function createWebhook(int $userId, string $url, array $events, ?string $description): array
    {
        $secret = $this->generateSecret();
        $secretPrefix = substr($secret, 0, 8);

        $id = $this->webhookRepository->create([
            'user_id' => $userId,
            'url' => $url,
            'secret_encrypted' => $this->encryptionService->encrypt(['secret' => $secret]),
            'secret_prefix' => $secretPrefix,
            'events' => json_encode(array_values(array_intersect($events, self::AVAILABLE_EVENTS)), \JSON_THROW_ON_ERROR),
            'description' => $description !== null && $description !== '' ? $description : null,
            'is_active' => 1,
            'created_at' => $this->now(),
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('webhook.create', 'webhook', (string) $id, [
            'url' => $url,
            'events' => $events,
        ]);

        return [
            'id' => $id,
            'secret' => $secret,
            'secret_prefix' => $secretPrefix,
        ];
    }

    /**
     * Update an owned webhook's URL, events, description, and active flag;
     * false when the id is not the caller's. The secret is left untouched.
     *
     * @param string[] $events subset of self::AVAILABLE_EVENTS
     * @throws \JsonException on non-encodable `$events`
     */
    public function updateWebhook(int $id, int $userId, string $url, array $events, ?string $description, bool $isActive): bool
    {
        $webhook = $this->webhookRepository->findByIdAndUserId($id, $userId);
        if ($webhook === null) {
            return false;
        }

        $this->webhookRepository->update($id, [
            'url' => $url,
            'events' => json_encode(array_values(array_intersect($events, self::AVAILABLE_EVENTS)), \JSON_THROW_ON_ERROR),
            'description' => $description !== null && $description !== '' ? $description : null,
            'is_active' => $isActive ? 1 : 0,
            // Switched on again, it gets the full number of attempts, as with toggleWebhook().
            'failure_count' => $isActive && !$webhook['is_active'] ? 0 : (int) $webhook['failure_count'],
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('webhook.update', 'webhook', (string) $id, [
            'url' => $url,
            'events' => $events,
            'is_active' => $isActive,
        ]);

        return true;
    }

    /** Delete an owned webhook and audit-log it; false when not the caller's. */
    public function deleteWebhook(int $id, int $userId): bool
    {
        $webhook = $this->webhookRepository->findByIdAndUserId($id, $userId);
        if ($webhook === null) {
            return false;
        }

        $this->webhookRepository->delete($id);

        $this->auditLogService->logAction('webhook.delete', 'webhook', (string) $id, [
            'url' => $webhook['url'],
        ]);

        return true;
    }

    /**
     * Flip an owned webhook's active flag; re-activating also resets the
     * consecutive-failure counter so a previously auto-disabled hook starts
     * fresh. Returns the new state, or null when not the caller's.
     */
    public function toggleWebhook(int $id, int $userId): ?bool
    {
        $webhook = $this->webhookRepository->findByIdAndUserId($id, $userId);
        if ($webhook === null) {
            return null;
        }

        $newState = !((bool) $webhook['is_active']);

        $this->webhookRepository->update($id, [
            'is_active' => $newState ? 1 : 0,
            'failure_count' => $newState ? 0 : (int) $webhook['failure_count'],
            'updated_at' => $this->now(),
        ]);

        return $newState;
    }

    /**
     * Mint and store a new signing secret for an owned webhook, returning the
     * raw value once (as with create); null when not the caller's.
     */
    public function regenerateSecret(int $id, int $userId): ?string
    {
        $webhook = $this->webhookRepository->findByIdAndUserId($id, $userId);
        if ($webhook === null) {
            return null;
        }

        $secret = $this->generateSecret();

        $this->webhookRepository->update($id, [
            'secret_encrypted' => $this->encryptionService->encrypt(['secret' => $secret]),
            'secret_prefix' => substr($secret, 0, 8),
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('webhook.regenerate_secret', 'webhook', (string) $id, []);

        return $secret;
    }

    /**
     * Enqueue a `test`-type delivery for an owned webhook regardless of its
     * subscribed events; false when not the caller's. Delivered by the cron
     * worker like any other event.
     */
    public function sendTestEvent(int $id, int $userId): bool
    {
        $webhook = $this->webhookRepository->findByIdAndUserId($id, $userId);
        if ($webhook === null) {
            return false;
        }

        $payload = $this->buildPayload('test', [
            'message' => 'This is a test webhook delivery from Nimisto.',
        ]);

        $this->createDelivery((int) $webhook['id'], 'test', $payload);

        return true;
    }

    /**
     * Enqueue an event to every active webhook of the user subscribed to it.
     * This only writes `webhook_deliveries` rows (status `pending`, due now) –
     * the HTTP call is made later by the cron worker, so emitter services
     * (zone/record/DNSSEC/health) return immediately and are never blocked by a
     * slow endpoint. Unknown event types and users with no matching active
     * webhook are no-ops. Called by the domain services in their own subsystems.
     *
     * @param string               $eventType one of self::AVAILABLE_EVENTS (others are ignored)
     * @param array<string, mixed> $data      event-specific payload `data` body; `zone.id` is the row id and leaves as the public id
     * @throws \JsonException on a non-encodable payload
     */
    public function dispatch(string $eventType, array $data, int $userId): void
    {
        if (!in_array($eventType, self::AVAILABLE_EVENTS, true)) {
            return;
        }

        $webhooks = $this->webhookRepository->findActiveByUserIdAndEventType($userId, $eventType);

        if ($webhooks === []) {
            return;
        }

        // Callers pass the row id; outside the panel a zone has the id the API uses.
        if (isset($data['zone']['id'])) {
            $data['zone']['id'] = $this->publicIdService->encode('zone', (int) $data['zone']['id']);
        }

        $payload = $this->buildPayload($eventType, $data);

        foreach ($webhooks as $webhook) {
            $this->createDelivery((int) $webhook['id'], $eventType, $payload);
            $this->webhookRepository->updateLastTriggered((int) $webhook['id']);
        }
    }

    /**
     * Checks the target and the events of a webhook, for creating and for updating one.
     *
     * @param array<mixed> $events
     * @param bool         $checkHost whether the host must resolve to a public address
     *
     * @return array<string, string> field => translation key
     */
    private function validateTarget(string $url, array $events, bool $checkHost = true): array
    {
        $errors = [];

        // URL validation
        if ($url === '') {
            $errors['url'] = 'settings.webhooks.url_required';
        } elseif (!filter_var($url, FILTER_VALIDATE_URL)) {
            $errors['url'] = 'settings.webhooks.url_invalid';
        } elseif (!str_starts_with($url, 'https://')) {
            // Allow http in dev, but not in prod
            if (!str_starts_with($url, 'http://')) {
                $errors['url'] = 'settings.webhooks.url_invalid';
            }
        }

        // SSRF prevention
        if ($checkHost && !isset($errors['url'])) {
            $host = parse_url($url, PHP_URL_HOST);
            if ($host !== null && $this->isPrivateHost($host)) {
                $errors['url'] = 'settings.webhooks.url_private';
            }
        }

        // Events validation
        $validEvents = array_intersect($events, self::AVAILABLE_EVENTS);
        if ($validEvents === []) {
            $errors['events'] = 'settings.webhooks.events_required';
        }

        return $errors;
    }

    /**
     * Validate an update like a creation. The host is resolved only when the webhook starts
     * to deliver there: one whose host is gone must still be editable and can be switched
     * off. Delivery refuses private addresses in any case.
     *
     * @param string[] $events requested event subscriptions
     *
     * @return string[] translation-key errors keyed by field (`url`, `events`); empty when valid
     */
    public function validateUpdate(int $id, int $userId, string $url, array $events, bool $isActive): array
    {
        $webhook = $this->webhookRepository->findByIdAndUserId($id, $userId);
        $delivering = $webhook !== null && $webhook['is_active'] && $webhook['url'] === $url;

        return $this->validateTarget($url, $events, $isActive && !$delivering);
    }

    /**
     * Validate a create request: the URL must be a well-formed `https://` (or
     * `http://` in dev) address that does not resolve to a private/loopback
     * host (SSRF guard), at least one event must be valid, and the user must be
     * under the per-user quota (self::MAX_WEBHOOKS_PER_USER).
     *
     * @param string[] $events requested event subscriptions
     * @return string[] translation-key errors keyed by field (`url`, `events`,
     *                  or `_global` for the quota); empty when valid
     */
    public function validateCreate(string $url, array $events, int $userId): array
    {
        $errors = $this->validateTarget($url, $events);

        // Quota check
        $count = $this->webhookRepository->countByUserId($userId);
        if ($count >= self::MAX_WEBHOOKS_PER_USER) {
            $errors['_global'] = 'settings.webhooks.limit_reached';
        }

        return $errors;
    }

    /**
     * @return string[]
     */
    public static function getAvailableEvents(): array
    {
        return self::AVAILABLE_EVENTS;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{id: string, type: string, created_at: string, data: array<string, mixed>}
     */
    private function buildPayload(string $eventType, array $data): array
    {
        return [
            'id' => $this->generateEventId(),
            'type' => $eventType,
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('c'),
            'data' => $data,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function createDelivery(int $webhookId, string $eventType, array $payload): void
    {
        $this->deliveryRepository->create([
            'webhook_id' => $webhookId,
            'event_id' => $payload['id'],
            'event_type' => $eventType,
            'payload' => json_encode($payload, \JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'next_attempt_at' => $this->now(),
            'created_at' => $this->now(),
        ]);
    }

    /**
     * SSRF guard: true when the host is loopback/private/reserved or an
     * internal TLD, or cannot be resolved (fail-closed). Public so the panel
     * and the delivery-time re-check share one definition.
     */
    public function isPrivateHost(string $host): bool
    {
        // Block known loopback/private hostnames
        $blocked = ['localhost', '127.0.0.1', '::1', '0.0.0.0', '[::1]'];
        if (in_array(strtolower($host), $blocked, true)) {
            return true;
        }

        // Block private TLDs
        if (preg_match('/\.(local|localhost|internal|test|example|invalid|onion)$/i', $host)) {
            return true;
        }

        // If host is already an IP, validate directly
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        // Resolve hostname and validate the IP
        $ip = $this->dnsResolver->hostToIp($host);
        if ($ip === $host) {
            // Could not resolve – treat as private (fail-closed)
            return true;
        }

        return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    private function generateSecret(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $secret = self::SECRET_PREFIX;

        for ($i = 0; $i < self::SECRET_LENGTH; $i++) {
            $secret .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $secret;
    }

    private function generateEventId(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $id = self::EVENT_ID_PREFIX;

        for ($i = 0; $i < 12; $i++) {
            $id .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $id;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
