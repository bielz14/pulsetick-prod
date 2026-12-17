<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Every unhandled error under /api answers in the API error format
 * {"error": "<code>", "message": "<text>"} instead of Symfony's HTML error page
 * (unknown route -> 404 not_found, wrong method -> 405 method_not_allowed, crash -> 500).
 *
 * Priority -100: after the security firewall (1) turned auth failures into responses,
 * before ErrorListener (-128) renders HTML. ErrorListener::logKernelException (0) has
 * already logged the exception. With kernel.debug the debug page is kept.
 */
final class ApiExceptionListener
{
    public function __construct(
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug,
    ) {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: -100)]
    public function __invoke(ExceptionEvent $event): void
    {
        if ($this->debug || $event->hasResponse() || !str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }

        $exception = $event->getThrowable();
        $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR;
        $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];
        $text = Response::$statusTexts[$status] ?? 'Error';

        $response = new JsonResponse([
            'error' => match ($status) {
                Response::HTTP_BAD_REQUEST => 'invalid_request',
                Response::HTTP_INTERNAL_SERVER_ERROR => 'internal_error',
                default => strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $text)),
            },
            // Only HTTP exceptions carry a message meant for the client; never leak internals.
            'message' => $exception instanceof HttpExceptionInterface && $status < 500 && '' !== $exception->getMessage()
                ? $exception->getMessage()
                : $text.'.',
        ], $status, $headers);

        $event->setResponse($response);
        $event->allowCustomResponseCode();
    }
}
