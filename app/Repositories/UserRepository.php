<?php
declare(strict_types=1);

namespace BidSquare\Repositories;

use BidSquare\Database\Database;
use PDO;

final class UserRepository
{
    private $database;

    public function __construct(Database $database)
    {
        $this->database = $database;
    }

    public function findForLogin(string $normalizedEmail): ?array
    {
        $statement = $this->database->connect()->prepare(
            'SELECT id, email, email_normalized, password_hash, status, auth_version '
            . 'FROM users WHERE email_normalized = :email LIMIT 1'
        );
        $statement->execute(array(':email' => $normalizedEmail));
        $user = $statement->fetch();
        return is_array($user) ? $user : null;
    }

    public function findAuthContext(int $userId): ?array
    {
        $statement = $this->database->connect()->prepare(
            'SELECT u.id, u.email, u.status, u.auth_version, GROUP_CONCAT(r.name ORDER BY r.name SEPARATOR ",") AS role_names '
            . 'FROM users u LEFT JOIN user_roles ur ON ur.user_id = u.id '
            . 'LEFT JOIN roles r ON r.id = ur.role_id WHERE u.id = :id GROUP BY u.id LIMIT 1'
        );
        $statement->execute(array(':id' => $userId));
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        $row['roles'] = $row['role_names'] === null || $row['role_names'] === ''
            ? array()
            : explode(',', $row['role_names']);
        unset($row['role_names']);
        return $row;
    }

    public function createRegisteredUser(string $email, string $normalizedEmail, string $passwordHash): int
    {
        $pdo = $this->database->connect();
        $pdo->beginTransaction();
        try {
            $userId = $this->insertAccount($pdo, $email, $normalizedEmail, $passwordHash, true);

            (new AuditLogRepository())->insert($pdo, $userId, 'auth.registered', 'user', $userId, array('role' => 'buyer'));
            $pdo->commit();
            return $userId;
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** Call inside the registration or administrator transaction. */
    public function insertAccount(PDO $pdo, string $email, string $normalized, string $passwordHash, bool $buyer): int
    {
        MarketplaceRepository::statement($pdo,
            'INSERT INTO users (email,email_normalized,password_hash,status,auth_version,created_at,updated_at) '
            . 'VALUES (?,?,?,"active",1,UTC_TIMESTAMP(),UTC_TIMESTAMP())',
            [$email, $normalized, $passwordHash]);
        $id = (int) $pdo->lastInsertId();
        if ($buyer) {
            $grant = MarketplaceRepository::statement($pdo,
                'INSERT INTO user_roles (user_id,role_id,created_at) SELECT ?,id,UTC_TIMESTAMP() FROM roles WHERE name="buyer"', [$id]);
            if ($grant->rowCount() !== 1) { throw new \RuntimeException('Required buyer role is missing.'); }
        }
        return $id;
    }

    public function recordSuccessfulLogin(array $user, string $verifiedHash, ?string $replacementHash): bool
    {
        $pdo = $this->database->connect();
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT status, password_hash, auth_version FROM users WHERE id = :id FOR UPDATE');
            $lock->execute(array(':id' => (int) $user['id']));
            $current = $lock->fetch();
            if (!is_array($current) || $current['status'] !== 'active'
                || !self::verifiedCredentialStateMatches(
                    (string) $current['password_hash'],
                    (int) $current['auth_version'],
                    $verifiedHash,
                    (int) $user['auth_version']
                )) {
                $pdo->rollBack();
                return false;
            }
            if ($replacementHash !== null) {
                $statement = $pdo->prepare(
                    'UPDATE users SET password_hash = :hash, last_login_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() '
                    . 'WHERE id = :id AND status = "active"'
                );
                $statement->execute(array(':hash' => $replacementHash, ':id' => (int) $user['id']));
            } else {
                $statement = $pdo->prepare(
                    'UPDATE users SET last_login_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() '
                    . 'WHERE id = :id AND status = "active"'
                );
                $statement->execute(array(':id' => (int) $user['id']));
            }
            (new AuditLogRepository())->insert($pdo, (int) $user['id'], 'auth.login_succeeded', 'user', (int) $user['id'], array());
            $pdo->commit();
            return true;
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
    }

    /** Compare the row locked for login with the exact credentials/version previously verified. */
    public static function verifiedCredentialStateMatches(
        string $currentHash,
        int $currentVersion,
        string $verifiedHash,
        int $verifiedVersion
    ): bool {
        return hash_equals($verifiedHash, $currentHash) && $verifiedVersion === $currentVersion;
    }

    public static function authVersionMatches(?int $sessionVersion, int $databaseVersion): bool
    {
        return $sessionVersion !== null && $sessionVersion === $databaseVersion;
    }
}
