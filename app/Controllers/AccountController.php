<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\SessionManager;

final class AccountController extends BaseController
{
    private $sessions;

    public function __construct(\BidSquare\Views\View $views, SessionManager $sessions)
    {
        parent::__construct($views);
        $this->sessions = $sessions;
    }

    public function show(Request $request): Response
    {
        $user = $request->attribute('auth_user');
        if (!is_array($user)) {
            return new Response('', 302, array('Location' => '/login', 'Cache-Control' => 'no-store'));
        }
        $labels = array(
            'buyer' => 'Buyer',
            'seller' => 'Seller',
            'support' => 'Marketplace Support',
            'admin' => 'Administrator',
        );
        $roles = array();
        foreach ((array) $user['roles'] as $role) {
            if (isset($labels[$role])) { $roles[] = $labels[$role]; }
        }
        if (!$roles) { $roles[] = 'User (view only)'; }
        return $this->render('auth/account', array(
            'title' => 'Your account | BidSquare',
            'authUser' => $user,
            'email' => $user['email'],
            'roles' => $roles,
            'csrfToken' => $this->sessions->csrfToken(),
        ));
    }

    public function suspended(Request $request): Response
    {
        $user = $request->attribute('auth_user');
        if (!is_array($user) || $user['status'] === 'active') {
            return new Response('', 302, array('Location' => '/login', 'Cache-Control' => 'no-store'));
        }
        return $this->render('auth/suspended', array(
            'title' => 'Account unavailable | BidSquare',
            'authUser' => $user,
            'csrfToken' => $this->sessions->csrfToken(),
            'deactivated' => $user['status'] === 'deactivated',
        ), 403);
    }
}
