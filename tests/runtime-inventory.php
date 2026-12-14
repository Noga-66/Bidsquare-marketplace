<?php
declare(strict_types=1);

// Read-only guard for preexisting business data during explicitly requested test runs.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

$mode = $argv[1] ?? '';
if (count($argv) !== 2 || !in_array($mode, array('--capture', '--verify'), true)) { exit(2); }
$file = dirname(__DIR__) . '/storage/local-runtime/test-baseline-20261213.json';
try {
    Environment::load(dirname(__DIR__) . '/.env');
    $config = AppConfig::fromEnvironment();
    if ($config->environment() !== 'test' || $config->databaseName() !== 'bidsquare_test'
        || !in_array($config->databaseHost(), array('127.0.0.1', 'localhost'), true)) {
        throw new RuntimeException('Dedicated local test environment required.');
    }
    $pdo = (Database::getInstance($config, new Logger(dirname(__DIR__) . '/storage/logs')))->connect();
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'bidsquare_test') { throw new RuntimeException('Unexpected database.'); }
    $tables = array('users', 'categories', 'products', 'product_images', 'auctions', 'bids',
        'delivery_regions', 'orders', 'order_items', 'stock_reservations', 'payment_attempts',
        'shipments', 'reviews', 'disputes', 'dispute_messages', 'dispute_status_history');
    if ($mode === '--capture' && file_exists($file)) { throw new RuntimeException('Baseline already exists; refusing to overwrite.'); }
    $baseline = $mode === '--verify' ? json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR) : array();
    $report = array(); $changed = array();
    $pdo->beginTransaction();
    foreach ($tables as $table) {
        $max = $mode === '--verify' ? (int) $baseline[$table]['max_id'] : (int) $pdo->query('SELECT COALESCE(MAX(id),0) FROM `' . $table . '`')->fetchColumn();
        // Credentials/active token material is never written: only aggregate hashes and counts.
        $columns = $table === 'users' ? 'id,status,auth_version' : '*';
        $statement = $pdo->query('SELECT ' . $columns . ' FROM `' . $table . '` WHERE id <= ' . $max . ' ORDER BY id');
        $hash = hash_init('sha256'); $count = 0;
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) { hash_update($hash, serialize($row)); $count++; }
        $report[$table] = array('max_id' => $max, 'count' => $count, 'sha256' => hash_final($hash));
        if ($mode === '--verify' && $report[$table] !== $baseline[$table]) { $changed[] = $table; }
    }
    $pdo->rollBack();
    if ($mode === '--capture') {
        if (file_put_contents($file, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) { throw new RuntimeException('Cannot write baseline.'); }
        echo 'Captured aggregate fingerprints for ', count($tables), " preexisting business tables. No database writes.\n";
    } elseif ($changed) {
        echo 'Preexisting rows changed in: ', implode(', ', $changed), ". Review required.\n";
        exit(1);
    } else { echo 'Verified preexisting rows unchanged across ', count($tables), " business tables.\n"; }
} catch (Throwable $failure) {
    if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
    fwrite(STDERR, "Inventory could not complete; database details withheld.\n"); exit(1);
}
