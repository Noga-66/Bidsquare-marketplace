<?php
declare(strict_types=1);

namespace BidSquare\Middleware;

use BidSquare\Http\Request;
use BidSquare\Http\Response;

final class MiddlewarePipeline
{
    private $middleware;

    public function __construct(array $middleware)
    {
        foreach ($middleware as $item) {
            if (!$item instanceof MiddlewareInterface) {
                throw new \InvalidArgumentException('Every middleware must implement MiddlewareInterface.');
            }
        }
        $this->middleware = array_values($middleware);
    }

    public function handle(Request $request, callable $destination): Response
    {
        $next = function (Request $current) use ($destination): Response {
            return $destination($current);
        };

        foreach (array_reverse($this->middleware) as $middleware) {
            $downstream = $next;
            $next = function (Request $current) use ($middleware, $downstream): Response {
                return $middleware->process($current, $downstream);
            };
        }

        return $next($request);
    }
}
