<?php
declare(strict_types=1);

// This command changes auction/order data. Run only after approved, verified migrations.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Services\AuctionService;
use BidSquare\Services\OrderService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

$usage = "Usage: php bin/maintenance.php [--batch=1..200 | --help]\n";
if (count($argv) === 2 && in_array($argv[1], array('--help', '-h'), true)) {
    fwrite(STDOUT, $usage . "Finalizes due auctions, expires unpaid orders, and sends ending-soon alerts.\n"
        . "Requires approved, verified migrations. Concurrent workers for the same database skip without waiting.\n"
        . "Exit codes: 0 completed or another worker holds the lock; 1 operational failure; 2 invalid arguments.\n");
    exit(0);
}
$batch = 50;
if (count($argv) > 2 || (isset($argv[1]) && !preg_match('/\A--batch=([1-9][0-9]{0,2})\z/', $argv[1], $match))) {
    fwrite(STDERR, $usage);
    exit(2);
}
if (isset($match[1])) { $batch = (int) $match[1]; }
if ($batch > 200) {
    fwrite(STDERR, "Batch must be between 1 and 200.\n");
    exit(2);
}

require dirname(__DIR__) . '/autoload.php';
$exitCode = 0;
$result = null;
$lockHeld = false;
try {
    Environment::load(dirname(__DIR__) . '/.env');
    $config = AppConfig::fromEnvironment();
    $logger = new Logger(dirname(__DIR__) . '/storage/logs', $config->logRetentionDays());
    $database = Database::getInstance($config, $logger);
    $pdo = $database->connect();
    // MariaDB advisory locks are connection-owned, survive commits, and release on connection close.
    // Database-scoped names serialize separate checkouts of the same application/database too.
    $lockName = 'bidsquare:maintenance:' . substr(hash('sha256', strtolower($config->databaseName())), 0, 40);
    $acquire = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $acquire->execute(array($lockName));
    $lockResult = $acquire->fetchColumn();
    if ((string) $lockResult === '0') {
        $result = array('status' => 'skipped', 'reason' => 'worker_already_running');
    } elseif ((string) $lockResult !== '1') {
        throw new RuntimeException('Maintenance lock could not be acquired.');
    } else {
        $lockHeld = true;
        // Bound each InnoDB lock wait; services retry rolled-back lock failures at most three times.
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 5');
        $result = array('status' => 'completed', 'auctions_finalized' => null,
            'orders_expired' => null, 'ending_soon_alerts' => null, 'failed_stages' => array());
        $stages = array(
            'auctions_finalized' => static function () use ($database, $batch): int { return (new AuctionService($database))->finalizeDue($batch); },
            'orders_expired' => static function () use ($database, $batch): int { return (new OrderService($database))->expireDue($batch); },
            'ending_soon_alerts' => static function () use ($database, $batch): int { return (new AuctionService($database))->notifyEndingSoon($batch); },
        );
        foreach ($stages as $stage => $work) {
            try {
                $result[$stage] = $work();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $exitCode = 1;
                $result['status'] = 'failed';
                $result['failed_stages'][] = $stage;
                $logger->error('Maintenance stage failed.', array('stage' => $stage, 'exception_class' => get_class($error)));
                // An auction failure must not prevent an independent order-expiry pass.
            }
        }
    }
} catch (Throwable $error) {
    $exitCode = 1;
    if (isset($logger)) { $logger->error('Maintenance worker failed.', array('exception_class' => get_class($error))); }
} finally {
    if ($lockHeld) {
        try {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute(array($lockName));
            if ((string) $release->fetchColumn() !== '1') {
                throw new RuntimeException('Maintenance lock ownership was lost.');
            }
        } catch (Throwable $error) {
            $exitCode = 1;
            if (isset($logger)) { $logger->error('Maintenance lock cleanup failed.', array('exception_class' => get_class($error))); }
            // Process exit closes the nonpersistent PDO connection and frees any surviving lock.
        }
    }
}
if ($exitCode !== 0) {
    if ($result !== null) { $result['status'] = 'failed'; }
    fwrite(STDERR, "Maintenance could not complete. Earlier batches may have committed; check private application logs. Do not rerun migrations.\n");
}
if ($result !== null) {
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL);
}
exit($exitCode);
