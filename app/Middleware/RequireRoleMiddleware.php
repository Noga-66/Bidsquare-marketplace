<?php
declare(strict_types=1);

namespace BidSquare\Middleware;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Views\View;
use BidSquare\Support\LoginDestination;

final class RequireRoleMiddleware implements MiddlewareInterface
{
    private $roles;
    private $views;

    public function __construct(array $roles, View $views)
    {
        $allowed = array('buyer', 'seller', 'support', 'admin');
        foreach ($roles as $role) {
            if (!is_string($role) || !in_array($role, $allowed, true)) {
                throw new \InvalidArgumentException('Unknown authorization role.');
            }
        }
        $this->roles = array_values(array_unique($roles));
        $this->views = $views;
    }

    public function process(Request $request, callable $next): Response
    {
        $user = $request->attribute('auth_user');
        if (!is_array($user) || !isset($user['id']) || $user['status'] !== 'active') {
            $destination = LoginDestination::forRequest($request);
            return new Response('', 302, array('Location' => '/login' . ($destination === '' ? '' : '?next=' . rawurlencode($destination)), 'Cache-Control' => 'no-store'));
        }
        $userRoles = isset($user['roles']) && is_array($user['roles']) ? $user['roles'] : array();
        if (count(array_intersect($this->roles, $userRoles)) === 0) {
            return Response::html($this->views->render('errors/403', array(
                'title' => 'Access denied',
                'message' => 'You do not have permission to access this page.',
            )), 403)->withHeader('Cache-Control', 'no-store');
        }
        return $next($request);
    }
}
