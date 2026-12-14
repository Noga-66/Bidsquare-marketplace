<?php
declare(strict_types=1);

namespace BidSquare\Database;

use BidSquare\Config\AppConfig;
use BidSquare\Support\Logger;
use PDO;
use PDOException;

final class Database
{
    private static ?self $instance = null;
    private AppConfig $config;
    private Logger $logger;
    private ?PDO $connection = null;

    private function __construct(AppConfig $config, Logger $logger)
    {
        $this->config = $config;
        $this->logger = $logger;
    }

    /** One database per PHP request or CLI process, initialized at its entry point. */
    public static function getInstance(?AppConfig $config = null, ?Logger $logger = null): self
    {
        if (self::$instance === null) {
            if ($config === null || $logger === null) {
                throw new \LogicException('Initialize the database with configuration and a logger first.');
            }
            self::$instance = new self($config, $logger);
        } elseif ($config !== null && $config != self::$instance->config) {
            throw new \LogicException('Database configuration cannot change during a request.');
        }
        return self::$instance;
    }

    private function __clone() {}

    public function __serialize(): array
    {
        throw new \LogicException('Database instances cannot be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('Database instances cannot be restored.');
    }

    public function connect(): PDO
    {
        if ($this->connection instanceof PDO) {
            return $this->connection;
        }

        $dsn = 'mysql:host=' . $this->config->databaseHost()
            . ';port=' . $this->config->databasePort()
            . ';dbname=' . $this->config->databaseName()
            . ';charset=utf8mb4';

        try {
            $this->connection = new PDO($dsn, $this->config->databaseUser(), $this->config->databasePassword(), array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 2,
            ));
            $this->connection->exec("SET time_zone = '+00:00'");
            return $this->connection;
        } catch (PDOException $exception) {
            $this->logger->warning('Database connection failed.', array(
                'exception_class' => get_class($exception),
            ));
            throw new DatabaseConnectionException();
        }
    }

    public function isAvailable(): bool
    {
        try {
            $statement = $this->connect()->query('SELECT 1');
            return $statement !== false && (int) $statement->fetchColumn() === 1;
        } catch (DatabaseConnectionException $exception) {
            return false;
        } catch (PDOException $exception) {
            $this->logger->warning('Database health check failed.', array(
                'exception_class' => get_class($exception),
            ));
            $this->connection = null;
            return false;
        }
    }
}
