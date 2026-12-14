<?php
declare(strict_types=1);

namespace BidSquare\Support;

use BidSquare\Http\Response;
use BidSquare\Http\RequestBodyTooLargeException;
use BidSquare\Views\View;
use BidSquare\Services\AuthorizationException;
use ErrorException;
use Throwable;

final class ErrorHandler
{
    private $logger;
    private $views;

    public function __construct(Logger $logger, View $views)
    {
        $this->logger = $logger;
        $this->views = $views;
    }

    public function register(): void
    {
        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(function (Throwable $exception): void {
            $this->response($exception)->send();
        });
    }

    public function response(Throwable $exception, ?string $requestId = null): Response
    {
        if ($requestId !== null && preg_match('/\A[a-f0-9]{24}\z/', $requestId)) {
            $this->logger->setRequestId($requestId);
        } else {
            $requestId = null;
        }
        $this->logger->error('Unhandled application exception.', array(
            'exception_class' => get_class($exception),
            'source_file' => basename($exception->getFile()),
            'source_line' => $exception->getLine(),
        ));

        try {
            $isTooLarge = $exception instanceof RequestBodyTooLargeException;
            $isForbidden = $exception instanceof AuthorizationException;
            $status = $isTooLarge ? 413 : ($isForbidden ? 403 : 500);
            $template = $isTooLarge ? 'errors/413' : ($isForbidden ? 'errors/403' : 'errors/500');
            $body = $this->views->render($template, array(
                'title' => $isTooLarge ? 'Request too large' : ($isForbidden ? 'Access denied' : 'Something went wrong'),
                'message' => $isForbidden ? 'You do not have permission to perform this action.' : null,
                'requestId' => $requestId,
            ));
        } catch (Throwable $renderException) {
            $body = '<!doctype html><html lang="en"><meta charset="utf-8"><title>Error</title><h1>Something went wrong</h1></html>';
            $status = 500;
        }

        $response = Response::html($body, isset($status) ? $status : 500)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Content-Security-Policy', "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'")
            ->withHeader('Cache-Control', 'no-store');
        return $requestId !== null ? $response->withHeader('X-Request-Id', $requestId) : $response;
    }
}
