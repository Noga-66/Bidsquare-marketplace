<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\AdminUserService;
use BidSquare\Services\AuthValidationException;
use BidSquare\Services\SessionManager;
use BidSquare\Views\View;

final class AdminUserController extends BaseController
{
    public function __construct(View $views, private AdminUserService $accounts, private SessionManager $sessions)
    {
        parent::__construct($views);
    }

    public function create(Request $request): Response
    {
        $form = $request->form();
        if ($request->method() === 'POST') {
            try {
                $id = $this->accounts->create((int) $request->attribute('auth_user')['id'],
                    self::field($form, 'email'), self::field($form, 'password'),
                    self::field($form, 'password_confirmation'), self::field($form, 'access'));
                return $this->success('Account #' . $id . ' created.');
            } catch (AuthValidationException $error) {
                return $this->editor($request, null, $error->getMessage());
            }
        }
        return $this->editor($request, null);
    }

    public function edit(Request $request): Response
    {
        $posted = $request->method() === 'POST';
        $id = self::field($posted ? $request->form() : $request->query(), 'id');
        $adminId = (int) $request->attribute('auth_user')['id'];
        try {
            if (!preg_match('/\A[1-9][0-9]{0,17}\z/', $id)) {
                throw new AuthValidationException('Choose an existing account.');
            }
            $account = $this->accounts->account($adminId, (int) $id);
        } catch (AuthValidationException $error) {
            return $this->render('errors/404', [
                'title' => 'Account not found',
                'authUser' => $request->attribute('auth_user'),
                'csrfToken' => $this->sessions->csrfToken(),
            ], 404);
        }
        if ($posted) {
            try {
                $this->accounts->changeEmail($adminId, (int) $id, self::field($request->form(), 'email'));
                return $this->success('Account #' . $id . ' saved.');
            } catch (AuthValidationException $error) {
                return $this->editor($request, $account, $error->getMessage());
            }
        }
        return $this->editor($request, $account);
    }

    private function editor(Request $request, ?array $account, ?string $error = null): Response
    {
        $form = $request->form();
        return $this->render('marketplace/admin-user', [
            'title' => $account ? 'Manage user' : 'Add user',
            'authUser' => $request->attribute('auth_user'),
            'csrfToken' => $this->sessions->csrfToken(),
            'account' => $account,
            'email' => $error === null ? ($account['email'] ?? '') : self::field($form, 'email'),
            'access' => self::field($form, 'access'),
            'error' => $error,
        ], $error === null ? 200 : 422);
    }

    private static function field(array $input, string $name): string
    {
        return is_string($input[$name] ?? null) ? $input[$name] : '';
    }

    private function success(string $message): Response
    {
        $this->sessions->flash('admin_message', $message);
        return new Response('', 303, ['Location' => '/admin/manage?section=users', 'Cache-Control' => 'no-store']);
    }
}
