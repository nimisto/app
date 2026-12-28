<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * Renders the error page of non-API routes in the panel layout (with the sidebar
 * when signed in).
 * Skipped in debug mode so Symfony's profiler error page is shown.
 */
class HtmlErrorSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Environment $twig,
        #[Autowire('%kernel.debug%')]
        private bool $debug,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', -2],
        ];
    }

    /**
     * Renders the HTML error page for a
     * non-API route's uncaught exception; skipped in debug mode and if the error
     * template itself fails, leaving Symfony's default handler in place.
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        if ($this->debug) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();

        // Skip API and compat routes (handled by ExceptionSubscriber)
        if (str_starts_with($path, '/api/') || str_starts_with($path, '/dnsmgr')) {
            return;
        }

        $exception = $event->getThrowable();
        $statusCode = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500;

        try {
            $html = $this->twig->render('errors/panel.html.twig', [
                'status_code' => $statusCode,
            ]);
        } catch (\Throwable) {
            // If error template itself fails, let Symfony's default handler take over
            return;
        }

        $response = new Response($html, $statusCode);

        if ($exception instanceof HttpExceptionInterface) {
            $response->headers->add($exception->getHeaders());
        }

        $event->setResponse($response);
    }
}
