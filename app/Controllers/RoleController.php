<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\AuthorizationException;
use BidSquare\Services\RoleAssignmentService;
use BidSquare\Services\SessionManager;
use BidSquare\Views\View;

final class RoleController
{
    private $roles;

    public function __construct(RoleAssignmentService $roles, private SessionManager $sessions, private ?View $views = null)
    {
        $this->roles = $roles;
    }

    public function assign(Request $request): Response
    {
        $actor = $request->attribute('auth_user');
        $form = $request->form();
        $targetValue = isset($form['user_id']) && is_string($form['user_id']) ? $form['user_id'] : '';
        $role = isset($form['role']) && is_string($form['role']) ? $form['role'] : '';
        $operation = $form['operation'] ?? null;
        if (!is_array($actor) || !isset($actor['id']) || !preg_match('/\A[1-9][0-9]{0,17}\z/', $targetValue)) {
            return $this->denied($request);
        }
        try {
            if ($operation === 'grant') {
                $this->roles->assign((int) $actor['id'], (int) $targetValue, $role);
            } elseif ($operation === 'revoke') {
                $this->roles->revoke((int) $actor['id'], (int) $targetValue, $role);
            } else {
                return $this->denied($request);
            }
            if (stripos((string)$request->header('Accept'),'application/json') !== false) {
                return Response::json(array('status' => 'ok'))->withHeader('Cache-Control','no-store');
            }
            $this->sessions->flash('admin_message', 'Permissions saved for account #' . (int) $targetValue . '.');
            return new Response('',303,array('Location'=>'/admin/manage?section=users','Cache-Control'=>'no-store'));
        } catch (AuthorizationException $exception) {
            return $this->denied($request, $exception->getMessage());
        }
    }

    private function denied(Request $request, string $message = 'Role assignment was denied.'): Response
    {
        if (stripos((string) $request->header('Accept'), 'application/json') !== false) {
            return Response::json(array('error' => $message), 403)->withHeader('Cache-Control', 'no-store');
        }
        if ($this->views !== null) {
            return Response::html($this->views->render('errors/403', array(
                'title' => 'Access denied',
                'message' => $message,
                'authUser' => $request->attribute('auth_user'),
                'csrfToken' => $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
            )), 403)->withHeader('Cache-Control', 'no-store');
        }
        return Response::html(View::escape($message), 403)->withHeader('Cache-Control', 'no-store');
    }
}
