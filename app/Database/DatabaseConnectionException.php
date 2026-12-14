<?php
declare(strict_types=1);

namespace BidSquare\Database;

use RuntimeException;

final class DatabaseConnectionException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Database connection is unavailable.');
    }
}
