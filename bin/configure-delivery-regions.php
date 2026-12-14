<?php
declare(strict_types=1);

// Explicitly approved local/test trial fee configuration. Default mode performs read-only SQL.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Services\AuthorizationException;
use BidSquare\Services\CatalogValidationException;
use BidSquare\Services\DeliveryScheduleService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

$usage = "Usage: php bin/configure-delivery-regions.php [--plan | --apply] --actor=ACTIVE_ADMIN_ID\n";
if (count($argv) === 2 && in_array($argv[1], array('--help', '-h'), true)) {
    fwrite(STDOUT, $usage . "Default --plan reads current region configuration only.\n"
        . "--apply atomically activates the 27 user-approved trial EGP rates and audits each changed region.\n"
        . "Only APP_ENV=local/test and DB_NAME=bidsquare_test on a loopback database host are allowed. Existing orders and other region names are preserved.\n"
        . "Exit codes: 0 success; 1 operational failure; 2 invalid arguments or denied configuration.\n");
    exit(0);
}
$mode = 'plan';
$actorId = null;
$modeProvided = false;
foreach (array_slice($argv, 1) as $argument) {
    if (in_array($argument, array('--plan', '--apply'), true) && !$modeProvided) {
        $mode = substr($argument, 2);
        $modeProvided = true;
    } elseif (preg_match('/\A--actor=([1-9][0-9]{0,17})\z/', $argument, $match) && $actorId === null) {
        $actorId = (int) $match[1];
    } else {
        fwrite(STDERR, $usage);
        exit(2);
    }
}
if ($actorId === null) { fwrite(STDERR, $usage); exit(2); }
require dirname(__DIR__) . '/autoload.php';
try {
    Environment::load(dirname(__DIR__) . '/.env');
    $config = AppConfig::fromEnvironment();
    $logger = new Logger(dirname(__DIR__) . '/storage/logs', $config->logRetentionDays());
    $service = new DeliveryScheduleService(Database::getInstance($config, $logger), $config);
    $result = $mode === 'apply' ? $service->apply($actorId) : $service->plan($actorId);
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (AuthorizationException $error) {
    fwrite(STDERR, "Delivery configuration denied. Use an active administrator and the dedicated local/test database.\n");
    exit(2);
} catch (CatalogValidationException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(2);
} catch (Throwable $error) {
    if (isset($logger)) { $logger->error('Delivery schedule configuration failed.', array('exception_class' => get_class($error), 'mode' => $mode)); }
    fwrite(STDERR, "Delivery configuration could not complete. Inspect the read-only plan and private application logs before retrying; no migration was attempted.\n");
    exit(1);
}
