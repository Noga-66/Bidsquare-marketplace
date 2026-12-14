<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Repositories\UserRepository;
use BidSquare\Support\InvalidCredentialHash;
use PDO;
use RuntimeException;

final class PasswordResetService
{
    const GENERIC_REQUEST_MESSAGE = 'If the address can receive a reset link, instructions will be available shortly.';
    const GENERIC_INVALID_MESSAGE = 'This reset link is invalid or expired. Request a new link and try again.';

    private $database;
    private $users;
    private $rateLimiter;
    private $delivery;
    private $appUrl;
    private $isLocal;

    public function __construct(
        Database $database,
        UserRepository $users,
        LoginRateLimiter $rateLimiter,
        ?LocalResetLinkDelivery $delivery,
        string $appUrl,
        bool $isLocal
    ) {
        $this->database = $database;
        $this->users = $users;
        $this->rateLimiter = $rateLimiter;
        $this->delivery = $delivery;
        $this->appUrl = $appUrl;
        $this->isLocal = $isLocal;
    }

    public function request(string $email, string $remoteAddress): void
    {
        // Disabled delivery must not create tokens or claim request-rate buckets.
        if (!$this->deliveryAvailable()) { return; }
        try {
            $normalizedEmail = AuthenticationService::normalizeEmail($email);
        } catch (AuthValidationException $exception) {
            return;
        }
        if (!$this->rateLimiter->claim($normalizedEmail, $remoteAddress, 'reset')) {
            return;
        }

        $pdo = $this->database->connect();
        $token = bin2hex(random_bytes(32));
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare('SELECT id, email FROM users WHERE email_normalized = :email AND status = "active" LIMIT 1 FOR UPDATE');
            $find->execute(array(':email' => $normalizedEmail));
            $user = $find->fetch();
            if (!is_array($user)) {
                $pdo->commit();
                return;
            }

            $invalidate = $pdo->prepare(
                'UPDATE password_reset_tokens SET used_at = UTC_TIMESTAMP() '
                . 'WHERE user_id = :user_id AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()'
            );
            $invalidate->execute(array(':user_id' => (int) $user['id']));
            $insert = $pdo->prepare(
                'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at, used_at, created_at) '
                . 'VALUES (:user_id, :hash, TIMESTAMPADD(MINUTE, 30, UTC_TIMESTAMP()), NULL, UTC_TIMESTAMP())'
            );
            $insert->bindValue(':user_id', (int) $user['id'], PDO::PARAM_INT);
            $insert->bindValue(':hash', hash('sha256', $token, true), PDO::PARAM_LOB);
            $insert->execute();
            (new AuditLogRepository())->insert($pdo, (int) $user['id'], 'auth.password_reset_requested', 'user', (int) $user['id'], array());
            $pdo->commit();
            $this->delivery->deliver((string) $user['email'], $token);
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($exception instanceof RuntimeException) { throw $exception; }
            throw new RuntimeException('Password reset request could not be completed.');
        } finally {
            unset($token);
        }
    }

    public function deliveryAvailable(): bool
    {
        return $this->isLocal && $this->delivery instanceof LocalResetLinkDelivery
            && PHP_SAPI === 'cli' && function_exists('stream_isatty')
            && defined('STDIN') && defined('STDOUT')
            && stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    public function complete(string $token, string $newPassword): void
    {
        AuthenticationService::validatePassword($newPassword);
        if (!preg_match('/\A[a-f0-9]{64}\z/i', $token)) {
            throw new AuthValidationException(self::GENERIC_INVALID_MESSAGE);
        }
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('Password could not be secured.');
        }

        $pdo = $this->database->connect();
        $tokenHash = hash('sha256', strtolower($token), true);
        $lookup = $pdo->prepare('SELECT user_id FROM password_reset_tokens WHERE token_hash = :hash LIMIT 1');
        $lookup->bindValue(':hash', $tokenHash, PDO::PARAM_LOB);
        $lookup->execute();
        $userId = $lookup->fetchColumn();
        if ($userId === false) {
            password_verify($newPassword, $this->dummyHash());
            throw new AuthValidationException(self::GENERIC_INVALID_MESSAGE);
        }

        $pdo->beginTransaction();
        try {
            $userLock = $pdo->prepare('SELECT id, status FROM users WHERE id = :id FOR UPDATE');
            $userLock->execute(array(':id' => (int) $userId));
            $user = $userLock->fetch();
            $tokenLock = $pdo->prepare(
                'SELECT id FROM password_reset_tokens '
                . 'WHERE token_hash = :hash AND user_id = :user_id AND used_at IS NULL '
                . 'AND expires_at > UTC_TIMESTAMP() FOR UPDATE'
            );
            $tokenLock->bindValue(':hash', $tokenHash, PDO::PARAM_LOB);
            $tokenLock->bindValue(':user_id', (int) $userId, PDO::PARAM_INT);
            $tokenLock->execute();
            $reset = $tokenLock->fetch();
            if (!is_array($user) || $user['status'] !== 'active' || !is_array($reset)) {
                $pdo->rollBack();
                throw new AuthValidationException(self::GENERIC_INVALID_MESSAGE);
            }

            $update = $pdo->prepare(
                'UPDATE users SET password_hash = :hash, auth_version = auth_version + 1, updated_at = UTC_TIMESTAMP() '
                . 'WHERE id = :id AND status = "active"'
            );
            $update->execute(array(':hash' => $passwordHash, ':id' => (int) $userId));
            $consume = $pdo->prepare(
                'UPDATE password_reset_tokens SET used_at = UTC_TIMESTAMP() '
                . 'WHERE user_id = :id AND used_at IS NULL'
            );
            $consume->execute(array(':id' => (int) $userId));
            (new AuditLogRepository())->insert($pdo, (int) $userId, 'auth.password_reset_completed', 'user', (int) $userId, array());
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($exception instanceof AuthValidationException || $exception instanceof RuntimeException) { throw $exception; }
            throw new RuntimeException('Password reset could not be completed.');
        }
    }

    private function dummyHash(): string
    {
        return InvalidCredentialHash::value();
    }
}
