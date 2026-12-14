<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Repositories\UserRepository;
use PDO;
use PDOException;

final class AdminUserService extends TransactionalService
{
    /** No membership grants browsing only. Public registration still grants buyer. */
    public function create(int $adminId, string $email, string $password, string $confirmation, string $access): int
    {
        $email = AuthenticationService::normalizeEmail($email);
        if (!in_array($access, ['viewer', 'buyer'], true)) {
            throw new AuthValidationException('Choose view-only or buyer access.');
        }
        AuthenticationService::validatePassword($password);
        if ($password !== $confirmation) { throw new AuthValidationException('The passwords do not match.'); }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        try {
            return $this->transaction(function (PDO $pdo) use ($adminId, $email, $hash, $access): int {
                MarketplaceAccess::user($pdo, $adminId, ['admin']);
                $id = (new UserRepository($this->database))->insertAccount($pdo, $email, $email, $hash, $access === 'buyer');
                (new AuditLogRepository())->insert($pdo, $adminId, 'account.created', 'user', $id, ['access' => $access]);
                return $id;
            });
        } catch (PDOException $error) {
            $this->handleDuplicate($error);
            throw $error;
        }
    }

    public function account(int $adminId, int $id): array
    {
        $pdo = $this->database->connect();
        MarketplaceAccess::user($pdo, $adminId, ['admin'], false);
        $row = (new UserRepository($this->database))->findAuthContext($id);
        if (!$row) { throw new AuthValidationException('Choose an existing account.'); }
        return $row;
    }

    public function changeEmail(int $adminId, int $id, string $email): void
    {
        $email = AuthenticationService::normalizeEmail($email);
        try {
            $this->transaction(function (PDO $pdo) use ($adminId, $id, $email): void {
                MarketplaceAccess::user($pdo, $adminId, ['admin']);
                if ($adminId === $id) { throw new AuthValidationException('Choose another account.'); }
                $target = Store::one($pdo, 'SELECT email_normalized FROM users WHERE id=? FOR UPDATE', [$id]);
                if (!$target) { throw new AuthValidationException('Choose an existing account.'); }
                if ($target['email_normalized'] === $email) { return; }
                Store::statement($pdo, 'UPDATE users SET email=?,email_normalized=?,auth_version=auth_version+1,'
                    . 'updated_at=UTC_TIMESTAMP() WHERE id=?', [$email, $email, $id]);
                Store::statement($pdo, 'UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() '
                    . 'WHERE user_id=? AND used_at IS NULL', [$id]);
                (new AuditLogRepository())->insert($pdo, $adminId, 'account.email_changed', 'user', $id, []);
            });
        } catch (PDOException $error) {
            $this->handleDuplicate($error);
            throw $error;
        }
    }

    private function handleDuplicate(PDOException $error): void
    {
        if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
            throw new AuthValidationException('That email address is already in use.', 'email');
        }
    }
}
