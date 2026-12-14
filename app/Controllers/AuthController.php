<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\AuthValidationException;
use BidSquare\Services\AuthenticationService;
use BidSquare\Services\PasswordResetService;
use BidSquare\Services\SessionManager;
use BidSquare\Services\LogoutCoordinator;
use BidSquare\Support\Logger;
use BidSquare\Support\LoginDestination;
use BidSquare\Views\View;

final class AuthController extends BaseController
{
    private $auth;
    private $resets;
    private $sessions;
    private $logger;

    public function __construct(
        View $views,
        AuthenticationService $auth,
        PasswordResetService $resets,
        SessionManager $sessions,
        Logger $logger
    ) {
        parent::__construct($views);
        $this->auth = $auth;
        $this->resets = $resets;
        $this->sessions = $sessions;
        $this->logger = $logger;
    }

    public function registerForm(Request $request): Response
    {
        $query = $request->query();
        $next = LoginDestination::normalize(isset($query['next']) && is_string($query['next']) ? $query['next'] : '');
        if ($request->attribute('auth_user') !== null) { return $this->redirect($next !== '' ? $next : '/account'); }
        return $this->render('auth/register', array(
            'title' => 'Create your account | BidSquare',
            'csrfToken' => $this->sessions->csrfToken(),
            'message' => $this->sessions->flash('message'),
            'error' => null,
            'email' => '',
            'next' => $next,
        ));
    }

    public function register(Request $request): Response
    {
        $email = $this->input($request, 'email');
        $password = $this->input($request, 'password');
        $confirmation = $this->input($request, 'password_confirmation');
        $next = LoginDestination::normalize($this->input($request, 'next'));
        try {
            if ($password !== $confirmation) {
                throw new AuthValidationException('The password confirmation does not match.', 'password_confirmation');
            }
            $this->auth->register($email, $password);
            $this->sessions->flash('message', 'Your account is ready. Sign in to continue.');
            return $this->redirect('/login' . ($next !== '' ? '?next=' . rawurlencode($next) : ''));
        } catch (AuthValidationException $exception) {
            return $this->render('auth/register', array(
                'title' => 'Create your account | BidSquare',
                'csrfToken' => $this->sessions->csrfToken(),
                'message' => null,
                'error' => $exception->getMessage(),
                'email' => $email,
                'next' => $next,
            ), 422);
        }
    }

    public function loginForm(Request $request): Response
    {
        $query = $request->query();
        $next = LoginDestination::normalize(isset($query['next']) && is_string($query['next']) ? $query['next'] : '');
        if ($request->attribute('auth_user') !== null) { return $this->redirect($next !== '' ? $next : '/account'); }
        return $this->render('auth/login', array(
            'title' => 'Sign in | BidSquare',
            'csrfToken' => $this->sessions->csrfToken(),
            'message' => $this->sessions->flash('message'),
            'error' => null,
            'email' => '',
            'next' => $next,
        ));
    }

    public function login(Request $request): Response
    {
        $email = $this->input($request, 'email');
        $password = $this->input($request, 'password');
        $next = LoginDestination::normalize($this->input($request, 'next'));
        try {
            $user = $this->auth->login($email, $password, $request->remoteAddress());
            $this->sessions->authenticate((int) $user['id'], (int) $user['auth_version']);
            return $this->redirect($next !== '' ? $next : '/account');
        } catch (AuthValidationException $exception) {
            return $this->render('auth/login', array(
                'title' => 'Sign in | BidSquare',
                'csrfToken' => $this->sessions->csrfToken(),
                'message' => null,
                'error' => $exception->getMessage(),
                'email' => $email,
                'next' => $next,
            ), $exception->getMessage() === AuthenticationService::RATE_LIMIT_ERROR ? 429 : 422);
        }
    }

    public function logout(Request $request): Response
    {
        $user = $request->attribute('auth_user');
        $cookie = (new LogoutCoordinator())->execute(
            function (): string { return $this->sessions->logout(); },
            function () use ($user): void {
                if (is_array($user) && isset($user['id'])) {
                    $this->auth->auditSecurityEvent((int) $user['id'], 'auth.logout', 'user', (int) $user['id']);
                }
            },
            function (\Throwable $exception): void {
                $this->logger->warning('Logout audit recording failed after session invalidation.', array(
                    'exception_class' => get_class($exception),
                ));
            }
        );
        return new Response('', 303, array('Location' => '/login', 'Set-Cookie' => $cookie, 'Cache-Control' => 'no-store'));
    }

    public function forgotForm(Request $request): Response
    {
        return $this->render('auth/forgot-password', array(
            'title' => 'Reset your password | BidSquare',
            'deliveryAvailable' => $this->resets->deliveryAvailable(),
            'csrfToken' => $this->sessions->csrfToken(),
            'message' => $this->sessions->flash('message'),
            'error' => null,
            'email' => '',
        ));
    }

    public function forgot(Request $request): Response
    {
        $deliveryAvailable = $this->resets->deliveryAvailable();
        if ($deliveryAvailable) {
            $this->resets->request($this->input($request, 'email'), $request->remoteAddress());
        }
        return $this->render('auth/forgot-password', array(
            'title' => 'Reset your password | BidSquare',
            'deliveryAvailable' => $deliveryAvailable,
            'csrfToken' => $this->sessions->csrfToken(),
            'message' => $deliveryAvailable ? PasswordResetService::GENERIC_REQUEST_MESSAGE : null,
            'error' => null,
            'email' => '',
        ));
    }

    public function resetForm(Request $request): Response
    {
        return $this->render('auth/reset-password', array(
            'title' => 'Choose a new password | BidSquare',
            'csrfToken' => $this->sessions->csrfToken(),
            'message' => null,
            'error' => null,
        ));
    }

    public function reset(Request $request): Response
    {
        $wantsJson = stripos((string) $request->header('Accept'), 'application/json') !== false;
        try {
            if ($this->input($request, 'password') !== $this->input($request, 'password_confirmation')) {
                throw new AuthValidationException('The password confirmation does not match.', 'password_confirmation');
            }
            $this->resets->complete($this->input($request, 'token'), $this->input($request, 'password'));
            $this->sessions->rotateAfterInvalidation();
            $this->sessions->flash('message', 'Your password has been changed. Sign in with your new password.');
            if ($wantsJson) {
                return Response::json(array('redirect' => '/login'))->withHeader('Cache-Control', 'no-store');
            }
            return $this->redirect('/login');
        } catch (AuthValidationException $exception) {
            if ($wantsJson) {
                return Response::json(array('error' => $exception->getMessage()), 422)->withHeader('Cache-Control', 'no-store');
            }
            return $this->render('auth/reset-password', array(
                'title' => 'Choose a new password | BidSquare',
                'csrfToken' => $this->sessions->csrfToken(),
                'message' => null,
                'error' => $exception->getMessage(),
            ), 422);
        }
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->form();
        return isset($value[$key]) && is_string($value[$key]) ? $value[$key] : '';
    }

    private function redirect(string $path): Response
    {
        return new Response('', 303, array('Location' => $path, 'Cache-Control' => 'no-store'));
    }
}
