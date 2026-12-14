<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\AuditLogRepository;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Services\CategoryService;
use BidSquare\Services\ProductImageValidator;
use BidSquare\Services\ProductListingService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

$root = dirname(__DIR__);
Environment::load($root . '/.env');
$config = AppConfig::fromEnvironment();
if (!in_array($config->environment(), array('local', 'test'), true)
    || !preg_match('/\A[A-Za-z0-9_]+_test\z/', $config->databaseName())
    || !in_array($config->databaseHost(), array('127.0.0.1', 'localhost'), true)) {
    fwrite(STDERR, "Demo collection import requires a local *_test database.\n");
    exit(2);
}

$downloads = getenv('USERPROFILE') . DIRECTORY_SEPARATOR . 'Downloads';
$mapPath = $root . '/storage/local-runtime/demo-catalog.json';
$dryRun = in_array('--dry-run', $argv, true);
$collection = 'womens';
foreach ($argv as $argument) {
    if (strpos($argument, '--collection=') === 0) {
        $collection = substr($argument, strlen('--collection='));
    }
}
if (!in_array($collection, array('mens', 'womens', 'fine-arts', 'antiques', 'jewelry'), true)) {
    fwrite(STDERR, "Choose --collection=mens, --collection=womens, --collection=fine-arts, --collection=antiques, or --collection=jewelry.\n");
    exit(2);
}
$isFineArts = $collection === 'fine-arts';
$isAntiques = $collection === 'antiques';
$isJewelry = $collection === 'jewelry';
$isStaticCatalog = $isFineArts || $isAntiques || $isJewelry;
if (!$isStaticCatalog && getenv('UPLOAD_STORAGE_VERIFIED') !== 'true') {
    fwrite(STDERR, "Private upload storage is not verified; no suit images will be imported.\n");
    exit(2);
}
$categoryName = $isJewelry ? 'Demo Accessories' : ($isFineArts ? 'Fine Arts' : ($isAntiques ? 'Antique' : ($collection === 'mens' ? 'Men’s Suits' : 'Women’s Suits')));
$categorySlug = $isJewelry ? 'demo-accessories' : ($isFineArts ? 'fine-arts' : ($isAntiques ? 'antique' : ($collection === 'mens' ? 'mens-suits' : 'womens-suits')));
$audience = $isJewelry ? 'jewelry' : ($isFineArts ? 'fine art' : ($isAntiques ? 'antique' : ($collection === 'mens' ? 'men’s' : 'women’s')));
$productsMapKey = $isJewelry ? 'jewelry_products' : ($isFineArts ? 'fine_arts_products' : ($isAntiques ? 'antique_products' : $collection . '_suit_products'));
$versionMapKey = $isJewelry ? 'jewelry_catalog_version' : ($isFineArts ? 'fine_arts_catalog_version' : ($isAntiques ? 'antique_catalog_version' : $collection . '_suits_catalog_version'));

$womenItems = array(
    array('pattern' => 'Elegant Beige Suit Outfit for Women*', 'title' => 'Demo | Tailored navy three-piece suit', 'price' => '6380.00'),
    array('pattern' => 'Clean Girl Aesthetic Winter Outfit*', 'title' => 'Demo | Taupe winter coat and trouser set', 'price' => '5200.00'),
    array('pattern' => 'Fashion Designer Goes Viral For Her Dresses*', 'title' => 'Demo | Burgundy tailored three-piece suit', 'price' => '7100.00'),
    array('pattern' => 'Cream Mauve Elegant Women*', 'title' => 'Demo | Mauve vest and trouser suit', 'price' => '4950.00'),
    array('pattern' => 'black suit for women.jpg', 'title' => 'Demo | Classic black three-piece suit', 'price' => '6900.00'),
    array('pattern' => 'Chic Ladies Office Wear*', 'title' => 'Demo | Olive pinstripe office suit', 'price' => '5750.00'),
    array('pattern' => 'Burgundy Red Formal Suit Set*', 'title' => 'Demo | Burgundy formal trouser suit', 'price' => '6500.00'),
    array('pattern' => 'Black Dark Academia Suit Outfit*', 'title' => 'Demo | Dark academia black suit', 'price' => '5400.00'),
    array('pattern' => 'Elenzga 1pc Women Long Lapel*', 'title' => 'Demo | Elenzga long lapel suit set', 'price' => '8180.00'),
    array('pattern' => 'Elegant Old Money Power Suit*', 'title' => 'Demo | Old money burgundy power suit', 'price' => '6200.00'),
    array('pattern' => '666040232441677557.jpg', 'title' => 'Demo | Ruby cropped jacket suit', 'price' => '4900.00'),
    array('pattern' => 'Cream 3-Piece Suit With Long Coat*', 'title' => 'Demo | Cream three-piece suit with long coat', 'price' => '7900.00'),
    array('pattern' => '1084945366516349216.jpg', 'title' => 'Demo | Burgundy double-breasted long suit', 'price' => '7600.00'),
    array('pattern' => '*8N78822*.jpg', 'title' => 'Demo | Burgundy suit and accessories styling set', 'price' => '4800.00'),
    array('pattern' => 'Powerful Women* Elegant Pant Suit Moments.jpg', 'title' => 'Demo | Brown pinstripe power suit', 'price' => '6600.00'),
);
$menItems = array(
    array('pattern' => '15 November Wedding Groom Attire Ideas*', 'title' => 'Demo | Charcoal double-breasted groom suit', 'price' => '9800.00'),
    array('pattern' => 'Elegancia Atemporal*', 'title' => 'Demo | Black formal tuxedo with burgundy accents', 'price' => '7600.00'),
    array('pattern' => 'DAZY Men*s Solid Color Suit Jacket*', 'title' => 'Demo | Charcoal business suit set', 'price' => '6400.00'),
    array('pattern' => 'Conjunto de Blazer e Calça de Terno Masculino*', 'title' => 'Demo | Beige casual blazer and trouser set', 'price' => '6200.00'),
    array('pattern' => 'best.jpg', 'title' => 'Demo | Navy three-piece wool-look suit', 'price' => '7500.00'),
    array('pattern' => 'black suit aesthetic, old money fashion,*', 'title' => 'Demo | Black old-money suit outfit', 'price' => '5900.00'),
    array('pattern' => 'Pinstripe Suit Outfit for Men*', 'title' => 'Demo | Taupe pinstripe smart-casual suit', 'price' => '5700.00'),
    array('pattern' => 'Luxury Streetwear Look for Men 2026*', 'title' => 'Demo | Brown luxury streetwear suit', 'price' => '6800.00'),
    array('pattern' => 'Theme for Men.jpg', 'title' => 'Demo | Burgundy double-breasted suit', 'price' => '6400.00'),
    array('pattern' => 'Buy now at*', 'title' => 'Demo | Black evening suit outfit', 'price' => '7300.00'),
    array('pattern' => 'breasted suit men*', 'title' => 'Demo | Black double-breasted formal suit', 'price' => '8200.00'),
    array('pattern' => 'Classy All Black Men*s Formal Suit Outfit*', 'title' => 'Demo | All-black formal suit outfit', 'price' => '7000.00'),
);
$fineArtsItems = array(
    array('pattern' => '415105290677961735.jpg', 'title' => 'Demo | Candlelight portrait study', 'price' => '5200.00', 'asset' => 'fine-arts-candlelight-portrait'),
    array('pattern' => '561824122288943692.jpg', 'title' => 'Demo | Poppy and porcelain portrait', 'price' => '4900.00', 'asset' => 'fine-arts-poppy-portrait'),
    array('pattern' => '960251951826156627.jpg', 'title' => 'Demo | Gilded profile in warm light', 'price' => '6500.00', 'asset' => 'fine-arts-gilded-profile'),
    array('pattern' => 'Femme Fleurie aux Papillons*', 'title' => 'Demo | Flowered portrait with butterflies', 'price' => '3800.00', 'asset' => 'fine-arts-butterfly-portrait'),
    array('pattern' => 'Gesture Painting by Florence Cherotich*', 'title' => 'Demo | Expressive hummingbird study', 'price' => '5600.00', 'asset' => 'fine-arts-hummingbird-study'),
    array('pattern' => '676102962846520662.jpg', 'title' => 'Demo | Abstract eye in color', 'price' => '3200.00', 'asset' => 'fine-arts-abstract-eye'),
    array('pattern' => '❤️🤍🌿✨🌿🤍❤️.jpg', 'title' => 'Demo | Red tulip portrait', 'price' => '5400.00', 'asset' => 'fine-arts-red-tulip-portrait'),
    array('pattern' => '263460646943356703.jpg', 'title' => 'Demo | Contemporary portrait on canvas', 'price' => '4600.00', 'asset' => 'fine-arts-contemporary-portrait'),
    array('pattern' => '1124914813217676750.jpg', 'title' => 'Demo | Lemon and lighthouse still life', 'price' => '4200.00', 'asset' => 'fine-arts-lemon-lighthouse'),
    array('pattern' => '618611698871998935.jpg', 'title' => 'Demo | Figure beneath a crimson moon', 'price' => '4900.00', 'asset' => 'fine-arts-crimson-moon'),
    array('pattern' => '593560425931409519.jpg', 'title' => 'Demo | Portrait with layered masks', 'price' => '5700.00', 'asset' => 'fine-arts-layered-masks'),
    array('pattern' => 'Dancer.jpg', 'title' => 'Demo | Dancer in a sweep of color', 'price' => '6800.00', 'asset' => 'fine-arts-dancer'),
    array('pattern' => '793266921910525535.jpg', 'title' => 'Demo | Golden-hour figure study', 'price' => '6200.00', 'asset' => 'fine-arts-golden-hour'),
    array('pattern' => '747597606937041899.jpg', 'title' => 'Demo | Noir portrait in red and black', 'price' => '5100.00', 'asset' => 'fine-arts-noir-portrait'),
    array('pattern' => '234327986859535566.jpg', 'title' => 'Demo | Colorful modern portrait', 'price' => '4700.00', 'asset' => 'fine-arts-colorful-portrait'),
    array('pattern' => 'Grace in Every Step.jpg', 'title' => 'Demo | Grace in every step', 'price' => '7200.00', 'asset' => 'fine-arts-graceful-figure'),
    array('pattern' => '1087126797586564201.jpg', 'title' => 'Demo | Golden moon figure painting', 'price' => '5900.00', 'asset' => 'fine-arts-golden-moon'),
    array('pattern' => '1016195103440099843.jpg', 'title' => 'Demo | Ballerina in the rain', 'price' => '5300.00', 'asset' => 'fine-arts-ballerina-rain'),
    array('pattern' => 'Native American Woman.jpg', 'title' => 'Demo | Native American woman portrait', 'price' => '6300.00', 'asset' => 'fine-arts-native-american-portrait'),
    array('pattern' => 'Elegant Modern Art _ Luxury Abstract Wall Decor Inspiration.jpg', 'title' => 'Demo | Elegant modern gold abstract', 'price' => '6900.00', 'asset' => 'fine-arts-gold-abstract'),
);
$antiqueItems = array(
    array('pattern' => '240661173833318958.jpg', 'title' => 'Demo | Floral gilt hand mirror', 'price' => '7800.00', 'asset' => 'antique-floral-hand-mirror'),
    array('pattern' => '253468285273271093.jpg', 'title' => 'Demo | Engraved antique compact mirror', 'price' => '6500.00', 'asset' => 'antique-engraved-compact'),
    array('pattern' => '1099511696547120781.jpg', 'title' => 'Demo | Carved brass and mahogany telephone', 'price' => '18000.00', 'asset' => 'antique-brass-telephone'),
    array('pattern' => 'Figurines.jpg', 'title' => 'Demo | Ornate Victorian mantel clock', 'price' => '24000.00', 'asset' => 'antique-ornate-mantel-clock'),
    array('pattern' => '1083960204099592082.jpg', 'title' => 'Demo | Carved wood wall clock', 'price' => '32000.00', 'asset' => 'antique-carved-wall-clock'),
    array('pattern' => 'Antique Outdoor Wall Sconces - Victorian Bronze Lamp.jpg', 'title' => 'Demo | Victorian bronze wall sconce', 'price' => '9500.00', 'asset' => 'antique-bronze-wall-sconce'),
    array('pattern' => '_3.jpg', 'title' => 'Demo | Gilded ceremonial ewer', 'price' => '6200.00', 'asset' => 'antique-gilded-ewer'),
    array('pattern' => '38 DIY Painted Vase Ideas To Revitalize Your Home Decor.jpg', 'title' => 'Demo | Patinated turquoise ceramic vase', 'price' => '5900.00', 'asset' => 'antique-turquoise-vase'),
    array('pattern' => '1115626138965740293.jpg', 'title' => 'Demo | Antique brass floral pitcher', 'price' => '7800.00', 'asset' => 'antique-brass-pitcher'),
    array('pattern' => 'Elain Archeron Aesthetic.jpg', 'title' => 'Demo | Vintage floral locket collection', 'price' => '4500.00', 'asset' => 'antique-floral-lockets'),
    array('pattern' => 'Antique Books.jpg', 'title' => 'Demo | Antique books and tortoiseshell glasses', 'price' => '3600.00', 'asset' => 'antique-books-glasses'),
    array('pattern' => '*В наличии*сервиз*.jpg', 'title' => 'Demo | Vintage floral porcelain tea service', 'price' => '18500.00', 'asset' => 'antique-porcelain-tea-service'),
    array('pattern' => 'Amazon_com_ SEHAMANO Vintage Hand Mirror with*.jpg', 'title' => 'Demo | Ornate silver hand mirror', 'price' => '2500.00', 'asset' => 'antique-silver-hand-mirror'),
    array('pattern' => 'Paire de supports de vases chinois du XXe siècle.jpg', 'title' => 'Demo | Carved Chinese rosewood vase stand', 'price' => '16500.00', 'asset' => 'antique-rosewood-vase-stand'),
    array('pattern' => 'Sold at Auction_ CHINESE LACQUER CABINET 87cm high, 128cm high, 43cm deep.jpg', 'title' => 'Demo | Chinese black lacquer floral cabinet', 'price' => '48000.00', 'asset' => 'antique-lacquer-cabinet'),
    array('pattern' => 'hand carved antique chinese chair.jpg', 'title' => 'Demo | Hand-carved Chinese armchair', 'price' => '38000.00', 'asset' => 'antique-carved-armchair'),
    array('pattern' => '969610994785101820.jpg', 'title' => 'Demo | Antique gilt oval wall mirror', 'price' => '19500.00', 'asset' => 'antique-gilt-oval-mirror'),
    array('pattern' => '421508846352426126.jpg', 'title' => 'Demo | Chinese inlaid occasional table', 'price' => '22000.00', 'asset' => 'antique-inlaid-table'),
    array('pattern' => 'Early 20th Century Chinese Carved Rosewood Long Bench, Sofa.jpg', 'title' => 'Demo | Carved rosewood bench', 'price' => '85000.00', 'asset' => 'antique-rosewood-bench'),
    array('pattern' => '1stdibs Lounge Chair - Horseshoe Yoke Back Ming Style Legs Made China Chinese Chinoiserie Stone, Wood, Lacquer.jpg', 'title' => 'Demo | Ming-style horseshoe-back lounge chair', 'price' => '42000.00', 'asset' => 'antique-horseshoe-chair'),
    array('pattern' => '1stdibs Fabric, Wood Painted Chinoiserie Settee.jpg', 'title' => 'Demo | Painted Chinoiserie settee', 'price' => '68000.00', 'asset' => 'antique-chinoiserie-settee'),
    array('pattern' => 'Beautiful aesthetic needlepoint chair.jpg', 'title' => 'Demo | Needlepoint antique side chair', 'price' => '12500.00', 'asset' => 'antique-needlepoint-chair'),
    array('pattern' => '555209460321382857.jpg', 'title' => 'Demo | Floral upholstered chair and stool', 'price' => '28000.00', 'asset' => 'antique-floral-chair-stool'),
    array('pattern' => '*Auction 83*Victorian side table*VERITAS*.jpg', 'title' => 'Demo | Victorian marquetry side table', 'price' => '35000.00', 'asset' => 'antique-victorian-side-table'),
    array('pattern' => 'Vintage Decor Finds.jpg', 'title' => 'Demo | Vintage brass vase and antique books', 'price' => '4000.00', 'asset' => 'antique-brass-vase-books'),
    array('pattern' => '🇬🇧 Inspired by the watercolor artist*.jpg', 'title' => 'Demo | Rustic turquoise vintage lantern', 'price' => '6000.00', 'asset' => 'antique-turquoise-lantern'),
);
$jewelryItems = array(
    array('pattern' => 'ruby earing.jpg', 'title' => 'Demo | Garnet-tone Victorian drop earrings', 'price' => '780000.00', 'asset' => 'jewelry-victorian-garnet-earrings'),
    array('pattern' => '356488126758522454.jpg', 'title' => 'Demo | Sapphire-tone crystal chandelier earrings', 'price' => '850000.00', 'asset' => 'jewelry-blue-crystal-earrings'),
    array('pattern' => '312578030414881630.jpg', 'title' => 'Demo | Blue-stone statement necklace and tiara set', 'price' => '900000.00', 'asset' => 'jewelry-blue-statement-set'),
    array('pattern' => '1112318807996462810.jpg', 'title' => 'Demo | Onyx-tone crystal chandelier earrings', 'price' => '760000.00', 'asset' => 'jewelry-onyx-chandelier-earrings'),
    array('pattern' => 'Lab Created Solid Vintage Victorian Style Dangle*.jpg', 'title' => 'Demo | Victorian-style Argentium silver earrings', 'price' => '540000.00', 'asset' => 'jewelry-argentium-victorian-earrings'),
    array('pattern' => '441563938487326013.jpg', 'title' => 'Demo | Gilded bird-and-branch cuff bracelet', 'price' => '800000.00', 'asset' => 'jewelry-gilded-bird-cuff'),
    array('pattern' => 'Коллекция украшений Людмилы Зыкиной*.jpg', 'title' => 'Demo | Vintage-inspired heirloom jewelry collection', 'price' => '890000.00', 'asset' => 'jewelry-heirloom-collection'),
    array('pattern' => 'Reborn into Twilight.jpg', 'title' => 'Demo | Art Deco floral statement ring', 'price' => '870000.00', 'asset' => 'jewelry-art-deco-floral-ring'),
    array('pattern' => 'Cameo Necklace Vintage Bronze Victorian Filigree*.jpg', 'title' => 'Demo | Victorian cameo-style bronze necklace', 'price' => '560000.00', 'asset' => 'jewelry-victorian-cameo-necklace'),
    array('pattern' => '513410426274807837.jpg', 'title' => 'Demo | Ruby-tone pearl-drop earrings', 'price' => '840000.00', 'asset' => 'jewelry-ruby-pearl-earrings'),
    array('pattern' => 'Baroque Gold & Black Onyx Statement Set.jpg', 'title' => 'Demo | Baroque gold-tone and black statement set', 'price' => '900000.00', 'asset' => 'jewelry-baroque-black-statement-set'),
    array('pattern' => '800655640031234650.jpg', 'title' => 'Demo | Rose-tone crystal cascade brooch', 'price' => '640000.00', 'asset' => 'jewelry-rose-crystal-brooch'),
    array('pattern' => '763641680550720705.jpg', 'title' => 'Demo | Crystal teardrop chandelier earrings', 'price' => '720000.00', 'asset' => 'jewelry-crystal-teardrop-earrings'),
    array('pattern' => '1023231977833752896.jpg', 'title' => 'Demo | Aquamarine-tone bow drop earrings', 'price' => '690000.00', 'asset' => 'jewelry-aquamarine-bow-earrings'),
    array('pattern' => '668573507211875648.jpg', 'title' => 'Demo | Pearl-and-crystal floral hair ornament', 'price' => '820000.00', 'asset' => 'jewelry-pearl-floral-hair-ornament'),
);
$items = $isJewelry ? $jewelryItems : ($isFineArts ? $fineArtsItems : ($isAntiques ? $antiqueItems : ($collection === 'mens' ? $menItems : $womenItems)));

try {
    if (!is_dir($downloads) || is_link($downloads) || !is_file($mapPath) || is_link($mapPath)
        || filesize($mapPath) > 65536) {
        throw new RuntimeException('The local Downloads folder or demo catalog map is unavailable.');
    }
    $map = json_decode((string) file_get_contents($mapPath), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($map) || ($map['demo'] ?? false) !== true || ($map['database'] ?? '') !== $config->databaseName()) {
        throw new RuntimeException('The demo catalog map does not match the selected test database.');
    }

    $database = Database::getInstance($config, new Logger($root . '/storage/logs', $config->logRetentionDays()));
    $pdo = $database->connect();
    if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== $config->databaseName()) {
        throw new RuntimeException('Selected database does not match application configuration.');
    }
    $sellerId = (int) ($map['seller_id'] ?? 0);
    if ($sellerId < 1) { throw new RuntimeException('The demo seller is missing from the catalog map.'); }
    $seller = Store::one($pdo, 'SELECT status FROM users WHERE id = ? LIMIT 1', array($sellerId));
    if ($seller === null || $seller['status'] !== 'active') { throw new RuntimeException('The demo seller is not active.'); }
    $admin = Store::one(
        $pdo,
        'SELECT u.id FROM users u INNER JOIN user_roles ur ON ur.user_id = u.id '
        . 'INNER JOIN roles r ON r.id = ur.role_id WHERE r.name = "admin" AND u.status = "active" '
        . 'ORDER BY u.id LIMIT 1',
        array()
    );
    if ($admin === null) { throw new RuntimeException('An active local administrator is required.'); }
    $adminId = (int) $admin['id'];
    $parentCategory = null;
    $parentId = null;
    if (!$isStaticCatalog) {
        $parentCategory = Store::one(
            $pdo,
            'SELECT id, name FROM categories WHERE is_active = 1 AND (slug = "demo-fashion" OR name = "Demo Fashion") LIMIT 1',
            array()
        );
        if ($parentCategory === null) { throw new RuntimeException('The Demo Fashion category was not found.'); }
        $parentId = (int) $parentCategory['id'];
    }
    $existingCategory = Store::one($pdo, 'SELECT id, parent_id, name, slug, is_active FROM categories WHERE slug = ? LIMIT 1', array($categorySlug));
    $existingParentId = $existingCategory === null || $existingCategory['parent_id'] === null
        ? null
        : (int) $existingCategory['parent_id'];
    if ($existingCategory !== null
        && ($existingParentId !== $parentId
            || $existingCategory['name'] !== $categoryName
            || (int) $existingCategory['is_active'] !== 1)) {
        throw new RuntimeException('The requested category slug is assigned to a different category.');
    }
    if ($isJewelry && $existingCategory === null) {
        throw new RuntimeException('The existing Demo Accessories category was not found.');
    }
    $categoryId = $existingCategory === null ? 0 : (int) $existingCategory['id'];

    foreach ($items as $index => $item) {
        $matches = glob($downloads . DIRECTORY_SEPARATOR . $item['pattern'], GLOB_NOSORT);
        if (!is_array($matches) || count($matches) !== 1 || is_link($matches[0])) {
            throw new RuntimeException('Expected exactly one source image for item ' . ($index + 1) . '.');
        }
        $source = realpath($matches[0]);
        $downloadRoot = realpath($downloads);
        if ($source === false || $downloadRoot === false || dirname($source) !== $downloadRoot) {
            throw new RuntimeException('A source image is outside the Downloads folder.');
        }
        $metadata = ProductImageValidator::inspect($source);
        $item['source'] = $source;
        $item['metadata'] = $metadata;
        $items[$index] = $item;

        $existingProduct = Store::one(
            $pdo,
            'SELECT id, seller_id, category_id, description, purchase_type, status FROM products WHERE title = ? LIMIT 1',
            array($item['title'])
        );
        if ($existingProduct !== null
            && ((int) $existingProduct['seller_id'] !== $sellerId
                || $categoryId < 1
                || (int) $existingProduct['category_id'] !== $categoryId
                || $existingProduct['purchase_type'] !== 'fixed'
                || strpos((string) $existingProduct['description'], 'DEMO ONLY:') !== 0
                || $existingProduct['status'] === 'archived')) {
            throw new RuntimeException('A requested suit title belongs to a non-demo or archived listing.');
        }
        if ($existingProduct !== null) {
            if (!$isStaticCatalog) {
                $image = Store::one($pdo, 'SELECT id FROM product_images WHERE product_id = ? ORDER BY position LIMIT 1', array((int) $existingProduct['id']));
                if ($image !== null) { $item['image_id'] = (int) $image['id']; }
            }
            $item['product_id'] = (int) $existingProduct['id'];
            $items[$index] = $item;
        }
    }

    if ($dryRun) {
        fwrite(STDOUT, json_encode(array(
            'dry_run' => true,
            'database' => $config->databaseName(),
            'parent_category' => $parentCategory === null ? null : $parentCategory['name'],
            'collection' => $collection,
            'category_exists' => $existingCategory !== null,
            'items' => array_map(static function (array $item) use ($isStaticCatalog, $root): array {
                return array(
                    'title' => $item['title'],
                    'price_egp_demo' => $item['price'],
                    'source_bytes' => $item['metadata']['byte_size'],
                    'image_dimensions' => $item['metadata']['width'] . 'x' . $item['metadata']['height'],
                    'already_imported' => isset($item['product_id'])
                        && ($isStaticCatalog
                            ? is_file($root . '/public/assets/luxury/' . $item['asset'] . '.' . $item['metadata']['extension'])
                            : isset($item['image_id'])),
                );
            }, $items),
        ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(0);
    }

    if ($categoryId < 1) {
        $categoryId = (new CategoryService($database))->create($adminId, array(
            'parent_id' => $parentId === null ? '' : (string) $parentId,
            'name' => $categoryName,
            'slug' => $categorySlug,
            'description' => $isFineArts
                ? 'A curated collection of portraits, paintings and expressive fine art. Demo listings and prices are illustrative only.'
                : ($isAntiques
                    ? 'A curated collection of antique-inspired objects, furniture and decorative pieces. Demo listings and prices are illustrative only.'
                    : ($isJewelry
                        ? 'A curated collection of jewelry-inspired demo listings. Prices are illustrative only and do not represent appraisals or authenticity.'
                        : 'A curated collection of ' . $audience . ' tailored suits and coordinated outfits. Demo listings are illustrative only.')),
            'position' => $isFineArts ? '70' : ($isAntiques ? '65' : '40'),
        ));
    }

    $products = new ProductListingService($database);
    $addedIds = array();
    $imageInsert = $pdo->prepare(
        'INSERT INTO product_images (product_id, stored_name, position, mime_type, byte_size, width, height, created_at) '
        . 'VALUES (:product, :stored_name, 1, :mime_type, :byte_size, :width, :height, UTC_TIMESTAMP())'
    );
    foreach ($items as $item) {
        $productId = isset($item['product_id']) ? (int) $item['product_id'] : $products->create($sellerId, array(
            'category_id' => (string) $categoryId,
            'title' => $item['title'],
            'description' => 'DEMO ONLY: illustrative ' . $audience . ($isFineArts ? ' artwork' : ($isAntiques ? ' collectible' : ($isJewelry ? ' jewelry piece' : ' suit'))) . ' listing for the local BidSquare preview. This is not a real item for sale and the price is not an appraisal or authenticity claim.',
            'condition_label' => 'Demo item',
            'purchase_type' => 'fixed',
            'price' => $item['price'],
            'stock_on_hand' => '100',
            'attr_style' => $isStaticCatalog ? 'Other' : 'Minimalist',
            'attr_period' => $isAntiques ? '' : '2000s onward',
            'attr_material' => $isStaticCatalog ? 'Other' : 'Fabric',
        ));

        if ($isStaticCatalog) {
            $assetName = $item['asset'] . '.' . $item['metadata']['extension'];
            $assetPath = $root . '/public/assets/luxury/' . $assetName;
            if (is_link($assetPath)) { throw new RuntimeException('A static demo asset path is a symbolic link.'); }
            if (is_file($assetPath)) {
                if (hash_file('sha256', $assetPath) !== hash_file('sha256', $item['source'])) {
                    throw new RuntimeException('A static demo asset already exists with different contents.');
                }
            } elseif (!copy($item['source'], $assetPath)) {
                throw new RuntimeException('Could not copy a static demo image to public assets.');
            }
            ProductImageValidator::inspect($assetPath);
        } elseif (!isset($item['image_id'])) {
            $storedName = bin2hex(random_bytes(32)) . '.' . $item['metadata']['extension'];
            $target = $root . '/storage/uploads/products/' . $storedName;
            if (!is_dir(dirname($target)) || is_link(dirname($target)) || !is_writable(dirname($target))) {
                throw new RuntimeException('The verified private product image directory is not writable.');
            }
            if (!copy($item['source'], $target)) { throw new RuntimeException('Could not copy a suit image to private storage.'); }
            try {
                $copiedMetadata = ProductImageValidator::inspect($target);
                $pdo->beginTransaction();
                $lock = $pdo->prepare('SELECT status FROM products WHERE id = ? AND seller_id = ? FOR UPDATE');
                $lock->execute(array($productId, $sellerId));
                $status = $lock->fetchColumn();
                if (!in_array($status, array('draft', 'pending_review', 'approved'), true)) {
                    throw new RuntimeException('The suit listing is not eligible for an image.');
                }
                $imageInsert->execute(array(
                    ':product' => $productId,
                    ':stored_name' => $storedName,
                    ':mime_type' => $copiedMetadata['mime_type'],
                    ':byte_size' => $copiedMetadata['byte_size'],
                    ':width' => $copiedMetadata['width'],
                    ':height' => $copiedMetadata['height'],
                ));
                $imageId = (int) $pdo->lastInsertId();
                if ($status === 'approved') {
                    $pdo->prepare(
                        'UPDATE products SET status = "pending_review", submitted_at = UTC_TIMESTAMP(), '
                        . 'reviewed_at = NULL, reviewed_by = NULL, moderation_note = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?'
                    )->execute(array($productId));
                }
                (new AuditLogRepository())->insert($pdo, $adminId, 'catalog.product_image_added', 'product', $productId, array('image_id' => $imageId));
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                if (is_file($target) && !is_link($target)) { unlink($target); }
                throw $error;
            }
        } elseif (!$isStaticCatalog) {
            $imageId = (int) $item['image_id'];
        }

        $status = Store::one($pdo, 'SELECT status FROM products WHERE id = ? AND seller_id = ? LIMIT 1', array($productId, $sellerId));
        if ($status === null) { throw new RuntimeException('A demo listing disappeared during import.'); }
        if (in_array($status['status'], array('draft', 'rejected'), true)) {
            $products->submit($sellerId, $productId);
            $status['status'] = 'pending_review';
        }
        if ($status['status'] === 'pending_review') {
            $products->moderate($adminId, $productId, 'approve', '');
        } elseif ($status['status'] !== 'approved') {
            throw new RuntimeException('A demo listing has an unexpected moderation status.');
        }
        $addedIds[] = $productId;
        $map['images'][(string) $productId] = $isStaticCatalog ? $item['asset'] : $collection . '-suit-' . $productId;
    }

    $map['products'] = array_values(array_unique(array_merge(array_map('intval', $map['products'] ?? array()), $addedIds)));
    $map[$productsMapKey] = array_values(array_unique(array_map('intval', $addedIds)));
    $map[$versionMapKey] = 1;
    if (file_put_contents($mapPath, json_encode($map, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
        throw new RuntimeException('Demo listings were saved but the catalog map could not be updated; inspect before retrying.');
    }
    fwrite(STDOUT, json_encode(array(
        'demo_only' => true,
        'category_slug' => $categorySlug,
        'collection' => $collection,
        'category_id' => $categoryId,
        'product_count' => count($addedIds),
        'product_ids' => $addedIds,
        'all_prices_egp_are_demo' => true,
    ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, 'Demo collection import stopped: ' . get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
