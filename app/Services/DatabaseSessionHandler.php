<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use PDO;
use SessionHandlerInterface;
use SessionIdInterface;
use SessionUpdateTimestampHandlerInterface;

/** Server-side PHP sessions with database persistence and per-session advisory locking. */
final class DatabaseSessionHandler implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface
{
    private $database;
    private $lockedName;

    public function __construct(Database $database)
    {
        $this->database = $database;
        $this->lockedName = null;
    }

    public function open(string $savePath, string $sessionName): bool { return true; }

    public function close(): bool
    {
        $this->releaseLock();
        return true;
    }

    public function read(string $sessionId): string|false
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/i', $sessionId)) {
            return '';
        }
        $pdo = $this->database->connect();
        $lockName = $this->lockName($sessionId);
        $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
        $lock->execute(array(':lock_name' => $lockName));
        if ((int) $lock->fetchColumn() !== 1) {
            throw new \RuntimeException('Session storage is temporarily unavailable.');
        }
        $this->lockedName = $lockName;

        $statement = $pdo->prepare(
            'SELECT session_data FROM auth_sessions WHERE session_id_hash = :id AND expires_at > UTC_TIMESTAMP() LIMIT 1'
        );
        $statement->bindValue(':id', hash('sha256', $sessionId, true), PDO::PARAM_LOB);
        $statement->execute();
        $data = $statement->fetchColumn();
        return $data === false ? '' : (string) $data;
    }

    public function write(string $sessionId, string $data): bool
    {
        $statement = $this->database->connect()->prepare(
            'INSERT INTO auth_sessions (session_id_hash, session_data, expires_at, updated_at) '
            . 'VALUES (:id, :data, TIMESTAMPADD(SECOND, :ttl, UTC_TIMESTAMP()), UTC_TIMESTAMP()) '
            . 'ON DUPLICATE KEY UPDATE session_data = VALUES(session_data), '
            . 'expires_at = VALUES(expires_at), updated_at = UTC_TIMESTAMP()'
        );
        $statement->bindValue(':id', hash('sha256', $sessionId, true), PDO::PARAM_LOB);
        $statement->bindValue(':data', $data, PDO::PARAM_LOB);
        $statement->bindValue(':ttl', max(300, (int) ini_get('session.gc_maxlifetime')), PDO::PARAM_INT);
        return $statement->execute();
    }

    public function destroy(string $sessionId): bool
    {
        if (preg_match('/\A[a-f0-9]{64}\z/i', $sessionId)) {
            $statement = $this->database->connect()->prepare('DELETE FROM auth_sessions WHERE session_id_hash = :id');
            $statement->bindValue(':id', hash('sha256', $sessionId, true), PDO::PARAM_LOB);
            $statement->execute();
        }
        if ($this->lockedName !== null) {
            $this->releaseLock();
        }
        return true;
    }

    public function gc(int $maxLifetime): int|false
    {
        $statement = $this->database->connect()->prepare('DELETE FROM auth_sessions WHERE expires_at <= UTC_TIMESTAMP()');
        $statement->execute();
        return $statement->rowCount();
    }

    public function create_sid(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function validateId(string $sessionId): bool
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/i', $sessionId)) {
            return false;
        }
        $statement = $this->database->connect()->prepare(
            'SELECT 1 FROM auth_sessions WHERE session_id_hash = :id AND expires_at > UTC_TIMESTAMP() LIMIT 1'
        );
        $statement->bindValue(':id', hash('sha256', $sessionId, true), PDO::PARAM_LOB);
        $statement->execute();
        return $statement->fetchColumn() !== false;
    }

    public function updateTimestamp(string $sessionId, string $data): bool
    {
        return $this->write($sessionId, $data);
    }

    private function lockName(string $sessionId): string
    {
        return 'bidsquare_session_' . substr(hash('sha256', $sessionId), 0, 40);
    }

    private function releaseLock(): void
    {
        if ($this->lockedName === null) {
            return;
        }
        $statement = $this->database->connect()->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $statement->execute(array(':lock_name' => $this->lockedName));
        $this->lockedName = null;
    }
}
