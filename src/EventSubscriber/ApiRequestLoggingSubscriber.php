<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Repository\ApiRequestLogRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records every `/api/**` request to `api_request_logs`. Marks a start time on
 * kernel.request (priority -100) and, on kernel.terminate (after the response
 * is sent), writes method, path, sanitised body (sensitive fields redacted,
 * capped at 8 KB), status, size, duration, user/key, IP, and firewall
 * (`api` vs `compat`). This is the **writer** for the table the panel API-log
 * screen reads. Write failures are caught and logged, never
 * surfaced.
 */
class ApiRequestLoggingSubscriber implements EventSubscriberInterface
{
    private const SENSITIVE_FIELDS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'token',
        'api_key',
        'secret',
        'credit_card',
        'card_number',
        'cvv',
        'cvc',
    ];

    private const MAX_BODY_SIZE = 8192;

    public function __construct(
        private ApiRequestLogRepository $repository,
        private Security $security,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', -100],
            KernelEvents::TERMINATE => ['onKernelTerminate', 0],
        ];
    }

    /**
     * Marks the monotonic start time on an `/api/**` request so the terminate
     * handler can compute the request duration.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $path = $event->getRequest()->getPathInfo();

        if (!str_starts_with($path, '/api/')) {
            return;
        }

        $event->getRequest()->attributes->set('_api_log_start', hrtime(true));
    }

    /**
     * After the response is sent, persists the `/api/**` request to
     * `api_request_logs` (method, path, sanitised body, status, size, duration,
     * user/key, IP, firewall); write failures are logged and swallowed.
     */
    public function onKernelTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $path = $request->getPathInfo();

        if (!str_starts_with($path, '/api/')) {
            return;
        }

        $startTime = $request->attributes->get('_api_log_start');
        $durationMs = $startTime !== null
            ? (int) ((hrtime(true) - $startTime) / 1_000_000)
            : null;

        $response = $event->getResponse();

        $user = $this->security->getUser();
        $userId = $user instanceof User ? $user->getId() : null;
        $apiKeyId = $request->attributes->get('_api_key_id');

        $firewall = str_starts_with($path, '/api/compat/') ? 'compat' : 'api';

        $queryString = $request->getQueryString();
        $requestBody = $this->sanitizeBody($request->getContent());

        try {
            $this->repository->create([
                'user_id' => $userId,
                'api_key_id' => $apiKeyId,
                'method' => $request->getMethod(),
                'path' => mb_substr($path, 0, 2048),
                'query_string' => $queryString !== null ? mb_substr($queryString, 0, 2048) : null,
                'request_body' => $requestBody !== null ? json_encode($requestBody, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) : null,
                'status_code' => $response->getStatusCode(),
                'response_size' => strlen($response->getContent() ?: ''),
                'ip_address' => $request->getClientIp() ?? '0.0.0.0',
                'user_agent' => $request->headers->has('User-Agent')
                    ? mb_substr($request->headers->get('User-Agent', ''), 0, 512)
                    : null,
                'duration_ms' => $durationMs,
                'firewall' => $firewall,
                'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to log API request.', [
                'error' => $e->getMessage(),
                'path' => $path,
            ]);
        }
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function sanitizeBody(string $rawBody): ?array
    {
        if ($rawBody === '') {
            return null;
        }

        if (strlen($rawBody) > self::MAX_BODY_SIZE) {
            $rawBody = substr($rawBody, 0, self::MAX_BODY_SIZE);
        }

        try {
            $data = json_decode($rawBody, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        return $this->redactSensitive($data);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function redactSensitive(array $data): array
    {
        foreach ($data as $key => &$value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_FIELDS, true)) {
                $value = '***';
                continue;
            }

            if (is_array($value)) {
                $value = $this->redactSensitive($value);
            }
        }

        return $data;
    }
}
