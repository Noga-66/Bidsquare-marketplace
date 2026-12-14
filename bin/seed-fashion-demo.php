<?php
declare(strict_types=1);

// Explicit local demo fixture expansion. Run only against an approved *_test database.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Services\AuctionService;
use BidSquare\Services\CategoryService;
use BidSquare\Services\ProductListingService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;
use BidSquare\Support\ProductAttributes;

Environment::load(dirname(__DIR__) . '/.env');
$config = AppConfig::fromEnvironment();
if (!in_array($config->environment(), array('local', 'test'), true)
    || !preg_match('/\A[A-Za-z0-9_]+_test\z/', $config->databaseName())
    || !in_array($config->databaseHost(), array('127.0.0.1', 'localhost'), true)) {
    fwrite(STDERR, "Fashion demo seeding requires an approved local *_test database.\n");
    exit(2);
}

$root = dirname(__DIR__);
$mapPath = $root . '/storage/local-runtime/demo-catalog.json';
try {
    $db = Database::getInstance($config, new Logger($root . '/storage/logs', $config->logRetentionDays()));
    $pdo = $db->connect();
    if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== $config->databaseName()) {
        throw new RuntimeException('Database selection mismatch.');
    }
    if (!is_file($mapPath) || is_link($mapPath)) {
        throw new RuntimeException('Run the approved demo seed first.');
    }
    $map = json_decode((string) file_get_contents($mapPath), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($map) || ($map['database'] ?? '') !== $config->databaseName()) {
        throw new RuntimeException('Demo catalog map does not match the selected test database.');
    }

    $sellerId = (int) ($map['seller_id'] ?? 0);
    if ($sellerId < 1) { throw new RuntimeException('Demo seller was not found in the catalog map.'); }
    $admin = Store::one(
        $pdo,
        'SELECT u.id FROM users u INNER JOIN user_roles ur ON ur.user_id = u.id '
        . 'INNER JOIN roles r ON r.id = ur.role_id WHERE r.name = "admin" AND u.status = "active" '
        . 'ORDER BY u.id LIMIT 1',
        array()
    );
    if (!is_array($admin)) { throw new RuntimeException('An active demo administrator was not found.'); }
    $adminId = (int) $admin['id'];

    $fashion = Store::one(
        $pdo,
        'SELECT id FROM categories WHERE is_active = 1 AND (slug = "demo-fashion" OR name = "Demo Fashion") LIMIT 1',
        array()
    );
    if (!is_array($fashion)) { throw new RuntimeException('The Demo Fashion category was not found.'); }
    $fashionId = (int) $fashion['id'];

    $items = array(
        array('title' => 'Structured leather-look tote', 'slug' => 'fashion-tote', 'price' => '1050.00', 'keyword' => 'bag'),
        array('title' => 'Canvas city backpack', 'slug' => 'fashion-backpack', 'price' => '780.00', 'keyword' => 'bag'),
        array('title' => 'Compact travel shoulder bag', 'slug' => 'fashion-tote-detail', 'price' => '920.00', 'keyword' => 'bag'),
        array('title' => 'Minimal everyday sneakers', 'slug' => 'fashion-sneakers', 'price' => '1380.00', 'keyword' => 'shoe'),
        array('title' => 'Street-style low tops', 'slug' => 'fashion-sneakers-red', 'price' => '1490.00', 'keyword' => 'shoe'),
        array('title' => 'Classic white sneakers', 'slug' => 'fashion-sneakers-white', 'price' => '1320.00', 'keyword' => 'shoe'),
        array('title' => 'Round tortoiseshell sunglasses', 'slug' => 'fashion-sunglasses', 'price' => '620.00', 'keyword' => 'accessory'),
        array('title' => 'Statement pendant necklace', 'slug' => 'fashion-necklace', 'price' => '870.00', 'keyword' => 'accessory'),
        array('title' => 'Jewelry travel case', 'slug' => 'fashion-jewelry-box', 'price' => '540.00', 'keyword' => 'accessory'),
    );

    $products = new ProductListingService($db);
    $createdIds = array();
    foreach ($items as $item) {
        $id = $products->create($sellerId, array(
            'category_id' => (string) $fashionId,
            'title' => 'Demo | ' . $item['title'],
            'description' => 'DEMO ONLY: synthetic fashion listing for local BidSquare UI preview.',
            'condition_label' => 'Demo item',
            'purchase_type' => 'fixed',
            'price' => $item['price'],
            'stock_on_hand' => '100',
        ));
        ProductAttributes::replace(
            $pdo,
            $id,
            array(
                'style' => 'Minimalist',
                'period' => '2000s onward',
                'material' => $item['keyword'] === 'accessory' ? 'Metal' : 'Fabric',
            )
        );
        $products->submit($sellerId, $id);
        $products->moderate($adminId, $id, 'approve', '');
        $createdIds[] = $id;
        $map['products'][] = $id;
        $map['images'][(string) $id] = $item['slug'];
    }

    $map['products'] = array_values(array_unique(array_map('intval', $map['products'])));
    if (file_put_contents($mapPath, json_encode($map, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
        throw new RuntimeException('Could not update the demo catalog map.');
    }
    fwrite(STDOUT, json_encode(array('demo' => true, 'fashion_products' => $createdIds), JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, 'Fashion demo seeding stopped: ' . get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
