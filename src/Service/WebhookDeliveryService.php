<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\WebhookDeliveryRepository;
use App\Repository\WebhookRepository;
use App\Service\Dns\DnsResolver;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Delivers queued webhook payloads over HTTP: decrypts the per-webhook secret,
 * signs the body with HMAC-SHA256, POSTs it, and on failure schedules a retry
 * with exponential backoff (1 min, 5 min, 30 min, 2 h, 24 h – 5 retries after
 * the initial try, so 6 attempts in all). After 10 consecutive fully-failed
 * deliveries the webhook is auto-disabled and the owner notified. Driven by the
 * `app:webhooks:deliver` cron worker, never inline.
 *
 * @see WebhookService enqueues the `webhook_deliveries` rows this drains
 * @see WebhookDeliveryRepository the pending-queue read and per-delivery writes
 * @see CredentialEncryptionService decrypts the signing secret at delivery time
 * @see NotificationService in-app warning when a webhook is auto-disabled
 * @see DnsResolver the resolver seam the SSRF check goes through
 */
class WebhookDeliveryService
{
    private const TIMEOUT = 10;
    private const MAX_RESPONSE_BYTES = 1024;
    private const AUTO_DISABLE_THRESHOLD = 10;

    /** Retry delays in seconds: 1min, 5min, 30min, 2h, 24h */
    private const RETRY_DELAYS = [60, 300, 1800, 7200, 86400];

    /** A delivery that takes this long ends the turn of its account in this run. */
    private const SLOW_SECONDS = 3;

    public function __construct(
        private WebhookDeliveryRepository $deliveryRepository,
        private WebhookRepository $webhookRepository,
        private CredentialEncryptionService $encryptionService,
        private NotificationService $notificationService,
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private DnsResolver $dnsResolver,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Drain up to `$batchSize` due `pending` deliveries: each is cancelled if
     * its webhook is no longer active, otherwise attempted. The queue is serial, so
     * after one slow delivery the rest of that account waits for the next run. Never throws –
     * per-delivery errors are caught and recorded on the row.
     *
     * @return array{processed: int, delivered: int, failed: int, cancelled: int} per-run counters
     */
    public function processDeliveryQueue(int $batchSize = 50): array
    {
        $stats = ['processed' => 0, 'delivered' => 0, 'failed' => 0, 'cancelled' => 0];

        $deliveries = $this->deliveryRepository->findPendingDeliveries($batchSize);

        $slow = [];

        foreach ($deliveries as $delivery) {
            if (isset($slow[$delivery['user_id']])) {
                continue;
            }
            $stats['processed']++;

            // Skip if webhook was deactivated or deleted
            if (!(bool) $delivery['is_active']) {
                $this->deliveryRepository->update((int) $delivery['id'], [
                    'status' => 'cancelled',
                    'last_error' => 'Webhook deactivated',
                    'next_attempt_at' => null,
                ]);
                $stats['cancelled']++;

                continue;
            }

            $startedAt = $this->clock->now();
            $success = $this->deliver($delivery);
            if ($this->clock->now()->getTimestamp() - $startedAt->getTimestamp() >= self::SLOW_SECONDS) {
                $slow[$delivery['user_id']] = true;
            }

            if ($success) {
                $stats['delivered']++;
            } else {
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * Attempt one delivery and record the outcome on the row: 2xx marks it
     * `delivered` and resets the webhook's failure counter; anything else (incl.
     * a decrypt failure, a delivery-time private-host resolution, or a transport
     * error) either schedules the next retry or, once attempts hit
     * `max_attempts`, marks it `failed` and bumps the webhook's failure counter
     * (auto-disabling at the threshold). Swallows all errors, returns success.
     *
     * @param array<string, mixed> $delivery a `findPendingDeliveries()` row (`webhook_deliveries` joined with the parent `url`/`secret_encrypted`/`is_active`/`user_id`)
     */
    private function deliver(array $delivery): bool
    {
        $webhookId = (int) $delivery['webhook_id'];
        $deliveryId = (int) $delivery['id'];
        $url = $delivery['url'];
        $attempts = (int) $delivery['attempts'] + 1;
        $maxAttempts = (int) $delivery['max_attempts'];

        // Decrypt the secret
        try {
            $credentials = $this->encryptionService->decrypt($delivery['secret_encrypted']);
            $secret = $credentials['secret'] ?? '';
        } catch (\Throwable $e) {
            $this->logger->error('Failed to decrypt webhook secret for delivery {id}', [
                'id' => $deliveryId,
                'error' => $e->getMessage(),
            ]);
            $this->deliveryRepository->update($deliveryId, [
                'status' => 'failed',
                'last_error' => 'Failed to decrypt webhook secret',
                'next_attempt_at' => null,
            ]);

            return false;
        }

        // SSRF check at delivery time (DNS rebinding protection)
        $host = (string) parse_url($url, PHP_URL_HOST);
        $ip = $this->publicIp($host);
        if ($ip === null) {
            $this->logger->warning('Webhook delivery {id} blocked: private host at delivery time', [
                'id' => $deliveryId,
                'url' => $url,
                'host' => $host,
            ]);
            $this->deliveryRepository->update($deliveryId, [
                'status' => 'failed',
                'last_error' => 'Destination resolved to a private IP address',
                'next_attempt_at' => null,
            ]);

            return false;
        }

        $payloadJson = $delivery['payload'];
        $timestamp = time();
        $signature = $this->generateSignature($payloadJson, $secret, $timestamp);
        $nextRetry = $this->calculateNextRetryAt($attempts);

        // Counted before sending, so that a worker killed by the answer does not start over with the same row.
        $this->deliveryRepository->update($deliveryId, [
            'attempts' => $attempts,
            'last_attempt_at' => $this->now(),
            'next_attempt_at' => ($nextRetry ?? new \DateTimeImmutable('+1 minute', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);

        $responseBody = '';

        try {
            $response = $this->httpClient->request('POST', $url, [
                'body' => $payloadJson,
                'timeout' => self::TIMEOUT,
                // The idle timeout alone never ends an answer that trickles in.
                'max_duration' => self::TIMEOUT,
                'buffer' => false,
                // The address checked above, so that a second lookup cannot give another one.
                'resolve' => $ip === trim($host, '[]') ? [] : [$host => $ip],
                // A redirect would lead to an address nobody checked.
                'max_redirects' => 0,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-Nimisto-Signature' => 'sha256=' . $signature,
                    'X-Nimisto-Timestamp' => (string) $timestamp,
                    'X-Nimisto-Event' => $delivery['event_type'],
                    'X-Nimisto-Delivery' => (string) $deliveryId,
                    'User-Agent' => 'Nimisto-Webhook/1.0',
                ],
            ]);

            $statusCode = $response->getStatusCode();
            foreach ($this->httpClient->stream($response) as $chunk) {
                $responseBody .= $chunk->getContent();
                if (strlen($responseBody) >= self::MAX_RESPONSE_BYTES) {
                    $response->cancel();
                    break;
                }
            }
            $responseBody = mb_scrub(substr($responseBody, 0, self::MAX_RESPONSE_BYTES));
        } catch (\Throwable $e) {
            $statusCode = 0;
            $responseBody = '';
            $this->logger->warning('Webhook delivery {id} to {url} failed: {error}', [
                'id' => $deliveryId,
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
        }

        $isSuccess = $statusCode >= 200 && $statusCode < 300;

        if ($isSuccess) {
            $this->deliveryRepository->update($deliveryId, [
                'status' => 'delivered',
                'attempts' => $attempts,
                'last_attempt_at' => $this->now(),
                'last_status_code' => $statusCode,
                'last_response_body' => $responseBody,
                'last_error' => null,
                'next_attempt_at' => null,
                'delivered_at' => $this->now(),
            ]);

            $this->webhookRepository->resetFailureCount($webhookId);

            return true;
        }

        // Failure
        $error = $statusCode > 0
            ? "HTTP {$statusCode}"
            : 'Connection failed';

        if ($attempts >= $maxAttempts || $nextRetry === null) {
            // Final failure
            $this->deliveryRepository->update($deliveryId, [
                'status' => 'failed',
                'attempts' => $attempts,
                'last_attempt_at' => $this->now(),
                'last_status_code' => $statusCode > 0 ? $statusCode : null,
                'last_response_body' => $responseBody !== '' ? $responseBody : null,
                'last_error' => $error,
                'next_attempt_at' => null,
            ]);

            // Check if we should auto-disable
            $this->webhookRepository->incrementFailureCount($webhookId);
            $webhook = $this->webhookRepository->findById($webhookId);
            if ($webhook !== null && (int) $webhook['failure_count'] >= self::AUTO_DISABLE_THRESHOLD) {
                $this->webhookRepository->deactivate($webhookId);
                $this->notificationService->notify(
                    (int) $webhook['user_id'],
                    'warning',
                    'Webhook auto-disabled',
                    "Webhook to {$webhook['url']} has been disabled after {$webhook['failure_count']} consecutive delivery failures.",
                );
            }
        } else {
            // Schedule retry
            $this->deliveryRepository->update($deliveryId, [
                'attempts' => $attempts,
                'last_attempt_at' => $this->now(),
                'last_status_code' => $statusCode > 0 ? $statusCode : null,
                'last_response_body' => $responseBody !== '' ? $responseBody : null,
                'last_error' => $error . ' (retry ' . $attempts . '/' . ($maxAttempts - 1) . ')',
                'next_attempt_at' => $nextRetry->format('Y-m-d H:i:s'),
            ]);
        }

        return false;
    }

    /**
     * The webhook signature contract: lowercase hex HMAC-SHA256 of
     * `<X-Nimisto-Timestamp>.<exact JSON body>`, keyed with the webhook's secret.
     * Sent as `X-Nimisto-Signature: sha256=<hmac>`; consumers recompute it to verify
     * authenticity and refuse an old timestamp.
     */
    public function generateSignature(string $payload, string $secret, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
    }

    private function calculateNextRetryAt(int $attemptNumber): ?\DateTimeImmutable
    {
        $index = $attemptNumber - 1;
        if ($index < 0 || $index >= count(self::RETRY_DELAYS)) {
            return null;
        }

        $delay = self::RETRY_DELAYS[$index];

        return new \DateTimeImmutable("+{$delay} seconds", new \DateTimeZone('UTC'));
    }

    /**
     * The address to send to: the host itself when it is an IP, otherwise what it
     * resolves to. Null when that is not a public address or the name is internal.
     */
    private function publicIp(string $host): ?string
    {
        $host = trim(strtolower($host), '[]');

        if ($host === 'localhost' || preg_match('/\.(local|localhost|internal|test|example|invalid|onion)$/', $host)) {
            return null;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : $this->dnsResolver->hostToIp($host);

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ?: null;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
