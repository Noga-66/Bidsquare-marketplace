<?php
declare(strict_types=1);

// Test-only loopback router: real templates/assets, synthetic records, no database or sessions.
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', array('127.0.0.1', '::1'), true)) {
    http_response_code(404); exit;
}
require dirname(__DIR__, 2) . '/autoload.php';
use BidSquare\Views\View;

$root = dirname(__DIR__, 2);
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (is_string($path) && (strpos($path, '/assets/') === 0 || $path === '/favicon.svg')) { return false; }
header('Content-Type: text/html; charset=UTF-8');
header('Content-Security-Policy: default-src \'self\'; base-uri \'self\'; form-action \'self\'; frame-ancestors \'none\'; object-src \'none\'');
header('X-Content-Type-Options: nosniff');
$view = new View($root . '/app/Views');
$categories = require __DIR__ . '/collections.php';
$common = array('authUser' => null, 'csrfToken' => 'browser-fixture-csrf', 'categories' => $categories);
if ($path === '/') {
    echo $view->render('home', $common + ['title'=>'BidSquare', 'listingTotal'=>24, 'featured'=>[],
        'fixedItems'=>[], 'auctionItems'=>[], 'recentReviews'=>[]]);
} elseif ($path === '/category') {
    $slug = $_GET['slug'] ?? '';
    $category = is_string($slug) ? (array_column($categories, null, 'slug')[$slug] ?? null) : null;
    if (!$category) { http_response_code(404); exit; }
    echo $view->render('catalog/index', $common + ['title'=>$category['name'], 'pageTitle'=>View::categoryName($category['name']),
        'baseUrl'=>'/category', 'baseQuery'=>['slug'=>$slug], 'filters'=>['category_id'=>(string)$category['id']],
        'category'=>$category, 'children'=>array_filter($categories, static fn($c) => $c['parent_id'] === $category['id']),
        'feedTab'=>null, 'feedTabs'=>[], 'result'=>['items'=>[], 'total'=>0, 'page'=>1, 'page_size'=>12, 'conditions'=>[]]]);
} elseif ($path === '/admin/manage') {
    $common['authUser'] = ['id'=>98,'roles'=>['admin']];
    $row = ['id'=>62,'seller_id'=>20,'seller_email'=>'studio@example.invalid','title'=>'Framed canvas, terracotta and ochre',
        'category_name'=>'Decorative Arts','purchase_type'=>'fixed','price'=>'1250.50','stock_on_hand'=>3,
        'reserved_quantity'=>0,'updated_at'=>'2026-12-14 12:00:00','status'=>'approved'];
    echo $view->render('marketplace/admin', $common + ['title'=>'Products', 'section'=>'products','pageNumber'=>1,
        'records'=>[$row, array_merge($row, ['id'=>61, 'title'=>'Porcelain tea set', 'reserved_quantity'=>1])]]);
} elseif ($path === '/help') {
    echo $view->render('help', $common + array('title' => 'Help | BidSquare'));
} elseif ($path === '/reset-password') {
    echo $view->render('auth/reset-password', $common + array('title' => 'Choose a new password | BidSquare', 'error' => null, 'message' => null));
} elseif ($path === '/forgot-password') {
    echo $view->render('auth/forgot-password', $common + array('title' => 'Reset your password | BidSquare', 'deliveryAvailable' => false, 'error' => null, 'message' => null));
} elseif ($path === '/login') {
    echo $view->render('auth/login', $common + array('title' => 'Sign in | BidSquare', 'next' => '', 'email' => '', 'message' => null, 'error' => null));
} elseif ($path === '/products') {
    $products = array();
    for ($i = 1; $i <= 6; $i++) {
        $products[] = array('id' => 900000 + $i, 'seller_id' => 999999, 'title' => 'Browser fixture item ' . $i,
            'category_name' => 'Home', 'condition_label' => 'new', 'purchase_type' => $i > 4 ? 'auction' : 'fixed',
            'price' => '100.00', 'auction_id' => $i > 4 ? 900000 + $i : null, 'auction_current_price' => '120.00',
            'auction_starts_at' => gmdate('Y-m-d H:i:s', time() - 60), 'auction_ends_at' => gmdate('Y-m-d H:i:s', time() + 86400),
            'auction_accepts_bids' => true, 'estimate_low' => null, 'estimate_high' => null, 'image_id' => null,
            'demo_image_url' => '/assets/luxury/tote.jpg', 'bid_count' => 2);
    }
    echo $view->render('catalog/index', $common + array('title' => 'Marketplace listings | BidSquare', 'pageTitle' => 'Marketplace listings',
        'baseUrl' => '/products', 'baseQuery' => array(), 'filters' => array(), 'category' => null, 'children' => array(),
        'feedTab' => null, 'feedTabs' => array(), 'result' => array('items' => $products, 'total' => 6, 'page' => 1, 'page_size' => 12, 'conditions' => array('new'))));
} else {
    http_response_code(404); echo 'Fixture not found.';
}
