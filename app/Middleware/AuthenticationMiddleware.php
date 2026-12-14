<?php
declare(strict_types=1);

namespace BidSquare\Middleware;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Repositories\UserRepository;
use BidSquare\Services\SessionManager;
use BidSquare\Views\View;

final class AuthenticationMiddleware implements MiddlewareInterface
{
    private $sessions;
    private $users;
    private $views;

    public function __construct(SessionManager $sessions, UserRepository $users, View $views)
    {
        $this->sessions = $sessions;
        $this->users = $users;
        $this->views = $views;
    }

    public function process(Request $request, callable $next): Response
    {
        if (!$this->sessions->isStarted()) {
            return $next($request);
        }
        $path = $request->path();
        $protected = $path === '/account' || strpos($path, '/account/') === 0
            || strpos($path, '/admin/') === 0 || strpos($path, '/seller/') === 0
            || in_array($path, array('/products/create', '/products/edit', '/product-image-preview', '/auctions/setup'), true);
        $userId = $this->sessions->userId();
        if ($userId === null) {
            if ($protected && $path !== '/account/suspended') {
                return $this->redirect('/login');
            }
            if ($path === '/account/suspended') {
                return $this->redirect('/login');
            }
            return $next($request);
        }

        $user = $this->users->findAuthContext($userId);
        if ($user === null || !UserRepository::authVersionMatches(
            $this->sessions->authVersion(),
            (int) $user['auth_version']
        )) {
            $this->sessions->rotateAfterInvalidation();
            return $protected ? $this->redirect('/login') : $next($request);
        }
        $request = $request->withAttribute('auth_user', $user);

        if ($user['status'] !== 'active') {
            if ($path === '/logout' || $path === '/account/suspended') {
                return $next($request);
            }
            return $this->redirect('/account/suspended');
        }
        if ($path === '/account/suspended') {
            return $this->redirect('/account');
        }
        return $next($request);
    }

    private function redirect(string $path): Response
    {
        return new Response('', 302, array('Location' => $path, 'Cache-Control' => 'no-store'));
    }
}
