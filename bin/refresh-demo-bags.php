<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository;
use BidSquare\Services\ProductListingService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;
use BidSquare\Support\ProductAttributes;

$root = dirname(__DIR__);
Environment::load($root . '/.env');
$config = AppConfig::fromEnvironment();
if (!in_array($config->environment(), array('local', 'test'), true)
    || !preg_match('/\A[A-Za-z0-9_]+_test\z/', $config->databaseName())
    || !in_array($config->databaseHost(), array('127.0.0.1', 'localhost'), true)) {
    fwrite(STDERR, "Bag demo refresh requires a local *_test database.\n");
    exit(2);
}

$mapPath = $root . '/storage/local-runtime/demo-catalog.json';
if (!is_file($mapPath) || is_link($mapPath) || filesize($mapPath) > 65536) {
    fwrite(STDERR, "A valid local demo catalog map is required.\n");
    exit(2);
}

try {
    $map = json_decode((string) file_get_contents($mapPath), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($map) || ($map['demo'] ?? false) !== true || ($map['database'] ?? '') !== $config->databaseName()) {
        throw new RuntimeException('The demo catalog map does not match the selected test database.');
    }
    if ((int) ($map['bag_catalog_version'] ?? 0) >= 1) {
        fwrite(STDOUT, json_encode(array('already_refreshed' => true), JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(0);
    }

    $database = Database::getInstance($config, new Logger($root . '/storage/logs', $config->logRetentionDays()));
    $pdo = $database->connect();
    if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== $config->databaseName()) {
        throw new RuntimeException('Selected database does not match application configuration.');
    }

    $sellerId = (int) ($map['seller_id'] ?? 0);
    if ($sellerId < 1) { throw new RuntimeException('Demo seller is missing from the catalog map.'); }
    $admin = MarketplaceRepository::one(
        $pdo,
        'SELECT u.id FROM users u INNER JOIN user_roles ur ON ur.user_id = u.id '
        . 'INNER JOIN roles r ON r.id = ur.role_id WHERE r.name = "admin" AND u.status = "active" '
        . 'ORDER BY u.id LIMIT 1',
        array()
    );
    if ($admin === null) { throw new RuntimeException('An active administrator is required to approve demo listings.'); }
    $adminId = (int) $admin['id'];
    $category = MarketplaceRepository::one(
        $pdo,
        'SELECT id FROM categories WHERE slug = "demo-fashion" AND is_active = 1 LIMIT 1',
        array()
    );
    if ($category === null) { throw new RuntimeException('The active Demo Fashion category was not found.'); }
    $categoryId = (int) $category['id'];

    $legacy = array(
        'backpack' => array('title' => 'Demo | Canvas daily backpack', 'action' => 'keep'),
        'fashion-tote' => array('title' => 'Demo | Structured leather-look tote', 'action' => 'keep'),
        'fashion-backpack' => array('title' => 'Demo | Canvas city backpack', 'action' => 'archive'),
        'fashion-tote-detail' => array('title' => 'Demo | Compact travel shoulder bag', 'action' => 'archive'),
    );
    $legacyRows = array();
    foreach ($legacy as $imageSlug => $definition) {
        $productId = 0;
        foreach (($map['images'] ?? array()) as $mappedId => $mappedSlug) {
            if ($mappedSlug === $imageSlug) { $productId = (int) $mappedId; break; }
        }
        if ($productId < 1) { throw new RuntimeException('An expected demo bag is missing from the catalog map.'); }
        $row = MarketplaceRepository::one(
            $pdo,
            'SELECT id, seller_id, category_id, title, description, condition_label, purchase_type, status, '
            . 'price, stock_on_hand, reserved_quantity, delivery_option FROM products WHERE id = ? LIMIT 1',
            array($productId)
        );
        if ($row === null || (int) $row['seller_id'] !== $sellerId || (int) $row['category_id'] !== $categoryId
            || $row['title'] !== $definition['title'] || $row['purchase_type'] !== 'fixed'
            || strpos((string) $row['description'], 'DEMO ONLY:') !== 0) {
            throw new RuntimeException('A mapped bag listing differs from the expected demo fixture; no changes were made.');
        }
        $legacyRows[$imageSlug] = $row;
    }

    $orderCheck = $pdo->prepare('SELECT COUNT(*) FROM order_items WHERE product_id = ?');
    $reservationCheck = $pdo->prepare('SELECT COUNT(*) FROM stock_reservations WHERE product_id = ?');
    $auctionCheck = $pdo->prepare('SELECT COUNT(*) FROM auctions WHERE product_id = ?');
    foreach (array('fashion-backpack', 'fashion-tote-detail') as $imageSlug) {
        $row = $legacyRows[$imageSlug];
        if ($row['status'] === 'archived') { continue; }
        $productId = (int) $row['id'];
        $orderCheck->execute(array($productId));
        $reservationCheck->execute(array($productId));
        $auctionCheck->execute(array($productId));
        if ((int) $orderCheck->fetchColumn() > 0 || (int) $reservationCheck->fetchColumn() > 0
            || (int) $auctionCheck->fetchColumn() > 0 || (int) $row['reserved_quantity'] !== 0) {
            throw new RuntimeException('A duplicate listing has financial or auction history and was preserved; no changes were made.');
        }
    }

    $products = new ProductListingService($database);
    $newItems = array(
        array('slug' => 'bag-crossbody', 'title' => 'Demo | Crescent crossbody bag', 'price' => '1180.00', 'material' => 'Leather'),
        array('slug' => 'bag-satchel', 'title' => 'Demo | Structured satchel bag', 'price' => '1450.00', 'material' => 'Leather'),
        array('slug' => 'bag-duffel', 'title' => 'Demo | Weekend duffel bag', 'price' => '1790.00', 'material' => 'Fabric'),
        array('slug' => 'bag-shopper', 'title' => 'Demo | Woven shopper bag', 'price' => '1250.00', 'material' => 'Fabric'),
        array('slug' => 'bag-bucket', 'title' => 'Demo | Drawstring bucket bag', 'price' => '990.00', 'material' => 'Leather'),
        array('slug' => 'bag-clutch', 'title' => 'Demo | Envelope clutch bag', 'price' => '820.00', 'material' => 'Fabric'),
    );
    $newProductIds = array();
    foreach ($newItems as $item) {
        $existing = MarketplaceRepository::one(
            $pdo,
            'SELECT id, seller_id, category_id, description, purchase_type, status FROM products WHERE title = ? LIMIT 1',
            array($item['title'])
        );
        if ($existing !== null) {
            if ((int) $existing['seller_id'] !== $sellerId || (int) $existing['category_id'] !== $categoryId
                || $existing['purchase_type'] !== 'fixed' || strpos((string) $existing['description'], 'DEMO ONLY:') !== 0
                || $existing['status'] === 'archived') {
                throw new RuntimeException('A bag title is already used by a non-demo or archived listing.');
            }
            $productId = (int) $existing['id'];
            if ($existing['status'] === 'draft' || $existing['status'] === 'rejected') {
                $products->submit($sellerId, $productId);
                $products->moderate($adminId, $productId, 'approve', '');
            } elseif ($existing['status'] === 'pending_review') {
                $products->moderate($adminId, $productId, 'approve', '');
            } elseif ($existing['status'] !== 'approved') {
                throw new RuntimeException('An existing bag demo listing has an unexpected status.');
            }
        } else {
            $productId = $products->create($sellerId, array(
                'category_id' => (string) $categoryId,
                'title' => $item['title'],
                'description' => 'DEMO ONLY: original synthetic bag concept for the local BidSquare preview. This is not a real item for sale.',
                'condition_label' => 'Demo item',
                'purchase_type' => 'fixed',
                'price' => $item['price'],
                'stock_on_hand' => '100',
                'attr_style' => 'Minimalist',
                'attr_material' => $item['material'],
            ));
            $products->submit($sellerId, $productId);
            $products->moderate($adminId, $productId, 'approve', '');
        }
        $newProductIds[] = $productId;
        $map['images'][(string) $productId] = $item['slug'];
    }

    foreach (array('backpack', 'fashion-tote') as $imageSlug) {
        $row = $legacyRows[$imageSlug];
        $productId = (int) $row['id'];
        if (stripos((string) $row['description'], ' bag ') === false
            && substr(strtolower((string) $row['description']), -4) !== ' bag.') {
            $input = array(
                'category_id' => (string) $row['category_id'],
                'title' => (string) $row['title'],
                'description' => rtrim((string) $row['description']) . ' Bag listing.',
                'condition_label' => (string) $row['condition_label'],
                'purchase_type' => 'fixed',
                'price' => (string) $row['price'],
                'stock_on_hand' => (string) $row['stock_on_hand'],
                'delivery_option' => (string) $row['delivery_option'],
            );
            foreach (ProductAttributes::forProduct($pdo, $productId) as $key => $value) {
                $input['attr_' . $key] = $value;
            }
            $products->update($sellerId, $productId, $input);
        }
        $current = MarketplaceRepository::one(
            $pdo,
            'SELECT status FROM products WHERE id = ? AND seller_id = ? LIMIT 1',
            array($productId, $sellerId)
        );
        if ($current === null) { throw new RuntimeException('A retained demo bag listing disappeared during refresh.'); }
        if ($current['status'] === 'draft' || $current['status'] === 'rejected') {
            $products->submit($sellerId, $productId);
            $current['status'] = 'pending_review';
        }
        if ($current['status'] === 'pending_review') {
            $products->moderate($adminId, $productId, 'approve', '');
        } elseif ($current['status'] !== 'approved') {
            throw new RuntimeException('A retained demo bag listing has an unexpected status.');
        }
    }

    $archivedIds = array();
    foreach (array('fashion-backpack', 'fashion-tote-detail') as $imageSlug) {
        $row = $legacyRows[$imageSlug];
        if ($row['status'] !== 'archived') {
            $products->archive($sellerId, (int) $row['id']);
        }
        $archivedIds[] = (int) $row['id'];
    }

    $keptIds = array((int) $legacyRows['backpack']['id'], (int) $legacyRows['fashion-tote']['id']);
    $map['images'][(string) $keptIds[0]] = 'backpack';
    $map['images'][(string) $keptIds[1]] = 'tote';
    $map['products'] = array_values(array_unique(array_merge(
        array_map('intval', $map['products'] ?? array()),
        $newProductIds
    )));
    $map['bag_products'] = array_values(array_unique(array_merge($keptIds, $newProductIds)));
    $map['bag_catalog_version'] = 1;
    $encoded = json_encode($map, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    if (file_put_contents($mapPath, $encoded, LOCK_EX) === false) {
        throw new RuntimeException('Bag listings were updated but the local demo map could not be saved; inspect before retrying.');
    }

    fwrite(STDOUT, json_encode(array(
        'bag_listings' => count($map['bag_products']),
        'new_product_ids' => $newProductIds,
        'archived_duplicate_ids' => $archivedIds,
        'financial_history_deleted' => false,
        'uploads_enabled' => false,
    ), JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, 'Bag demo refresh stopped: ' . get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
