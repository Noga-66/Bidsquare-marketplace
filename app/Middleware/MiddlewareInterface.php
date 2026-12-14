<?php
declare(strict_types=1);

namespace BidSquare\Middleware;

use BidSquare\Http\Request;
use BidSquare\Http\Response;

interface MiddlewareInterface
{
    public function process(Request $request, callable $next): Response;
}
