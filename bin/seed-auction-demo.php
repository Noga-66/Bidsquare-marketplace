<?php
declare(strict_types=1);

// Default is an offline plan. Applying is an explicitly authorized local demo operation.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Services\AuctionService;
use BidSquare\Services\CategoryService;
use BidSquare\Services\MarketplaceAccess;
use BidSquare\Services\ProductImageValidator;
use BidSquare\Services\ProductListingService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

/** Replace only source-owned demo metadata; interrupted DB work is recovered by fixture identity. */
function saveAuctionDemoMap(string $path, array $map, string &$expectedHash): void
{
    $encoded = json_encode($map, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
    if (strlen($encoded) > 65536) { throw new RuntimeException('Demo metadata would exceed the supported size.'); }
    if (is_link($path) || hash_file('sha256', $path) !== $expectedHash) {
        throw new RuntimeException('Another operation changed the demo metadata; retain the fixtures and inspect before retrying.');
    }
    $temporary = dirname($path) . '/.auction-map-' . bin2hex(random_bytes(8)) . '.tmp';
    try {
        if (file_put_contents($temporary, $encoded, LOCK_EX) !== strlen($encoded)
            || !rename($temporary, $path)) {
            throw new RuntimeException('Demo metadata could not be saved. Preserve the fixtures and inspect before retrying.');
        }
        $expectedHash = hash('sha256', $encoded);
    } finally {
        if (is_file($temporary)) { unlink($temporary); }
    }
}

$seedRoot = dirname(__DIR__);
$pdo = null;
$mapLock = null;
$databaseLock = null;
$items = array(
    array('key' => 'classic-watch', 'title' => 'Auction edit | Classic everyday watch', 'image' => 'watch', 'photo' => 'hero-watch.jpg', 'category' => 'demo-accessories', 'opening' => '2900.00', 'increment' => '100.00', 'days' => 7),
    array('key' => 'pendant-necklace', 'title' => 'Auction edit | Statement pendant necklace', 'image' => 'fashion-necklace', 'photo' => 'necklace.jpg', 'category' => 'demo-accessories', 'opening' => '1200.00', 'increment' => '50.00', 'days' => 8),
    array('key' => 'crystal-earrings', 'title' => 'Auction edit | Crystal teardrop earrings', 'image' => 'jewelry-crystal-teardrop-earrings', 'photo' => 'jewelry-crystal-teardrop-earrings.jpg', 'category' => 'demo-accessories', 'opening' => '1800.00', 'increment' => '100.00', 'days' => 9),
    array('key' => 'digital-camera', 'title' => 'Auction edit | Everyday digital camera', 'image' => 'camera', 'photo' => 'camera.jpg', 'category' => 'demo-electronics', 'opening' => '4500.00', 'increment' => '100.00', 'days' => 10),
    array('key' => 'studio-headphones', 'title' => 'Auction edit | Studio wireless headphones', 'image' => 'headphones', 'photo' => 'headphones.jpg', 'category' => 'demo-electronics', 'opening' => '950.00', 'increment' => '50.00', 'days' => 11),
    array('key' => 'city-backpack', 'title' => 'Auction edit | Canvas city backpack', 'image' => 'fashion-backpack', 'photo' => 'backpack.jpg', 'category' => 'demo-fashion', 'opening' => '780.00', 'increment' => '25.00', 'days' => 12),
    array('key' => 'golden-hour-art', 'title' => 'Auction edit | Golden hour artwork', 'image' => 'fine-arts-golden-hour', 'photo' => 'fine-arts-golden-hour.jpg', 'category' => 'fine-arts', 'opening' => '8900.00', 'increment' => '250.00', 'days' => 13),
    array('key' => 'porcelain-tea-service', 'title' => 'Auction edit | Floral porcelain tea service', 'image' => 'antique-porcelain-tea-service', 'photo' => 'antique-porcelain-tea-service.jpg', 'category' => 'antique', 'opening' => '3200.00', 'increment' => '100.00', 'days' => 14),
);

try {
    $options = array();
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--apply') { $key = 'apply'; $value = true; }
        elseif (preg_match('/\A--actor-admin=([1-9][0-9]{0,17})\z/', $argument, $match)) {
            $key = 'actor-admin'; $value = (int) $match[1];
        } else { throw new RuntimeException('Usage: php bin/seed-auction-demo.php [--apply --actor-admin=ID].'); }
        if (array_key_exists($key, $options)) { throw new RuntimeException('Each option may be supplied only once.'); }
        $options[$key] = $value;
    }
    $apply = ($options['apply'] ?? false) === true;
    if ($apply && !isset($options['actor-admin'])) { throw new RuntimeException('Applying requires an explicit --actor-admin=ID.'); }

    Environment::load($seedRoot . '/.env');
    $config = AppConfig::fromEnvironment();
    if (!in_array($config->environment(), array('local', 'test'), true)
        || !preg_match('/\A[A-Za-z0-9_]+_test\z/', $config->databaseName())
        || !in_array($config->databaseHost(), array('127.0.0.1', 'localhost'), true)) {
        throw new RuntimeException('This utility requires a local/test environment and loopback *_test database.');
    }
    $mapPath = $seedRoot . '/storage/local-runtime/demo-catalog.json';
    $lockPath = dirname($mapPath) . '/.auction-seed.lock';
    foreach (array($seedRoot . '/storage', dirname($mapPath), $mapPath, $lockPath) as $path) {
        if (is_link($path)) { throw new RuntimeException('Demo metadata paths must not contain symbolic links.'); }
    }
    foreach ($items as $item) {
        ProductImageValidator::inspect($seedRoot . '/public/assets/luxury/' . $item['photo']);
    }
    if (!is_file($mapPath) || !is_readable($mapPath)) { throw new RuntimeException('A readable existing demo catalog map is required.'); }
    if ($apply) {
        $mapLock = fopen($lockPath, 'c+b');
        if ($mapLock === false || !flock($mapLock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another auction demo operation is running.');
        }
    }
    $size = filesize($mapPath);
    if (!is_int($size) || $size < 1 || $size > 65536) { throw new RuntimeException('The demo catalog map is invalid.'); }
    $contents = file_get_contents($mapPath, false, null, 0, 65537);
    if (!is_string($contents) || strlen($contents) > 65536) { throw new RuntimeException('The demo catalog map is invalid.'); }
    $map = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
    $mapHash = hash('sha256', $contents);
    if (!is_array($map) || ($map['demo'] ?? false) !== true || ($map['database'] ?? '') !== $config->databaseName()
        || !is_array($map['images'] ?? null) || !is_array($map['products'] ?? null) || !is_array($map['auctions'] ?? null)
        || count($map['images']) > 500) { throw new RuntimeException('The demo catalog map must match the configured test database.'); }
    $seller = (string) ($map['seller_id'] ?? '');
    if (!preg_match('/\A[1-9][0-9]{0,17}\z/', $seller) || (string) (int) $seller !== $seller) {
        throw new RuntimeException('The demo catalog map must identify the existing demo seller.');
    }
    $sellerId = (int) $seller;
    if (!$apply) {
        fwrite(STDOUT, json_encode(array(
            'mode' => 'offline_plan', 'database_connected' => false, 'fixture_version' => 1,
            'new_auction_count' => count($items), 'stock_per_auction' => 1, 'currency' => 'EGP',
            'starts_after_application_minutes' => 1, 'ends_after_application_days' => '7 through 14',
            'existing_listings_and_financial_history' => 'Preserved; no conversion, reopening, bids, orders or reviews.',
            'apply_command' => 'php bin/seed-auction-demo.php --apply --actor-admin=ID', 'items' => $items,
        ), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(0);
    }

    $db = Database::getInstance($config, new Logger($seedRoot . '/storage/logs', $config->logRetentionDays()));
    $pdo = $db->connect();
    if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== $config->databaseName()) {
        throw new RuntimeException('The selected database does not match the configured test database.');
    }
    $databaseLock = 'bidsquare-auction-demo-' . substr(hash('sha256', $config->databaseName()), 0, 32);
    if ((int) Store::one($pdo, 'SELECT GET_LOCK(?,0) AS acquired', array($databaseLock))['acquired'] !== 1) {
        throw new RuntimeException('Another auction demo operation holds the database lock.');
    }
    MarketplaceAccess::user($pdo, $options['actor-admin'], array('admin'), false);
    MarketplaceAccess::user($pdo, $sellerId, array('seller'), false);
    $categories = array_column((new CategoryService($db))->publicCategories(), 'id', 'slug');
    foreach ($items as $item) {
        if (!isset($categories[$item['category']])) {
            throw new RuntimeException('A required active demo category is missing. No new category is created by this utility.');
        }
    }
    if (!isset($map['auction_edit_v1'])) { $map['auction_edit_v1'] = array(); }
    if (!is_array($map['auction_edit_v1'])) { throw new RuntimeException('Existing auction demo metadata requires manual review.'); }
    $products = new ProductListingService($db);
    $auctions = new AuctionService($db);
    $result = array();
    foreach ($items as $item) {
        $title = 'Demo | ' . $item['title'];
        $description = 'DEMO ONLY: synthetic auction listing for local BidSquare preview. This is not a real item for sale; the opening price is illustrative, not an appraisal. Fixture: auction-edit-v1/' . $item['key'] . '.';
        $categoryId = (int) $categories[$item['category']];
        // Exact, versioned identity permits recovery after a service committed but metadata was not saved.
        $matches = Store::all($pdo, 'SELECT id,seller_id,category_id,title,description,condition_label,purchase_type,delivery_option,status,stock_on_hand,reserved_quantity FROM products WHERE seller_id=? AND description LIKE ? ORDER BY id LIMIT 2', array($sellerId, '%Fixture: auction-edit-v1/' . $item['key'] . '.%'));
        if (count($matches) > 1) { throw new RuntimeException('Duplicate auction fixtures require manual review; no adoption was attempted.'); }
        $product = $matches[0] ?? null;
        $mapped = $map['auction_edit_v1'][$item['key']] ?? null;
        if ($mapped !== null && (!is_array($mapped) || $product === null || (int) ($mapped['product_id'] ?? 0) !== (int) $product['id'])) {
            throw new RuntimeException('The auction fixture map does not match its persisted listing.');
        }
        if ($product === null) {
            if (count($map['images']) >= 500) { throw new RuntimeException('Demo image metadata has reached its supported limit.'); }
            $productId = $products->create($sellerId, array('category_id' => (string) $categoryId,
                'title' => $title, 'description' => $description, 'condition_label' => 'Demo item',
                'purchase_type' => 'auction', 'price' => '', 'stock_on_hand' => '1', 'delivery_option' => 'delivery'));
            $product = Store::one($pdo, 'SELECT id,seller_id,category_id,title,description,condition_label,purchase_type,delivery_option,status,stock_on_hand,reserved_quantity FROM products WHERE id=?', array($productId));
        } else { $productId = (int) $product['id']; }
        if (!is_array($product) || $product['title'] !== $title || $product['description'] !== $description
            || $product['condition_label'] !== 'Demo item' || $product['purchase_type'] !== 'auction'
            || (int) $product['category_id'] !== $categoryId || $product['delivery_option'] !== 'delivery') {
            throw new RuntimeException('An existing auction fixture was edited; inspect it before retrying.');
        }
        $auction = Store::one($pdo, 'SELECT id,starts_at,ends_at,starting_price,minimum_increment,status FROM auctions WHERE product_id=?', array($productId));
        if ($mapped !== null && !empty($mapped['auction_id']) && ($auction === null || (int) $mapped['auction_id'] !== (int) $auction['id'])) {
            throw new RuntimeException('Persisted auction identity differs from demo metadata.');
        }
        if ($product['status'] === 'approved' || in_array($product['status'], array('sold', 'archived'), true)) {
            if ($auction === null) { throw new RuntimeException('A published or historical fixture is missing auction terms.'); }
            $disposition = 'existing_preserved';
        } else {
            if (!in_array($product['status'], array('draft', 'pending_review'), true)
                || (int) $product['stock_on_hand'] !== 1 || (int) $product['reserved_quantity'] !== 0) {
                throw new RuntimeException('An unfinished fixture has a non-recoverable state; inspect before retrying.');
            }
            if ($auction === null) {
                if ($product['status'] !== 'draft') { throw new RuntimeException('Submitted fixture has no auction terms.'); }
                $now = strtotime((string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn() . ' UTC');
                if ($now === false) { throw new RuntimeException('Database UTC time is unavailable.'); }
                $auctions->createAuction($sellerId, $productId, array(
                    'starts_at' => gmdate('Y-m-d H:i:s', $now + 60), 'ends_at' => gmdate('Y-m-d H:i:s', $now + $item['days'] * 86400),
                    'starting_price' => $item['opening'], 'minimum_increment' => $item['increment']));
                $auction = Store::one($pdo, 'SELECT id,starts_at,ends_at,starting_price,minimum_increment,status FROM auctions WHERE product_id=?', array($productId));
            }
            // Never reschedule an existing auction, including an unfinished fixture whose start has passed.
            $future = Store::one($pdo, 'SELECT (starts_at>UTC_TIMESTAMP()) AS future_start FROM auctions WHERE id=?', array((int) $auction['id']));
            if ($auction['status'] !== 'scheduled' || (int) ($future['future_start'] ?? 0) !== 1) {
                throw new RuntimeException('An unfinished fixture has already started; preserve it for manual review.');
            }
            if ((string) $auction['starting_price'] !== $item['opening'] || (string) $auction['minimum_increment'] !== $item['increment']) {
                throw new RuntimeException('An unfinished fixture has edited auction amounts; preserve it for manual review.');
            }
            if ($product['status'] === 'draft') { $products->submit($sellerId, $productId); }
            $products->moderate($options['actor-admin'], $productId, 'approve', '');
            $disposition = 'published';
        }
        if (isset($map['images'][(string) $productId]) && $map['images'][(string) $productId] !== $item['image']) {
            throw new RuntimeException('Existing fixture artwork differs from its intended source photo.');
        }
        $map['images'][(string) $productId] = $item['image'];
        $map['products'][] = $productId;
        $map['auctions'][] = (int) $auction['id'];
        $map['products'] = array_values(array_unique(array_map('intval', $map['products'])));
        $map['auctions'] = array_values(array_unique(array_map('intval', $map['auctions'])));
        $map['auction_edit_v1'][$item['key']] = array('product_id' => $productId, 'auction_id' => (int) $auction['id']);
        saveAuctionDemoMap($mapPath, $map, $mapHash);
        $result[] = array('product_id' => $productId, 'auction_id' => (int) $auction['id'], 'result' => $disposition,
            'starts_at_utc' => $auction['starts_at'], 'ends_at_utc' => $auction['ends_at'], 'opening_bid_egp' => $auction['starting_price']);
    }
    fwrite(STDOUT, json_encode(array('mode' => 'applied', 'items' => $result,
        'preserved_existing_history' => true, 'fake_bids_or_reviews_created' => false), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (Throwable $failure) {
    // Services commit each recoverable stage separately. Do not imply a multi-listing rollback.
    $message = get_class($failure) === RuntimeException::class ? $failure->getMessage() : 'Auction demo preparation stopped; inspect saved fixtures before retrying.';
    fwrite(STDERR, $message . PHP_EOL . 'Any completed stages are retained; reruns preserve existing auctions and do not reopen them.' . PHP_EOL);
    exit(1);
} finally {
    if ($pdo instanceof PDO && $databaseLock !== null) {
        try { Store::one($pdo, 'SELECT RELEASE_LOCK(?) AS released', array($databaseLock)); } catch (Throwable $ignored) { /* Connection closure releases the advisory lock. */ }
    }
    if (is_resource($mapLock)) { flock($mapLock, LOCK_UN); fclose($mapLock); }
}
