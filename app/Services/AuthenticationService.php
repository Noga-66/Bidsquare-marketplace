<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Repositories\UserRepository;
use BidSquare\Support\Logger;
use BidSquare\Support\InvalidCredentialHash;
use PDOException;
use RuntimeException;

final class AuthenticationService
{
    const GENERIC_LOGIN_ERROR = 'Email or password is incorrect.';
    const RATE_LIMIT_ERROR = 'Sign-in is temporarily unavailable. Try again later.';
    const DUMMY_PASSWORD = 'BidSquare invalid account timing sentinel';

    private $database;
    private $users;
    private $appKey;
    private $maxAttempts;
    private $windowSeconds;
    private $blockSeconds;
    private $rateLimiter;
    private $logger;

    public function __construct(
        Database $database,
        UserRepository $users,
        string $appKey,
        int $maxAttempts,
        int $windowSeconds,
        int $blockSeconds,
        ?Logger $logger = null
    ) {
        $this->database = $database;
        $this->users = $users;
        $this->appKey = $appKey;
        $this->maxAttempts = $maxAttempts;
        $this->windowSeconds = $windowSeconds;
        $this->blockSeconds = $blockSeconds;
        $this->rateLimiter = null;
        $this->logger = $logger;
    }

    public static function normalizeEmail(string $email): string
    {
        $email = trim($email);
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new AuthValidationException('Enter a valid email address.', 'email');
        }
        return strtolower($email);
    }

    public static function validatePassword(string $password): void
    {
        if (strlen($password) < 12 || strlen($password) > 72 || strpos($password, "\0") !== false
            || preg_match('/\A\s+\z/u', $password)) {
            throw new AuthValidationException('Use a password between 12 and 72 bytes; avoid a password made only of spaces.', 'password');
        }
    }

    public function register(string $email, string $password): int
    {
        $normalizedEmail = self::normalizeEmail($email);
        self::validatePassword($password);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($hash)) {
            throw new RuntimeException('Password could not be secured.');
        }
        try {
            return $this->users->createRegisteredUser($normalizedEmail, $normalizedEmail, $hash);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new AuthValidationException('We could not create an account with those details. Check the information or sign in.', 'email');
            }
            throw $exception;
        }
    }

    /** Returns an active account or throws a generic failure; no email existence signal is returned. */
    public function login(string $email, string $password, string $remoteAddress): array
    {
        $normalizedEmail = self::normalizeEmail($email);
        $limiter = $this->limiter();
        if (!$limiter->claim($normalizedEmail, $remoteAddress)) {
            password_verify($password, $this->dummyHash());
            if ($limiter->claimBlockedAudit($normalizedEmail, $remoteAddress)) {
                $this->recordFailure($limiter->accountAuditKey($normalizedEmail));
            }
            throw new AuthValidationException(self::RATE_LIMIT_ERROR);
        }

        $user = $this->users->findForLogin($normalizedEmail);
        $hash = is_array($user) ? (string) $user['password_hash'] : $this->dummyHash();
        $validPassword = password_verify($password, $hash);
        if (!$validPassword || !is_array($user) || $user['status'] !== 'active') {
            $this->recordFailure($limiter->accountAuditKey($normalizedEmail));
            throw new AuthValidationException(self::GENERIC_LOGIN_ERROR);
        }

        $replacementHash = password_needs_rehash($hash, PASSWORD_DEFAULT)
            ? password_hash($password, PASSWORD_DEFAULT)
            : null;
        if ($replacementHash !== null && !is_string($replacementHash)) {
            throw new RuntimeException('Password could not be secured.');
        }
        if (!$this->users->recordSuccessfulLogin($user, $hash, $replacementHash)) {
            throw new AuthValidationException(self::GENERIC_LOGIN_ERROR);
        }
        $limiter->clear($normalizedEmail, $remoteAddress);
        return $user;
    }

    public function auditSecurityEvent(?int $actor, string $action, string $entityType, ?int $entityId, array $metadata = array()): void
    {
        (new AuditLogRepository())->insert($this->database->connect(), $actor, $action, $entityType, $entityId, $metadata);
    }

    private function recordFailure(string $accountKey): void
    {
        $this->auditSecurityEvent(null, 'auth.login_failed', 'account_key', null, array('key' => $accountKey));
    }

    private function limiter(): LoginRateLimiter
    {
        if (!$this->rateLimiter instanceof LoginRateLimiter) {
            $this->rateLimiter = new LoginRateLimiter(
                $this->database,
                $this->appKey,
                $this->maxAttempts,
                $this->windowSeconds,
                $this->blockSeconds,
                $this->logger
            );
        }
        return $this->rateLimiter;
    }

    private function dummyHash(): string
    {
        return InvalidCredentialHash::value();
    }
}
