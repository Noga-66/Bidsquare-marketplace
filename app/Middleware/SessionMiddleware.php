<?php
declare(strict_types=1);

namespace BidSquare\Middleware;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\SessionManager;

final class SessionMiddleware implements MiddlewareInterface
{
    private $sessions;

    public function __construct(SessionManager $sessions)
    {
        $this->sessions = $sessions;
    }

    public function process(Request $request, callable $next): Response
    {
        if ($this->requiresSession($request)) {
            $this->sessions->start();
        }
        return $next($request);
    }

    private function requiresSession(Request $request): bool
    {
        if (!in_array($request->method(), array('GET', 'HEAD', 'OPTIONS'), true)) {
            return true;
        }
        if (in_array($request->path(), array(
            '/', '/help', '/register', '/login', '/logout', '/forgot-password', '/reset-password',
            '/account', '/account/suspended', '/access-denied', '/products/create',
            '/products/edit', '/seller/products', '/product-image-preview', '/auction', '/auction/state', '/auctions/setup', '/product', '/seller-profile',
            '/dashboard','/cart','/checkout','/orders','/order','/watchlist','/notifications','/notifications/feed','/disputes','/dispute',
            '/products', '/products/ajax-search', '/feed', '/category', '/category/jewelry-watches', '/compare',
        ), true)) {
            return true;
        }
        return strpos($request->path(), '/admin/') === 0 || strpos($request->path(), '/account/') === 0;
    }
}
