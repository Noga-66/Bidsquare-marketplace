<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use BidSquare\Support\Logger;
use PDO;
use RuntimeException;
use Throwable;

final class LoginRateLimiter
{
    private const CLEANUP_LOCK = 'bidsquare_rate_cleanup';
    private const CLEANUP_BATCH = 100;
    private const BUCKET_RETENTION_DAYS = 2;
    private const BLOCKED_AUDIT_INTERVAL_SECONDS = 900;

    private $database;
    private $appKey;
    private $maxAttempts;
    private $windowSeconds;
    private $blockSeconds;
    private $logger;

    public function __construct(
        Database $database,
        string $appKey,
        int $maxAttempts,
        int $windowSeconds,
        int $blockSeconds,
        ?Logger $logger = null
    ) {
        $this->database = $database;
        $this->appKey = $appKey;
        $this->maxAttempts = $maxAttempts;
        $this->windowSeconds = $windowSeconds;
        $this->blockSeconds = $blockSeconds;
        $this->logger = $logger;
    }

    /** Claims both the per-IP and per-email buckets independently of browser sessions. */
    public function claim(string $normalizedEmail, string $remoteAddress, string $purpose = 'login'): bool
    {
        $buckets = $this->buckets($normalizedEmail, $remoteAddress, $purpose);
        $pdo = $this->database->connect();
        $this->cleanupExpiredBuckets($pdo);
        $ipBucket = $buckets['ip'];
        $emailBucket = $buckets['email'];

        $pdo->beginTransaction();
        try {
            // The IP row is inserted and locked first. A blocked IP never creates
            // a new per-email row, preventing trivial table growth by varying email.
            $ip = $this->lockBucket($pdo, $ipBucket);
            $ipAllowed = $this->claimLockedBucket($pdo, $ipBucket, $ip);
            if (!self::shouldCreateEmailBucket($ipAllowed)) {
                $pdo->commit();
                return false;
            }

            $email = $this->lockBucket($pdo, $emailBucket);
            if (!$this->claimLockedBucket($pdo, $emailBucket, $email)) {
                $pdo->commit();
                return false;
            }

            $pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
    }

    /** Emits at most one blocked-login audit event per IP bucket per interval. */
    public function claimBlockedAudit(string $normalizedEmail, string $remoteAddress, string $purpose = 'login'): bool
    {
        $pdo = $this->database->connect();
        $bucket = $this->buckets($normalizedEmail, $remoteAddress, $purpose)['ip'];
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                'UPDATE auth_rate_limits SET last_blocked_audit_at = UTC_TIMESTAMP() '
                . 'WHERE scope = :scope AND bucket_hash = :bucket '
                . 'AND (last_blocked_audit_at IS NULL OR last_blocked_audit_at <= '
                . 'TIMESTAMPADD(SECOND, :cutoff_seconds, UTC_TIMESTAMP()))'
            );
            $statement->bindValue(':scope', $bucket['scope'], PDO::PARAM_STR);
            $statement->bindValue(':bucket', $bucket['hash'], PDO::PARAM_LOB);
            $statement->bindValue(':cutoff_seconds', -self::BLOCKED_AUDIT_INTERVAL_SECONDS, PDO::PARAM_INT);
            $statement->execute();
            $claimed = $statement->rowCount() === 1;
            $pdo->commit();
            return $claimed;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
    }

    public function clear(string $normalizedEmail, string $remoteAddress, string $purpose = 'login'): void
    {
        $pdo = $this->database->connect();
        $buckets = $this->buckets($normalizedEmail, $remoteAddress, $purpose);
        $pdo->beginTransaction();
        try {
            // A valid login resets the caller's source and account attempt windows.
            foreach (array($buckets['ip'], $buckets['email']) as $bucket) {
                $statement = $pdo->prepare('DELETE FROM auth_rate_limits WHERE scope = :scope AND bucket_hash = :bucket');
                $statement->bindValue(':scope', $bucket['scope'], PDO::PARAM_STR);
                $statement->bindValue(':bucket', $bucket['hash'], PDO::PARAM_LOB);
                $statement->execute();
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
    }

    public function accountAuditKey(string $normalizedEmail, string $purpose = 'login'): string
    {
        return hash_hmac('sha256', $purpose . ':email:' . $normalizedEmail, $this->key());
    }

    /** Stable HMAC bucket key helper, also used by isolated policy tests. */
    public static function bucketHash(string $appKey, string $scope, string $value): string
    {
        if (strlen($appKey) !== 64 || !ctype_xdigit($appKey)) {
            throw new RuntimeException('Authentication key is unavailable.');
        }
        return hash_hmac('sha256', $scope . ':' . $value, (string) hex2bin($appKey), true);
    }

    /** Decision for a locked bucket; active blocks are never extended by incoming requests. */
    public static function bucketDecision(
        int $attempts,
        bool $currentlyBlocked,
        bool $blockExpired,
        bool $windowExpired,
        int $maxAttempts
    ): string {
        if ($currentlyBlocked) { return 'deny_active'; }
        if ($blockExpired || $windowExpired) { return 'reset_allow'; }
        return $attempts >= $maxAttempts ? 'start_block' : 'allow';
    }

    public static function shouldCreateEmailBucket(bool $ipAllowed): bool
    {
        return $ipAllowed;
    }

    /** Retention predicate used to define safe cleanup boundaries in tests and operations. */
    public static function isCleanupCandidate(int $updatedAt, ?int $blockedUntil, int $now): bool
    {
        return $updatedAt <= $now - (self::BUCKET_RETENTION_DAYS * 86400)
            && ($blockedUntil === null || $blockedUntil <= $now);
    }

    public static function shouldAuditBlocked(?int $lastAuditAt, int $now): bool
    {
        return $lastAuditAt === null || $lastAuditAt <= $now - self::BLOCKED_AUDIT_INTERVAL_SECONDS;
    }

    private function lockBucket(PDO $pdo, array $bucket): array
    {
        $insert = $pdo->prepare(
            'INSERT IGNORE INTO auth_rate_limits '
            . '(scope, bucket_hash, attempts, window_started_at, blocked_until, last_blocked_audit_at, updated_at) '
            . 'VALUES (:scope, :bucket, 0, UTC_TIMESTAMP(), NULL, NULL, UTC_TIMESTAMP())'
        );
        $insert->bindValue(':scope', $bucket['scope'], PDO::PARAM_STR);
        $insert->bindValue(':bucket', $bucket['hash'], PDO::PARAM_LOB);
        $insert->execute();

        $select = $pdo->prepare(
            'SELECT attempts, '
            . '(blocked_until IS NOT NULL AND blocked_until > UTC_TIMESTAMP()) AS is_blocked, '
            . '(blocked_until IS NOT NULL AND blocked_until <= UTC_TIMESTAMP()) AS block_expired, '
            . '(TIMESTAMPDIFF(SECOND, window_started_at, UTC_TIMESTAMP()) >= :window_seconds) AS window_expired '
            . 'FROM auth_rate_limits WHERE scope = :scope AND bucket_hash = :bucket FOR UPDATE'
        );
        $select->bindValue(':window_seconds', $this->windowSeconds, PDO::PARAM_INT);
        $select->bindValue(':scope', $bucket['scope'], PDO::PARAM_STR);
        $select->bindValue(':bucket', $bucket['hash'], PDO::PARAM_LOB);
        $select->execute();
        $row = $select->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Rate-limit bucket is unavailable.');
        }
        return $row;
    }

    private function claimLockedBucket(PDO $pdo, array $bucket, array $row): bool
    {
        $decision = self::bucketDecision(
            (int) $row['attempts'],
            (int) $row['is_blocked'] === 1,
            (int) $row['block_expired'] === 1,
            (int) $row['window_expired'] === 1,
            $this->maxAttempts
        );
        if ($decision === 'deny_active') {
            return false;
        }

        if ($decision === 'reset_allow') {
            $reset = $pdo->prepare(
                'UPDATE auth_rate_limits SET attempts = 0, window_started_at = UTC_TIMESTAMP(), '
                . 'blocked_until = NULL, updated_at = UTC_TIMESTAMP() '
                . 'WHERE scope = :scope AND bucket_hash = :bucket'
            );
            $reset->bindValue(':scope', $bucket['scope'], PDO::PARAM_STR);
            $reset->bindValue(':bucket', $bucket['hash'], PDO::PARAM_LOB);
            $reset->execute();
        } elseif ($decision === 'start_block') {
            $block = $pdo->prepare(
                'UPDATE auth_rate_limits SET blocked_until = TIMESTAMPADD(SECOND, :seconds, UTC_TIMESTAMP()), '
                . 'updated_at = UTC_TIMESTAMP() WHERE scope = :scope AND bucket_hash = :bucket '
                . 'AND (blocked_until IS NULL OR blocked_until <= UTC_TIMESTAMP())'
            );
            $block->bindValue(':seconds', $this->blockSeconds, PDO::PARAM_INT);
            $block->bindValue(':scope', $bucket['scope'], PDO::PARAM_STR);
            $block->bindValue(':bucket', $bucket['hash'], PDO::PARAM_LOB);
            $block->execute();
            return false;
        }

        $increment = $pdo->prepare(
            'UPDATE auth_rate_limits SET attempts = attempts + 1, updated_at = UTC_TIMESTAMP() '
            . 'WHERE scope = :scope AND bucket_hash = :bucket'
        );
        $increment->bindValue(':scope', $bucket['scope'], PDO::PARAM_STR);
        $increment->bindValue(':bucket', $bucket['hash'], PDO::PARAM_LOB);
        $increment->execute();
        return true;
    }

    private function cleanupExpiredBuckets(PDO $pdo): void
    {
        try {
            $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
            $lock->execute(array(':lock_name' => self::CLEANUP_LOCK));
            if ((int) $lock->fetchColumn() !== 1) { return; }
            try {
                $pdo->exec(
                    'DELETE FROM auth_rate_limits '
                    . 'WHERE updated_at < TIMESTAMPADD(DAY, -' . self::BUCKET_RETENTION_DAYS . ', UTC_TIMESTAMP()) '
                    . 'AND (blocked_until IS NULL OR blocked_until <= UTC_TIMESTAMP()) '
                    . 'ORDER BY updated_at ASC LIMIT ' . self::CLEANUP_BATCH
                );
            } finally {
                $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                $release->execute(array(':lock_name' => self::CLEANUP_LOCK));
                $release->fetchColumn();
            }
        } catch (Throwable $exception) {
            if ($this->logger !== null) {
                $this->logger->warning('Authentication rate-limit cleanup failed.', array(
                    'exception_class' => get_class($exception),
                ));
            }
        }
    }

    private function buckets(string $normalizedEmail, string $remoteAddress, string $purpose): array
    {
        if (!in_array($purpose, array('login', 'reset'), true)) {
            throw new RuntimeException('Unsupported authentication rate-limit scope.');
        }
        $ip = filter_var($remoteAddress, FILTER_VALIDATE_IP) !== false ? $remoteAddress : 'unknown';
        return array(
            'ip' => array(
                'scope' => $purpose . '_ip',
                'hash' => self::bucketHash($this->appKey, $purpose, 'ip:' . $ip),
            ),
            'email' => array(
                'scope' => $purpose . '_email',
                'hash' => self::bucketHash($this->appKey, $purpose, 'email:' . $normalizedEmail),
            ),
        );
    }

    private function key(): string
    {
        if (strlen($this->appKey) !== 64 || !ctype_xdigit($this->appKey)) {
            throw new RuntimeException('Authentication key is unavailable.');
        }
        return (string) hex2bin($this->appKey);
    }
}
