<?php
declare(strict_types=1);

namespace BidSquare;

use BidSquare\Http\Request;
use BidSquare\Http\RequestBodyTooLargeException;
use BidSquare\Http\Response;
use BidSquare\Middleware\MiddlewarePipeline;
use BidSquare\Routing\Router;
use BidSquare\Support\ErrorHandler;
use Throwable;

final class Application
{
    private $router;
    private $middleware;
    private $errors;
    private $maxRequestBodyBytes;
    private $maxUploadRequestBytes;

    public function __construct(
        Router $router,
        MiddlewarePipeline $middleware,
        ErrorHandler $errors,
        int $maxRequestBodyBytes = 1048576,
        int $maxUploadRequestBytes = 6291456
    )
    {
        $this->router = $router;
        $this->middleware = $middleware;
        $this->errors = $errors;
        $this->maxRequestBodyBytes = $maxRequestBodyBytes;
        $this->maxUploadRequestBytes = $maxUploadRequestBytes;
    }

    public function maxRequestBodyBytes(): int { return $this->maxRequestBodyBytes; }

    public function handleGlobals(?string $requestId = null): Response
    {
        $requestId = $requestId !== null ? $requestId : bin2hex(random_bytes(12));
        try {
            return $this->handle(Request::fromGlobals($this->maxRequestBodyBytes, $requestId, $this->maxUploadRequestBytes));
        } catch (Throwable $exception) {
            if ($exception instanceof RequestBodyTooLargeException) {
                $requestId = $exception->requestId();
            }
            $response = $this->errors->response($exception, $requestId);
            return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'HEAD'
                ? new Response('', $response->status(), $response->headers()) : $response;
        }
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->middleware->handle($request, function (Request $current): Response {
                return $this->router->dispatch($current);
            });
        } catch (Throwable $exception) {
            $requestId = $request->attribute('request_id');
            $response = $this->errors->response($exception, is_string($requestId) ? $requestId : null);
        }
        return $request->method() === 'HEAD'
            ? new Response('', $response->status(), $response->headers()) : $response;
    }
}
