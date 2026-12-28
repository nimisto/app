<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Handles CORS preflight (OPTIONS) requests for the API.
 *
 * In production, nginx handles OPTIONS before it reaches Symfony.
 * This subscriber acts as a safety net for dev and edge cases.
 */
final class ApiCorsSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly string $appUrl,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 250],
            KernelEvents::RESPONSE => ['onKernelResponse', 0],
        ];
    }

    /**
     * Short-circuits a CORS preflight (`OPTIONS`) on an `/api/**` route with a
     * 204 carrying the CORS headers; ignores other methods and non-API paths.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        if ($request->getMethod() !== 'OPTIONS') {
            return;
        }

        $response = new Response('', Response::HTTP_NO_CONTENT);
        $this->addCorsHeaders($response, $request->headers->get('Origin', ''));
        $event->setResponse($response);
    }

    /**
     * Stamps the CORS headers on every `/api/**` response that carried an
     * `Origin`, reflecting the origin only when it matches the allow-list.
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        $origin = $request->headers->get('Origin', '');
        if ($origin !== '') {
            $this->addCorsHeaders($event->getResponse(), $origin);
        }
    }

    private function addCorsHeaders(Response $response, string $origin): void
    {
        if ($origin !== '' && $this->isAllowedOrigin($origin)) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
        }

        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, Accept');
        $response->headers->set('Access-Control-Max-Age', '86400');
        $response->headers->set('Vary', 'Origin');
    }

    /** Only the panel itself, at the origin of `APP_URL`, may call the API from a browser. */
    private function isAllowedOrigin(string $origin): bool
    {
        $url = parse_url($this->appUrl);

        if (!isset($url['scheme'], $url['host'])) {
            return false;
        }

        $port = isset($url['port']) ? ':' . $url['port'] : '';

        return strtolower($origin) === strtolower($url['scheme'] . '://' . $url['host'] . $port);
    }
}
