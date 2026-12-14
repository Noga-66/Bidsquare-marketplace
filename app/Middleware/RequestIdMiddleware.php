<?php
declare(strict_types=1);

namespace BidSquare\Middleware;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Support\Logger;

final class RequestIdMiddleware implements MiddlewareInterface
{
    private $logger;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    public function process(Request $request, callable $next): Response
    {
        $requestId = $request->attribute('request_id');
        if (!is_string($requestId) || !preg_match('/\A[a-f0-9]{24}\z/', $requestId)) {
            $requestId = bin2hex(random_bytes(12));
        }
        $this->logger->setRequestId($requestId);
        return $next($request->withAttribute('request_id', $requestId))
            ->withHeader('X-Request-Id', $requestId);
    }
}
