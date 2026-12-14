<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use PDOException;
use Throwable;

abstract class TransactionalService
{
    protected $database;

    public function __construct(Database $database) { $this->database = $database; }

    protected function transaction(callable $work)
    {
        $pdo = $this->database->connect();
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $pdo->beginTransaction();
            try {
                $result = $work($pdo);
                $pdo->commit();
                return $result;
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                if ($error instanceof PDOException && in_array((int) ($error->errorInfo[1] ?? 0), array(1205,1213), true)
                    && $attempt < 2) { continue; }
                throw $error;
            }
        }
        throw new \RuntimeException('Transaction could not complete.');
    }
}
