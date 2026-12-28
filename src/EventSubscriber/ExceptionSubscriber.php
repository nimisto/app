<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Exception\DomainBlacklistedException;
use App\Exception\DomainConflictException;
use App\Exception\InvalidMasterIpException;
use App\Exception\FeatureNotAvailableException;
use App\Exception\PowerDnsException;
use App\Exception\QuotaExceededException;
use App\Exception\RecordValidationException;
use App\Exception\ZoneAlreadyExistsException;
use App\Exception\ZoneExistsOnServerException;
use App\Security\CompatErrorResponse;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Turns uncaught exceptions on `/api/**` and `/dnsmgr` routes into the JSON
 * error envelope (`{"error":{"code","message"}}`) with a mapped HTTP status:
 * domain exceptions (zone/quota/validation/PowerDNS/gateway) to their codes,
 * auth/access/not-found/bad-request to 401/403/404/400, everything else to a
 * 500 `internal_error`. Listens on kernel.exception at priority 0 (the JSON
 * counterpart to HtmlErrorSubscriber, which handles non-API routes). In dev the
 * exception class and trace are attached.
 */
class ExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%kernel.environment%')]
        private string $appEnv,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 0],
        ];
    }

    /**
     * Converts an uncaught exception into the JSON error envelope on `/api/**` and into
     * an ISPmanager error on `/dnsmgr`, with a mapped HTTP status; no-op for other routes.
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $path = $request->getPathInfo();

        if (!str_starts_with($path, '/api/') && !str_starts_with($path, '/dnsmgr')) {
            return;
        }

        $throwable = $event->getThrowable();
        [$httpStatus, $code, $message] = $this->mapException($throwable);

        if (str_starts_with($path, '/dnsmgr')) {
            $event->setResponse(CompatErrorResponse::forStatus($httpStatus, $message, CompatErrorResponse::format($request)));

            return;
        }

        $error = [
            'code' => $code,
            'message' => $message,
        ];

        if ($this->appEnv === 'dev') {
            $error['debug'] = [
                'class' => $throwable::class,
                'trace' => $throwable->getTraceAsString(),
            ];
        }

        $response = new JsonResponse(['status' => 'error', 'error' => $error], $httpStatus);
        $event->setResponse($response);
    }

    /**
     * @return array{int, string, string}
     */
    private function mapException(\Throwable $throwable): array
    {
        return match (true) {
            $throwable instanceof ZoneExistsOnServerException => [409, 'zone_exists_on_server', $throwable->getMessage()],
            $throwable instanceof ZoneAlreadyExistsException => [409, 'zone_exists', $throwable->getMessage()],
            $throwable instanceof DomainConflictException => [409, 'domain_conflict', $throwable->getMessage()],
            $throwable instanceof QuotaExceededException => [422, 'quota_exceeded', $throwable->getMessage()],
            $throwable instanceof DomainBlacklistedException => [422, 'domain_blacklisted', $throwable->getMessage()],
            $throwable instanceof RecordValidationException => [422, 'validation_error', $throwable->getMessage()],
            // Same backstop role as FeatureNotAvailableException below: every
            // surface validates the master IP itself and words its own field
            // error, so this only fires for one that forgot to.
            $throwable instanceof InvalidMasterIpException => [422, 'validation_error', $throwable->getMessage()],
            // Every surface that can raise this catches it and words the refusal
            // for its own client; this is the safety net for one that does not, so
            // the message is neutral (the exception's own names the internal flag).
            $throwable instanceof FeatureNotAvailableException => [403, 'forbidden', 'This feature is not enabled for this account.'],
            $throwable instanceof PowerDnsException => [502, 'dns_server_error', $this->appEnv === 'dev' ? $throwable->getMessage() : 'DNS server is temporarily unavailable.'],
            $throwable instanceof AuthenticationException => [401, 'unauthorized', 'Authentication is required.'],
            // The security firewall wraps the security-core AccessDeniedException into the
            // HttpKernel AccessDeniedHttpException before re-throwing; map both so a denied
            // ROLE_ADMIN check on an admin API endpoint returns 403, not a default 500.
            $throwable instanceof AccessDeniedException,
            $throwable instanceof AccessDeniedHttpException => [403, 'access_denied', 'Access denied.'],
            $throwable instanceof NotFoundHttpException => [404, 'not_found', 'Resource not found.'],
            $throwable instanceof BadRequestException,
            $throwable instanceof \Symfony\Component\HttpFoundation\Exception\UnexpectedValueException => [400, 'bad_request', 'Invalid request parameters.'],
            default => [500, 'internal_error', 'An internal error occurred.'],
        };
    }
}
