<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Services\MarketplaceAccess;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

$stockRoot = dirname(__DIR__);
$pdo = null;
try {
    $options = array();
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--apply') {
            $key = 'apply'; $value = true;
        } elseif (preg_match('/\A--(stock|actor-admin)=([1-9][0-9]{0,17})\z/', $argument, $match)) {
            $key = $match[1]; $value = $match[2];
        } else {
            throw new RuntimeException('Use --stock=1..999999; database writes additionally require --apply --actor-admin=ID.');
        }
        if (array_key_exists($key, $options)) { throw new RuntimeException('Each option may be supplied only once.'); }
        $options[$key] = $value;
    }
    $target = (int) ($options['stock'] ?? '100');
    if ($target < 1 || $target > 999999) { throw new RuntimeException('Choose stock from 1 to 999999.'); }
    $apply = ($options['apply'] ?? false) === true;
    if ($apply && (!isset($options['stock']) || !isset($options['actor-admin']))) {
        throw new RuntimeException('Applying changes requires explicit --stock=N and --actor-admin=ID.');
    }

    Environment::load($stockRoot . '/.env');
    $config = AppConfig::fromEnvironment();
    if (!in_array($config->environment(), array('local', 'test'), true)
        || !preg_match('/\A[A-Za-z0-9_]+_test\z/', $config->databaseName())
        || !in_array($config->databaseHost(), array('127.0.0.1', 'localhost'), true)) {
        throw new RuntimeException('This utility requires a local or test environment and a loopback *_test database.');
    }

    $mapPath = $stockRoot . '/storage/local-runtime/demo-catalog.json';
    foreach (array($stockRoot . '/storage', dirname($mapPath), $mapPath) as $path) {
        if (is_link($path)) { throw new RuntimeException('The demo map path must not contain symbolic links.'); }
    }
    if (!is_file($mapPath) || !is_readable($mapPath)) { throw new RuntimeException('A readable local demo map is required.'); }
    $size = filesize($mapPath);
    if (!is_int($size) || $size < 1 || $size > 65536) { throw new RuntimeException('The demo map is invalid.'); }
    $contents = file_get_contents($mapPath, false, null, 0, 65537);
    if (!is_string($contents) || strlen($contents) > 65536) { throw new RuntimeException('The demo map is invalid.'); }
    $map = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
    unset($contents);
    if (!is_array($map) || ($map['demo'] ?? false) !== true
        || ($map['database'] ?? '') !== $config->databaseName()
        || !is_array($map['images'] ?? null) || count($map['images']) > 500) {
        throw new RuntimeException('The demo map must match the configured test database and contain at most 500 images.');
    }
    $seller = (string) ($map['seller_id'] ?? '');
    if (!preg_match('/\A[1-9][0-9]{0,17}\z/', $seller) || (string) (int) $seller !== $seller) {
        throw new RuntimeException('The demo map must name a valid seller.');
    }
    $sellerId = (int) $seller;
    $ids = array();
    foreach ($map['images'] as $mappedId => $imageSlug) {
        $mappedId = (string) $mappedId;
        if (!preg_match('/\A[1-9][0-9]{0,17}\z/', $mappedId)
            || (string) (int) $mappedId !== $mappedId || !is_string($imageSlug) || $imageSlug === '') {
            throw new RuntimeException('The demo map contains an invalid product reference.');
        }
        $ids[] = (int) $mappedId;
    }
    $ids = array_values(array_unique($ids));
    sort($ids, SORT_NUMERIC);
    unset($map);

    if (!$apply) {
        // Offline planning does not instantiate a database, logger, or application.
        fwrite(STDOUT, json_encode(array(
            'mode' => 'offline_plan', 'database_connected' => false, 'mapped_products' => count($ids),
            'scope' => 'Mapped demo seller products only; fixed price, approved, no auction record; current stock 0..8 and below target.',
            'target_stock_on_hand' => $target, 'reserved_quantities_preserved' => true,
            'affected_products' => 'Unknown until separately authorized database execution.',
        ), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(0);
    }

    $actorId = (int) $options['actor-admin'];
    $database = Database::getInstance($config, new Logger($stockRoot . '/storage/logs', $config->logRetentionDays()));
    $pdo = $database->connect();
    if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== $config->databaseName()) {
        throw new RuntimeException('The selected database does not match the configured test database.');
    }
    $pdo->beginTransaction();
    MarketplaceAccess::user($pdo, $actorId, array('admin'));
    MarketplaceAccess::user($pdo, $sellerId, array('seller'));
    $lookup = $pdo->prepare('SELECT seller_id, title, description, condition_label, purchase_type, status, stock_on_hand, reserved_quantity FROM products WHERE id = ? FOR UPDATE');
    $auction = $pdo->prepare('SELECT id FROM auctions WHERE product_id = ? LIMIT 1');
    $changes = array();
    foreach ($ids as $id) {
        $lookup->execute(array($id));
        $product = $lookup->fetch();
        if (!is_array($product) || (int) $product['seller_id'] !== $sellerId
            || strpos((string) $product['title'], 'Demo | ') !== 0
            || strpos((string) $product['description'], 'DEMO ONLY:') !== 0 || $product['condition_label'] !== 'Demo item') {
            throw new RuntimeException('A mapped product no longer matches the demo fixture; all changes were rolled back.');
        }
        $before = (int) $product['stock_on_hand'];
        $reserved = (int) $product['reserved_quantity'];
        if ($before < 0 || $reserved < 0 || $reserved > $before) {
            throw new RuntimeException('A mapped product has inconsistent stock; all changes were rolled back.');
        }
        if ($product['purchase_type'] !== 'fixed' || $product['status'] !== 'approved' || $before > 8 || $before >= $target) { continue; }
        $auction->execute(array($id));
        if ($auction->fetchColumn() !== false) { continue; }
        $changes[] = array('product_id' => $id, 'before' => $before, 'after' => $target, 'reserved_quantity' => $reserved);
    }
    $update = $pdo->prepare('UPDATE products SET stock_on_hand = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?');
    $audit = new AuditLogRepository();
    foreach ($changes as $change) {
        $update->execute(array($target, $change['product_id']));
        $audit->insert($pdo, $actorId, 'catalog.demo_stock_replenished', 'product', $change['product_id'], array(
            'stock_before' => $change['before'], 'stock_after' => $target,
            'reserved_quantity' => $change['reserved_quantity'], 'local_demo_only' => true,
        ));
    }
    $pdo->commit();
    fwrite(STDOUT, json_encode(array('mode' => 'applied', 'updated_products' => count($changes),
        'skipped_products' => count($ids) - count($changes), 'changes' => $changes,
        'reservations_orders_payments_preserved' => true), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (Throwable $failure) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) { $pdo->rollBack(); }
    // Database errors can contain private connection details; print only deliberate validation messages.
    $message = get_class($failure) === RuntimeException::class ? $failure->getMessage() : 'Demo stock preparation stopped; no successful change is claimed.';
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
