<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Exception\DomainBlacklistedException;
use App\Exception\PowerDnsException;
use App\Exception\QuotaExceededException;
use App\Exception\RecordValidationException;
use App\Exception\ZoneAlreadyExistsException;
use App\Exception\ZoneExistsOnServerException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Returns JSON for unhandled XHR exceptions on panel routes.
 *
 * Three-tier error policy:
 *   1. Validation/business exceptions → specific translated message + 4xx
 *   2. Auth/HTTP exceptions → translated message + matching status
 *   3. Anything else → friendly message + correlation ID + 500, full exception logged
 *
 * Runs before ExceptionSubscriber and HtmlErrorSubscriber so XHR requests never
 * receive an HTML error page (which the JS fetch handlers can't parse).
 */
class AjaxExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire('%kernel.environment%')]
        private string $appEnv,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 1],
        ];
    }

    /**
     * Replaces an uncaught exception on an XHR/JSON panel route with a JSON
     * error response (mapped status; 5xx get a logged correlation id); no-op for
     * API/`/dnsmgr` routes and non-AJAX requests.
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $path = $request->getPathInfo();

        if (str_starts_with($path, '/api/') || str_starts_with($path, '/dnsmgr')) {
            return;
        }

        if (!$this->isAjax($request)) {
            return;
        }

        $throwable = $event->getThrowable();
        [$status, $payload] = $this->mapException($throwable);

        if ($status >= 500) {
            $errorId = $this->generateErrorId();
            $this->logger->error('Unhandled exception on AJAX panel route', [
                'error_id' => $errorId,
                'path' => $path,
                'method' => $request->getMethod(),
                'exception' => $throwable,
            ]);

            $payload = [
                'general' => $this->translator->trans('error.unexpected_with_ref', ['%ref%' => $errorId]),
            ];

            $body = ['success' => false, 'errors' => $payload, 'error_id' => $errorId];

            if ($this->appEnv === 'dev') {
                $body['debug'] = [
                    'class' => $throwable::class,
                    'message' => $throwable->getMessage(),
                ];
            }

            $response = new JsonResponse($body, $status);
            $response->headers->set('X-Error-Id', $errorId);
            $event->setResponse($response);

            return;
        }

        $event->setResponse(new JsonResponse(['success' => false, 'errors' => $payload], $status));
    }

    private function isAjax(Request $request): bool
    {
        if ($request->isXmlHttpRequest()) {
            return true;
        }

        $accept = (string) $request->headers->get('Accept', '');
        return str_contains($accept, 'application/json');
    }

    /**
     * @return array{int, array<string, string>}
     */
    private function mapException(\Throwable $throwable): array
    {
        if ($throwable instanceof RecordValidationException) {
            $errors = [];
            foreach ($throwable->getErrors() as $field => $key) {
                $errors[$field] = $this->translator->trans((string) $key);
            }
            return [422, $errors];
        }

        if ($throwable instanceof QuotaExceededException) {
            return [422, ['general' => $this->translator->trans('error.quota_exceeded', [
                '%limit%' => $throwable->getLimit(),
                '%resource%' => $throwable->getResource(),
            ])]];
        }

        if ($throwable instanceof DomainBlacklistedException) {
            return [422, ['general' => $this->translator->trans('zone.error.domain_blacklisted')]];
        }

        if ($throwable instanceof ZoneAlreadyExistsException) {
            return [409, ['general' => $this->translator->trans('zone.error.already_exists')]];
        }

        if ($throwable instanceof ZoneExistsOnServerException) {
            return [409, ['general' => $this->translator->trans('zone.error.exists_on_server', [
                '%server%' => $throwable->getServerHostname(),
            ])]];
        }

        if ($throwable instanceof PowerDnsException) {
            return [502, ['general' => $this->translator->trans('error.dns_server_unavailable')]];
        }

        if ($throwable instanceof AuthenticationException) {
            return [401, ['general' => $this->translator->trans('error.unauthorized')]];
        }

        if ($throwable instanceof AccessDeniedException) {
            return [403, ['general' => $this->translator->trans('error.403_message')]];
        }

        if ($throwable instanceof NotFoundHttpException) {
            return [404, ['general' => $this->translator->trans('error.404_message')]];
        }

        if ($throwable instanceof HttpExceptionInterface) {
            return [$throwable->getStatusCode(), ['general' => $this->translator->trans('error.generic_message')]];
        }

        return [500, []];
    }

    private function generateErrorId(): string
    {
        return 'R-' . bin2hex(random_bytes(4));
    }
}
