<?php
declare(strict_types=1);

use BidSquare\Config\AppConfig;

/** Independent connection for observing a concurrent transaction in a local test only. */
function testObserver(AppConfig $config): PDO
{
    if (PHP_SAPI !== 'cli' || $config->environment() !== 'test'
        || !str_ends_with($config->databaseName(), '_test')
        || !in_array($config->databaseHost(), ['localhost', '127.0.0.1'], true)) {
        throw new LogicException('An observer requires the local test database.');
    }
    $observer = new PDO(
        'mysql:host=' . $config->databaseHost() . ';port=' . $config->databasePort()
            . ';dbname=' . $config->databaseName() . ';charset=utf8mb4',
        $config->databaseUser(), $config->databasePassword(),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 2]
    );
    $observer->exec("SET time_zone = '+00:00'");
    return $observer;
}
