<?php
declare(strict_types=1);

/** Private stdin/stdout coordinator for browser-commerce.ps1. No credential files or schema changes. */
if (PHP_SAPI !== 'cli' || $argv !== array($argv[0], '--allow-test-writes')) { exit(2); }
ini_set('display_errors', '0');
define('BIDSQUARE_CONCURRENCY_HELPERS_ONLY', true);
require __DIR__ . '/concurrency-marketplace.php';

use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Services\AuctionService;
use BidSquare\Services\OrderService;
use BidSquare\Services\ProductImageService;
use BidSquare\Services\ProductListingService;
use BidSquare\Support\Logger;

function browserFixtureReply(array $payload): void { fwrite(STDOUT, json_encode($payload, JSON_THROW_ON_ERROR) . "\n"); fflush(STDOUT); }
function browserFixtureInput(): ?array {
    $line = fgets(STDIN, 16385);
    if ($line === false) { return null; }
    if (strlen($line) > 16384) { throw new RuntimeException('Oversized fixture command.'); }
    return json_decode($line, true, 16, JSON_THROW_ON_ERROR);
}

$fixtures = array('marker' => 'browser_' . bin2hex(random_bytes(8)), 'products' => array(), 'auctions' => array(), 'users' => array());
$exit = 1;
try {
    $config = concurrencyEnvironment(); list($database, $pdo) = concurrencyDatabase($config); concurrencyApprovedSchema($pdo);
    $input = browserFixtureInput();
    if (($input['action'] ?? '') !== 'setup' || !is_string($input['password'] ?? null) || strlen($input['password']) < 24) { throw new RuntimeException('Setup protocol rejected.'); }
    foreach (array('seller', 'admin') as $role) {
        $id = concurrencyUser($pdo, $fixtures['marker'], $role); $fixtures['users'][$role] = $id;
        Store::statement($pdo, 'UPDATE users SET password_hash=? WHERE id=?', array(password_hash($input['password'], PASSWORD_DEFAULT), $id));
    }
    unset($input);
    Store::statement($pdo, 'INSERT INTO categories (name,slug,is_active,created_at,updated_at) VALUES (?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())', array('Browser commerce ' . $fixtures['marker'], $fixtures['marker']));
    $fixtures['category'] = (int)$pdo->lastInsertId();
    Store::statement($pdo, 'INSERT INTO delivery_regions (name,fee,is_active,updated_at) VALUES (?,"25.00",1,UTC_TIMESTAMP())', array('Browser Egypt ' . $fixtures['marker']));
    $fixtures['region'] = (int)$pdo->lastInsertId();
    $products = new ProductListingService($database); $auctions = new AuctionService($database); $orders = new OrderService($database);
    $fixed = concurrencyFixed($products, $fixtures['users']['seller'], $fixtures['users']['admin'], $fixtures['category'], $fixtures['marker'], 'browser-fixed', 5);
    $fixtures['products'][] = $fixed; $fixtures['fixed'] = $fixed;
    $ajaxProduct = concurrencyFixed($products, $fixtures['users']['seller'], $fixtures['users']['admin'], $fixtures['category'], $fixtures['marker'], 'browser-ajax', 2);
    $fixtures['products'][] = $ajaxProduct; $fixtures['ajax'] = $ajaxProduct;
    $auction = concurrencyAuction($products, $auctions, $pdo, $fixtures['users']['seller'], $fixtures['users']['admin'], $fixtures['category'], $fixtures['marker'], 'browser-auction');
    $fixtures['auctions'][] = $auction;
    $fixtures['products'][] = (int)Store::one($pdo, 'SELECT product_id FROM auctions WHERE id=?', array($auction))['product_id'];
    $buyerEmail = $fixtures['marker'] . '_buyer@example.invalid';
    browserFixtureReply(array('ok' => true, 'marker' => $fixtures['marker'], 'fixed' => $fixed, 'auction' => $auction,
        'ajax' => $ajaxProduct, 'category' => $fixtures['category'], 'region' => $fixtures['region'], 'buyer_email' => $buyerEmail,
        'admin_email' => $fixtures['marker'] . '_admin@example.invalid', 'seller_email' => $fixtures['marker'] . '_seller@example.invalid'));
    while (($input = browserFixtureInput()) !== null) {
        $action = $input['action'] ?? '';
        if ($action === 'cleanup') { break; }
        $buyer = Store::one($pdo, 'SELECT id FROM users WHERE email_normalized=?', array($buyerEmail));
        if ($buyer === null) { throw new RuntimeException('Browser buyer not registered.'); }
        $fixtures['users']['buyer'] = (int)$buyer['id'];
        if ($action === 'finalize') {
            if ((int)Store::one($pdo, 'SELECT COUNT(*) AS n FROM bids WHERE auction_id=? AND bidder_id=?', array($auction, $buyer['id']))['n'] !== 1) { throw new RuntimeException('Expected browser bid missing.'); }
            Store::statement($pdo, 'UPDATE auctions SET ends_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?', array($auction));
            $auctions->finalizeIfDue($auction);
            $winner = Store::one($pdo, 'SELECT id FROM orders WHERE auction_id=? AND buyer_id=? AND seller_id=?', array($auction, $buyer['id'], $fixtures['users']['seller']));
            if ($winner === null) { throw new RuntimeException('Expected winner order missing.'); }
            browserFixtureReply(array('ok' => true, 'order' => (int)$winner['id']));
        } elseif ($action === 'inspect') {
            $orderId = (int)($input['order'] ?? 0);
            $order = Store::one($pdo, 'SELECT id,purchase_type,status,subtotal,delivery_fee,total,address_confirmed,payment_deadline_at FROM orders WHERE id=? AND buyer_id=? AND seller_id=?', array($orderId, $buyer['id'], $fixtures['users']['seller']));
            if ($order === null) { throw new RuntimeException('Unscoped order request.'); }
            $stock = Store::one($pdo, 'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?', array($fixed));
            $order['shipments'] = (int)Store::one($pdo, 'SELECT COUNT(*) AS n FROM shipments WHERE order_id=?', array($orderId))['n'];
            $order['reviews'] = (int)Store::one($pdo, 'SELECT COUNT(*) AS n FROM reviews WHERE order_id=?', array($orderId))['n'];
            $order['stock'] = $stock;
            browserFixtureReply(array('ok' => true, 'order' => $order));
        } elseif ($action === 'inspect-images') {
            $productId = (int)($input['product'] ?? 0);
            if (!in_array($productId, $fixtures['products'], true)) { throw new RuntimeException('Unscoped image inspection.'); }
            $images = Store::all($pdo, 'SELECT byte_size,width,height FROM product_images WHERE product_id=? ORDER BY position,id', array($productId));
            $product = Store::one($pdo, 'SELECT status FROM products WHERE id=?', array($productId));
            browserFixtureReply(array('ok' => true, 'count' => count($images), 'images' => $images, 'status' => $product['status'] ?? null));
        } else { throw new RuntimeException('Unknown fixture action.'); }
    }
    $exit = 0;
} catch (Throwable $failure) {
    fwrite(STDERR, 'Browser fixture coordinator failed: ' . get_class($failure) . '. Private details withheld.' . PHP_EOL);
} finally {
    if (isset($pdo)) {
        try {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if (isset($buyerEmail)) {
                $buyer = Store::one($pdo, 'SELECT id FROM users WHERE email_normalized=?', array($buyerEmail));
                if ($buyer !== null) { $fixtures['users']['buyer'] = (int)$buyer['id']; }
            }
            if (isset($fixtures['category'], $fixtures['users']['seller'])) {
                $pending = Store::all($pdo, 'SELECT DISTINCT o.id FROM orders o INNER JOIN order_items i ON i.order_id=o.id INNER JOIN products p ON p.id=i.product_id WHERE o.status="pending_payment" AND o.seller_id=? AND p.category_id=?', array($fixtures['users']['seller'], $fixtures['category']));
                foreach ($pending as $row) {
                    Store::statement($pdo, 'UPDATE orders SET payment_deadline_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?', array($row['id']));
                    Store::statement($pdo, 'UPDATE stock_reservations SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE order_id=? AND status="active"', array($row['id']));
                    (new OrderService($database))->expireOne((int)$row['id']);
                }
            }
            foreach ($fixtures['auctions'] as $id) { Store::statement($pdo, 'UPDATE auctions SET status="cancelled",finalized_at=COALESCE(finalized_at,UTC_TIMESTAMP()) WHERE id=? AND status IN ("scheduled","active")', array($id)); }
            $imageService = new ProductImageService($database, dirname(__DIR__) . '/storage/uploads/products', new Logger(dirname(__DIR__) . '/storage/logs'), true);
            foreach ($fixtures['products'] as $id) {
                $images = Store::all($pdo, 'SELECT id FROM product_images WHERE product_id=? ORDER BY id', array($id));
                foreach ($images as $image) { $imageService->remove($fixtures['users']['admin'], $id, (int)$image['id'], true); }
                Store::statement($pdo, 'UPDATE products SET status="archived" WHERE id=? AND reserved_quantity=0', array($id));
            }
            if (isset($fixtures['category'])) { Store::statement($pdo, 'UPDATE categories SET is_active=0 WHERE id=?', array($fixtures['category'])); }
            if (isset($fixtures['region'])) { Store::statement($pdo, 'UPDATE delivery_regions SET is_active=0 WHERE id=? AND name=?', array($fixtures['region'], 'Browser Egypt ' . $fixtures['marker'])); }
            foreach ($fixtures['users'] as $id) { Store::statement($pdo, 'UPDATE users SET status="deactivated",auth_version=auth_version+1 WHERE id=?', array($id)); }
            browserFixtureReply(array('ok' => true, 'cleanup' => true, 'fixtures' => $fixtures));
        } catch (Throwable $cleanup) { $exit = 1; fwrite(STDERR, "Marked browser fixture cleanup requires review.\n"); }
    }
}
exit($exit);
