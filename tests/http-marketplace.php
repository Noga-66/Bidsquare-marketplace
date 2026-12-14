<?php
declare(strict_types=1);

/** Opt-in loopback HTTP acceptance checks. Retains marked financial/audit history; never migrates. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Repositories\UserRepository;
use BidSquare\Services\AuthenticationService;
use BidSquare\Services\CategoryService;
use BidSquare\Services\DashboardService;
use BidSquare\Services\OrderService;
use BidSquare\Services\ProductListingService;
use BidSquare\Services\RoleAssignmentService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

function httpCheck(bool $condition, string $message): void
{
    $GLOBALS['httpLastAssertion'] = $message;
    if (!$condition) { throw new RuntimeException('HTTP acceptance assertion failed.'); }
    $GLOBALS['httpPassed'] = ($GLOBALS['httpPassed'] ?? 0) + 1;
    fwrite(STDOUT, 'PASS: ' . $message . PHP_EOL);
}

final class AcceptanceClient
{
    private $curl;
    private $base;
    public function __construct(string $base)
    {
        $this->base = $base;
        $this->curl = curl_init();
        curl_setopt_array($this->curl, array(CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_PROXY => '', CURLOPT_VERBOSE => false));
    }
    public function request(string $path, ?array $fields = null, array $requestHeaders = array()): array
    {
        if (!preg_match('~\A/(?!/)[^\r\n]*\z~', $path)) { throw new RuntimeException('Unsafe acceptance path.'); }
        $location = ''; $headers = array();
        curl_setopt_array($this->curl, array(CURLOPT_URL => $this->base . $path, CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location, &$headers): int {
                if (stripos($line, 'Location:') === 0) { $location = trim(substr($line, 9)); }
                $colon = strpos($line, ':');
                if ($colon !== false) { $headers[strtolower(substr($line, 0, $colon))][] = trim(substr($line, $colon + 1)); }
                return strlen($line);
            }));
        if ($fields === null) { curl_setopt($this->curl, CURLOPT_HTTPGET, true); }
        else { curl_setopt($this->curl, CURLOPT_POSTFIELDS, http_build_query($fields)); }
        $body = curl_exec($this->curl);
        if (!is_string($body)) { throw new RuntimeException('Loopback HTTP request failed.'); }
        return array('status' => (int)curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), 'location' => $location, 'body' => $body, 'headers' => $headers);
    }
    public function sessionFingerprint(): string
    {
        foreach (curl_getinfo($this->curl, CURLINFO_COOKIELIST) as $cookie) {
            $parts = explode("\t", $cookie);
            if (count($parts) === 7 && $parts[5] === 'BIDSQUARESID') { return hash('sha256', $parts[6]); }
        }
        return '';
    }
    public function __destruct() { curl_close($this->curl); }
}

function httpForm(string $html, string $action, ?int $product = null): array
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try { $loaded = $document->loadHTML($html); }
    finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    if (!$loaded) { throw new RuntimeException('Acceptance form could not be parsed.'); }
    $xpath = new DOMXPath($document);
    foreach ($xpath->query('//form') as $form) {
        if ($form->getAttribute('action') !== $action) { continue; }
        $fields = array();
        foreach ($xpath->query('.//input|.//select|.//textarea', $form) as $control) {
            $name = $control->getAttribute('name');
            if ($name === '' || $control->hasAttribute('disabled')) { continue; }
            if (in_array(strtolower($control->getAttribute('type')), array('checkbox','radio'), true) && !$control->hasAttribute('checked')) { continue; }
            if ($control->tagName === 'textarea') { $fields[$name] = $control->textContent; }
            elseif ($control->tagName === 'select') {
                $selected = $xpath->query('.//option[@selected]', $control)->item(0) ?? $xpath->query('.//option', $control)->item(0);
                $fields[$name] = $selected === null ? '' : $selected->getAttribute('value');
            } else { $fields[$name] = $control->getAttribute('value'); }
        }
        if ($product === null || ($fields['id'] ?? '') === (string)$product) { return $fields; }
    }
    throw new RuntimeException('Expected acceptance form is missing.');
}

function httpLogin(AcceptanceClient $client, string $email, string $password, string $next = ''): array
{
    $page = $client->request('/login' . ($next === '' ? '' : '?next=' . rawurlencode($next)));
    if ($page['status'] !== 200) { throw new RuntimeException('Login page unavailable.'); }
    return $client->request('/login', array_merge(httpForm($page['body'], '/login'), array('email' => $email, 'password' => $password)));
}

function httpCsrf(AcceptanceClient $client): string
{
    return httpForm($client->request('/help')['body'], '/logout')['_csrf'];
}

function httpSubmitDisabled(string $html, string $action): bool
{
    $document = new DOMDocument(); $previous = libxml_use_internal_errors(true);
    try { $document->loadHTML($html); } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    $xpath = new DOMXPath($document);
    foreach ($xpath->query('//form') as $form) {
        if ($form->getAttribute('action') === $action && $xpath->query('.//button[@type="submit" and @disabled]', $form)->length > 0) { return true; }
    }
    return false;
}

if (defined('BIDSQUARE_HTTP_HELPERS_ONLY') && BIDSQUARE_HTTP_HELPERS_ONLY === true) { return; }

try {
    Environment::load(dirname(__DIR__) . '/.env');
    $config = AppConfig::fromEnvironment();
    if ($argv !== array($argv[0], '--allow-test-writes') || $config->environment() !== 'test'
        || !preg_match('/\A[a-zA-Z0-9_]+_test\z/', $config->databaseName())
        || !in_array($config->databaseHost(), array('127.0.0.1', 'localhost'), true) || $config->appKey() === ''
        || !extension_loaded('curl') || !extension_loaded('dom') || !function_exists('proc_open')) {
        fwrite(STDERR, "Requires --allow-test-writes, APP_ENV=test, a local dedicated *_test database, APP_KEY, and PHP curl/dom/proc_open. No SQL attempted.\n"); exit(2);
    }
} catch (Throwable $error) { fwrite(STDERR, "Invalid HTTP acceptance environment. No SQL attempted.\n"); exit(2); }

$marker = 'http-' . bin2hex(random_bytes(8));
$stage = 'database preflight'; $exitCode = 0; $process = null; $productionProcess = null; $region = null; $product = null; $category = null; $orderIds = array(); $extraProducts = array();
try {
    $database = Database::getInstance($config, new Logger(dirname(__DIR__) . '/storage/logs', $config->logRetentionDays()));
    $pdo = $database->connect();
    httpCheck((string)$pdo->query('SELECT DATABASE()')->fetchColumn() === $config->databaseName(), 'Explicit dedicated test database selected');
    foreach (array('001_phase3_authentication', '002_marketplace_listings', '003_phase5_auctions', '004_phase6_orders', '005_phase8_community', '006_auction_estimates', '007_product_attributes', '008_listing_delivery_options') as $migration) {
        if (Store::one($pdo, 'SELECT migration_id FROM schema_migrations WHERE migration_id=?', array($migration)) === null) { throw new RuntimeException('Missing required migration.'); }
    }
    $stage = 'marked fixture setup';
    $authentication = new AuthenticationService($database, new UserRepository($database), $config->appKey(), 5, 900, 900);
    $password = bin2hex(random_bytes(24)); $ids = array(); $emails = array();
    foreach (array('buyer', 'seller', 'admin', 'other') as $role) {
        $emails[$role] = $marker . '_' . $role . '@example.invalid';
        $ids[$role] = $authentication->register($emails[$role], $password);
    }
    // A single marked test administrator seed; never grant roles to preexisting accounts.
    Store::statement($pdo, 'INSERT INTO user_roles (user_id,role_id,created_at) SELECT ?,id,UTC_TIMESTAMP() FROM roles WHERE name="admin"', array($ids['admin']));
    (new RoleAssignmentService($database))->assign($ids['admin'], $ids['seller'], 'seller');
    (new RoleAssignmentService($database))->assign($ids['admin'], $ids['other'], 'seller');
    $categories = new CategoryService($database); $listings = new ProductListingService($database); $orders = new OrderService($database); $admin = new DashboardService($database);
    $category = $categories->create($ids['admin'], array('name' => 'HTTP acceptance ' . $marker, 'slug' => $marker, 'position' => '0'));
    $regionName = 'Synthetic HTTP test-only region ' . $marker;
    $admin->region($ids['admin'], array('name' => $regionName, 'fee' => '25.00', 'is_active' => '1', 'approved_schedule' => '1'));
    $region = (int)Store::one($pdo, 'SELECT id FROM delivery_regions WHERE name=?', array($regionName))['id'];
    $product = $listings->create($ids['seller'], array('category_id' => (string)$category, 'title' => 'HTTP acceptance bag ' . $marker,
        'description' => 'Synthetic HTTP acceptance listing, retained for audit history.', 'condition_label' => 'New',
        'purchase_type' => 'fixed', 'price' => '100.00', 'stock_on_hand' => '5', 'delivery_option' => 'delivery'));
    $listings->submit($ids['seller'], $product); $listings->moderate($ids['admin'], $product, 'approve', '');
    $auctionProduct = $listings->create($ids['seller'], array('category_id' => (string)$category, 'title' => 'HTTP auction ' . $marker,
        'description' => 'Synthetic HTTP auction setup fixture, retained for audit.', 'condition_label' => 'New',
        'purchase_type' => 'auction', 'price' => '', 'stock_on_hand' => '1', 'delivery_option' => 'delivery'));
    $extraProducts[] = $auctionProduct;
    $stage = 'temporary loopback server';
    $socket = stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage);
    if (!is_resource($socket)) { throw new RuntimeException('No loopback port available.'); }
    $port = (int)substr(strrchr((string)stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $base = 'http://127.0.0.1:' . $port; $environment = getenv();
    $environment['APP_URL'] = $base; $environment['UPLOAD_STORAGE_VERIFIED'] = 'false';
    unset($environment['PHP_CLI_SERVER_WORKERS']); // The one owned server process must own every request.
    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(array(PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, '-t', 'public', 'public/index.php'),
        array(0 => array('pipe', 'r'), 1 => array('file', $nullDevice, 'a'), 2 => array('file', $nullDevice, 'a')), $pipes, dirname(__DIR__), $environment, array('bypass_shell' => true));
    if (!is_resource($process)) { throw new RuntimeException('Loopback server did not start.'); } fclose($pipes[0]);
    $anonymous = new AcceptanceClient($base); $ready = false;
    for ($n = 0; $n < 50; $n++) {
        if (!proc_get_status($process)['running']) { break; }
        try { $ready = $anonymous->request('/health')['status'] === 200; } catch (Throwable $error) { }
        if ($ready) { break; } usleep(100000);
    }
    httpCheck($ready, 'Temporary loopback server answers health request');
    $stage = 'public help and response headers';
    $help = $anonymous->request('/help');
    httpCheck($help['status'] === 200 && strpos($help['body'], 'id="account-recovery"') !== false
        && strpos($help['body'], '15 minutes') !== false && strpos($help['body'], '24 hours') !== false, 'Public help explains current buying and recovery workflows');
    httpCheck(($help['headers']['x-content-type-options'][0] ?? '') === 'nosniff'
        && ($help['headers']['x-frame-options'][0] ?? '') === 'DENY'
        && ($help['headers']['cache-control'][0] ?? '') === 'no-store'
        && strpos($help['headers']['content-security-policy'][0] ?? '', "frame-ancestors 'none'") !== false
        && preg_match('/\A[a-f0-9]{24}\z/', $help['headers']['x-request-id'][0] ?? '') === 1, 'Help retains security headers, private caching policy and request correlation');
    $stage = 'login and favorites';
    $redirect = $anonymous->request('/checkout?id=' . $product);
    httpCheck($redirect['status'] === 302 && $redirect['location'] === '/login?next=' . rawurlencode('/checkout?id=' . $product), 'Anonymous checkout retains its listing through login');
    $buyer = new AcceptanceClient($base); $seller = new AcceptanceClient($base); $other = new AcceptanceClient($base);
    $buyer->request('/login'); $sessionBeforeLogin = $buyer->sessionFingerprint();
    $login = httpLogin($buyer, $emails['buyer'], $password, '/checkout?id=' . $product);
    httpCheck($login['status'] === 303 && $login['location'] === '/checkout?id=' . $product, 'Buyer login resumes selected checkout');
    httpCheck($sessionBeforeLogin !== '' && $buyer->sessionFingerprint() !== '' && $buyer->sessionFingerprint() !== $sessionBeforeLogin, 'Successful sign-in rotates the browser session');
    httpCheck(httpLogin($seller, $emails['seller'], $password)['status'] === 303 && httpLogin($other, $emails['other'], $password)['status'] === 303, 'Independent seller and other-buyer sessions authenticate');
    $home = $buyer->request('/'); $favorite = httpForm($home['body'], '/watchlist', $product);
    preg_match_all('~class="product-card-image" href="/product\?id=([0-9]+)"~', $home['body'], $cards);
    httpCheck(count($cards[1]) > 0 && count(array_unique($cards[1])) === count($cards[1]),
        'Homepage displays distinct products across fixed-price, auction and latest sections');
    httpCheck($home['status'] === 200 && $buyer->request('/watchlist', $favorite)['status'] === 303, 'Authenticated homepage favorite submits with its CSRF token');
    $stage = 'role checks and profile recovery';
    httpCheck($buyer->request('/admin/manage')['status'] === 403 && $buyer->request('/products/create')['status'] === 403, 'Ordinary buyers cannot access administrator or seller tools');
    $signedHelp = $buyer->request('/help');
    httpCheck($signedHelp['status'] === 200 && isset(httpForm($signedHelp['body'], '/logout')['_csrf']), 'Help preserves signed-in navigation and logout token');
    $profile = array_merge(httpForm($buyer->request('/account/profile')['body'], '/account/profile'), array(
        'display_name' => 'HTTP Buyer <script>unsafe()</script>', 'phone' => 'invalid',
        'address' => 'Synthetic profile address for acceptance only.', 'region_id' => (string)$region));
    $invalidProfile = $buyer->request('/account/profile', $profile);
    httpCheck($invalidProfile['status'] === 422 && strpos($invalidProfile['body'], 'HTTP Buyer &lt;script&gt;unsafe()&lt;/script&gt;') !== false
        && strpos($invalidProfile['body'], '<script>unsafe()</script>') === false
        && httpForm($invalidProfile['body'], '/account/profile')['address'] === $profile['address'], 'Invalid profile submissions preserve and escape editable values');
    $profile['phone'] = '01000000000';
    httpCheck($buyer->request('/account/profile', $profile)['status'] === 303, 'Corrected profile submission succeeds');
    $malformedRegion = $profile; $malformedRegion['region_id'] = array('bad');
    httpCheck($buyer->request('/account/profile', $malformedRegion)['status'] === 422
        && (int)Store::one($pdo, 'SELECT region_id FROM user_profiles WHERE user_id=?', array($ids['buyer']))['region_id'] === $region,
        'Malformed profile region is rejected without clearing saved delivery data');
    $stage = 'saved search Unicode and ownership';
    $search = httpForm($buyer->request('/watchlist')['body'], '/searches');
    $keyword = str_repeat("\u{1F60A}", 100); $designer = str_repeat("\u{65E5}", 80);
    $search = array_merge($search, array('name' => 'Unicode ' . $marker, 'q' => $keyword, 'attr_designer' => $designer, 'seller_id' => (string)$ids['seller']));
    httpCheck($buyer->request('/searches', $search)['status'] === 303, 'Unicode keyword and designer filters can be saved through HTTP');
    $saved = Store::one($pdo, 'SELECT id,filters_json FROM saved_searches WHERE user_id=? AND name=?', array($ids['buyer'], $search['name']));
    $savedFilters = json_decode($saved['filters_json'], true, 512, JSON_THROW_ON_ERROR);
    httpCheck($savedFilters['q'] === $keyword && $savedFilters['attr_designer'] === $designer && $savedFilters['seller_id'] === (string)$ids['seller'], 'Saved search retains full Unicode and seller restrictions');
    $deleteSearch = array('_csrf' => httpCsrf($other), 'id' => (string)$saved['id']);
    $jsonHeaders = ['Accept: application/json'];
    $blocked = $other->request('/searches/delete', $deleteSearch, $jsonHeaders);
    httpCheck($blocked['status'] === 422 && isset(json_decode($blocked['body'], true)['error'])
        && Store::one($pdo, 'SELECT id FROM saved_searches WHERE id=?', [(int)$saved['id']]) !== null,
        'Another account cannot delete a saved search and receives a JSON error');
    $savedForm = httpForm($buyer->request('/watchlist')['body'], '/searches/delete', (int)$saved['id']);
    $deleted = $buyer->request('/searches/delete', $savedForm, $jsonHeaders);
    $payload = json_decode($deleted['body'], true);
    httpCheck($deleted['status'] === 200 && !empty($payload['deleted']) && $payload['id'] === (int)$saved['id']
        && Store::one($pdo, 'SELECT id FROM saved_searches WHERE id=?', [(int)$saved['id']]) === null,
        'AJAX saved-search deletion removes the selected owner record and returns its ID');
    httpCheck($buyer->request('/searches/delete', $savedForm, $jsonHeaders)['status'] === 422,
        'Deleting a missing search never reports another success');
    $badSearch = $search; $badSearch['q'] = array('invalid');
    $badSearchRes = $buyer->request('/searches', $badSearch);
    httpCheck($badSearchRes['status'] === 422 && strpos($badSearchRes['body'], 'role="alert"') !== false
        && strpos($badSearchRes['body'], $search['name']) !== false, 'Malformed saved-search filter is rejected while preserving valid search fields');
    $stage = 'auction setup validation and private listing ownership';
    httpCheck($other->request('/products/edit?id=' . $auctionProduct)['status'] === 404
        && $other->request('/auctions/setup?product_id=' . $auctionProduct)['status'] === 404, 'Another seller cannot read private listing or auction setup');
    $setup = httpForm($seller->request('/auctions/setup?product_id=' . $auctionProduct)['body'], '/auctions/setup');
    $setup = array_merge($setup, array('starts_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'ends_at' => gmdate('Y-m-d H:i:s', time() + 7200),
        'starting_price' => '100.00', 'minimum_increment' => '5.00', 'estimate_low' => '90.00', 'estimate_high' => '150.00'));
    $maliciousSetup = $setup; $maliciousSetup['starts_at'] = array('<script>unsafe()</script>');
    $setupError = $seller->request('/auctions/setup', $maliciousSetup);
    httpCheck($setupError['status'] === 422 && strpos($setupError['body'], '<script>unsafe()</script>') === false
        && httpForm($setupError['body'], '/auctions/setup')['starting_price'] === '100.00', 'Array auction input returns a recoverable validation form without unsafe markup');
    httpCheck($seller->request('/auctions/setup', $setup)['status'] === 303, 'Seller can create valid future auction terms');
    $reschedule = httpForm($seller->request('/auctions/setup?product_id=' . $auctionProduct)['body'], '/auctions/reschedule');
    $reschedule['estimate_low'] = array('invalid');
    httpCheck($seller->request('/auctions/reschedule', $reschedule)['status'] === 422, 'Malformed auction reschedule estimates return validation status');
    $upload = array('_csrf' => httpCsrf($seller), 'product_id' => (string)$auctionProduct);
    $disabledUpload = $seller->request('/products/images/add', $upload);
    httpCheck($disabledUpload['status'] === 422 && (int)Store::one($pdo, 'SELECT COUNT(*) AS n FROM product_images WHERE product_id=?', array($auctionProduct))['n'] === 0,
        'Disabled upload gate rejects image mutation without writing private uploads');
    $stage = 'checkout validation';
    $checkoutPage = $buyer->request('/checkout?id=' . $product); $fields = httpForm($checkoutPage['body'], '/checkout');
    $quantityName = 'quantities[' . $product . ']';
    httpCheck(isset($fields[$quantityName]), 'Checkout presents the selected listing quantity');
    $fields = array_merge($fields, array($quantityName => '2', 'region_id' => (string)$region, 'recipient_name' => 'HTTP Test Buyer',
        'phone' => '01000000000', 'address' => 'Synthetic test address, Cairo, Egypt.', 'total' => '0.01', 'delivery_fee' => '0.00'));
    $badCsrf = $fields; $badCsrf['_csrf'] = 'invalid';
    httpCheck($buyer->request('/checkout', $badCsrf)['status'] === 403, 'Incorrect checkout CSRF token is rejected');
    unset($badCsrf['_csrf']);
    httpCheck($buyer->request('/checkout', $badCsrf)['status'] === 403, 'Missing checkout CSRF token is rejected');
    $badQuantity = $fields; $badQuantity[$quantityName] = '6';
    httpCheck($buyer->request('/checkout', $badQuantity)['status'] === 422, 'Checkout rejects quantity exceeding available stock');
    $ownPage = $seller->request('/checkout?id=' . $product);
    httpCheck($ownPage['status'] === 200 && httpSubmitDisabled($ownPage['body'], '/checkout')
        && strpos($ownPage['body'], 'You cannot buy your own listing.') !== false, 'Seller checkout explains self-purchase denial and disables submission');
    $ownCheckout = $fields; $ownCheckout['_csrf'] = httpCsrf($seller);
    httpCheck($seller->request('/checkout', $ownCheckout)['status'] === 422, 'Server rejects seller self-purchase with a valid seller CSRF token');
    $stage = 'payment failure success and replay';
    foreach (array('failure', 'success') as $outcome) {
        $created = $buyer->request('/checkout', $fields);
        if ($created['status'] !== 303 || !preg_match('~\A/order\?id=([1-9][0-9]*)\z~', $created['location'], $match)) { throw new RuntimeException('Checkout did not create an order.'); }
        $orderId = (int)$match[1]; $orderIds[] = $orderId;
        $state = Store::one($pdo, 'SELECT total,subtotal,delivery_fee FROM orders WHERE id=?', array($orderId));
        httpCheck($state['total'] === '225.00' && $state['subtotal'] === '200.00' && $state['delivery_fee'] === '25.00', 'HTTP checkout calculates quantity and EGP delivery totals on the server');
        $reserved = Store::one($pdo, 'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?', array($product));
        httpCheck((int)$reserved['stock_on_hand'] === 5 && (int)$reserved['reserved_quantity'] === 2, 'HTTP checkout reserves exactly two units without consuming stock');
        $paymentPage = $buyer->request($created['location']); $payment = httpForm($paymentPage['body'], '/order/pay'); $payment['outcome'] = $outcome;
        if ($outcome === 'failure') {
            $stage = 'production simulated-payment rejection';
            // Make this marked auction otherwise eligible, so denial proves the payment gate.
            $listings->submit($ids['seller'], $auctionProduct); $listings->moderate($ids['admin'], $auctionProduct, 'approve', '');
            Store::statement($pdo, 'UPDATE auctions SET starts_at=TIMESTAMPADD(MINUTE,-1,UTC_TIMESTAMP()),ends_at=TIMESTAMPADD(HOUR,1,UTC_TIMESTAMP()),status="active" WHERE product_id=?', array($auctionProduct));
            $productionSocket = stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage);
            if (!is_resource($productionSocket)) { throw new RuntimeException('No production-check loopback port available.'); }
            $productionPort = (int)substr(strrchr((string)stream_socket_get_name($productionSocket, false), ':'), 1); fclose($productionSocket);
            $productionBase = 'http://127.0.0.1:' . $productionPort;
            $productionEnvironment = $environment;
            $productionEnvironment['APP_ENV'] = 'production'; $productionEnvironment['APP_DEBUG'] = 'false'; $productionEnvironment['APP_URL'] = $productionBase;
            $productionProcess = proc_open(array(PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . $productionPort, '-t', 'public', 'public/index.php'),
                array(0 => array('pipe', 'r'), 1 => array('file', $nullDevice, 'a'), 2 => array('file', $nullDevice, 'a')), $productionPipes, dirname(__DIR__), $productionEnvironment, array('bypass_shell' => true));
            if (!is_resource($productionProcess)) { throw new RuntimeException('Production-check loopback server did not start.'); } fclose($productionPipes[0]);
            $production = new AcceptanceClient($productionBase); $productionReady = false;
            for ($n = 0; $n < 50; $n++) {
                try { $productionReady = $production->request('/health')['status'] === 200; } catch (Throwable $error) { }
                if ($productionReady) { break; } usleep(100000);
            }
            httpCheck($productionReady && httpLogin($production, $emails['buyer'], $password)['status'] === 303,
                'Production-configured loopback process authenticates the marked buyer');
            $snapshot = static function () use ($pdo, $orderId, $product, $ids, $auctionProduct): array {
                return array(
                    Store::one($pdo, 'SELECT * FROM orders WHERE id=?', array($orderId)),
                    Store::all($pdo, 'SELECT * FROM payment_attempts WHERE order_id=? ORDER BY id', array($orderId)),
                    Store::all($pdo, 'SELECT * FROM stock_reservations WHERE order_id=? ORDER BY id', array($orderId)),
                    Store::one($pdo, 'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?', array($product)),
                    Store::one($pdo, 'SELECT COUNT(*) AS n FROM orders WHERE buyer_id=?', array($ids['buyer'])),
                    Store::all($pdo, 'SELECT b.* FROM bids b INNER JOIN auctions a ON a.id=b.auction_id WHERE a.product_id=? ORDER BY b.id', array($auctionProduct)),
                );
            };
            $beforeProduction = $snapshot();
            $productionPage = $production->request($created['location']);
            httpCheck($productionPage['status'] === 200 && strpos($productionPage['body'], 'action="/order/pay"') === false
                && strpos($productionPage['body'], $payment['key']) === false
                && strpos($productionPage['body'], 'Online payments, checkout and bidding are currently unavailable.') !== false,
                'Production order omits simulation controls and issued payment key');
            $productionToken = httpCsrf($production);
            foreach (array('success','failure') as $blockedOutcome) {
                $blockedPayment = $production->request('/order/pay', array('_csrf' => $productionToken, 'id' => (string)$orderId, 'key' => $payment['key'], 'outcome' => $blockedOutcome));
                httpCheck($blockedPayment['status'] === 422 && strpos($blockedPayment['body'], 'Online payments, checkout and bidding are currently unavailable.') !== false,
                    'Production crafted simulated ' . $blockedOutcome . ' payment is rejected');
            }
            httpCheck($production->request('/order/attempt', array('_csrf' => $productionToken, 'id' => (string)$orderId))['status'] === 422,
                'Production payment-attempt creation is rejected');
            $blockedCheckout = $fields; $blockedCheckout['_csrf'] = $productionToken;
            httpCheck($production->request('/checkout?id=' . $product)['status'] === 503
                && $production->request('/checkout', $blockedCheckout)['status'] === 503,
                'Production checkout page and crafted checkout cannot reserve stock');
            $productionAuctionId = (int)Store::one($pdo, 'SELECT id FROM auctions WHERE product_id=?', array($auctionProduct))['id'];
            $blockedBid = $production->request('/auction/bid', array('_csrf' => $productionToken, 'auction_id' => (string)$productionAuctionId, 'amount' => '1000000.00'));
            httpCheck($blockedBid['status'] === 422 && strpos($blockedBid['body'], 'Online payments, checkout and bidding are currently unavailable.') !== false
                && strpos($blockedBid['body'], 'action="/auction/bid"') === false,
                'Production crafted auction bid is rejected and rendered bidding stays unavailable');
            httpCheck($snapshot() === $beforeProduction, 'Production rejections preserve order, payment, reservation, stock and bid snapshots');
            proc_terminate($productionProcess); for ($n = 0; $n < 30 && proc_get_status($productionProcess)['running']; $n++) { usleep(100000); } proc_close($productionProcess); $productionProcess = null;
            $stage = 'payment failure success and replay';
        }
        httpCheck($other->request($created['location'])['status'] === 403 && $other->request('/order/pay', array_merge($payment, array('_csrf' => httpCsrf($other))))['status'] === 403, 'Another buyer cannot view or pay the order');
        httpCheck($buyer->request('/order/pay', $payment)['status'] === 303, 'HTTP simulated payment records its requested outcome');
        $payment['outcome'] = $outcome === 'failure' ? 'success' : 'failure';
        httpCheck($buyer->request('/order/pay', $payment)['status'] === 303, 'Replayed payment key returns its original result');
        $stock = Store::one($pdo, 'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?', array($product));
        $order = Store::one($pdo, 'SELECT status FROM orders WHERE id=?', array($orderId));
        httpCheck((int)$stock['stock_on_hand'] === ($outcome === 'failure' ? 5 : 3) && (int)$stock['reserved_quantity'] === 0 && $order['status'] === ($outcome === 'failure' ? 'payment_failed' : 'paid'), 'Payment outcome and replay change stock exactly once');
    }
    $stage = 'shipping and delivery';
    $shipment = httpForm($seller->request('/order?id=' . $orderId)['body'], '/order/ship');
    $badShipment = $seller->request('/order/ship', array_merge($shipment, array('carrier' => 'X', 'tracking_number' => 'KEEP-' . $marker)));
    httpCheck($badShipment['status'] === 422 && strpos($badShipment['body'], 'role="alert"') !== false
        && strpos($badShipment['body'], 'KEEP-' . $marker) !== false, 'Invalid shipment returns inline 422 error and preserves entered tracking reference');
    $shipment = array_merge($shipment, array('carrier' => 'Synthetic carrier', 'tracking_number' => $marker));
    httpCheck($seller->request('/order/ship', $shipment)['status'] === 303 && $seller->request('/order/ship', $shipment)['status'] === 303, 'Seller can create and update the single order shipment');
    $complete = httpForm($buyer->request('/order?id=' . $orderId)['body'], '/order/complete');
    httpCheck($buyer->request('/order/complete', $complete)['status'] === 303, 'Buyer confirms delivery through the order form');
    $delivery = Store::one($pdo, 'SELECT o.status,(SELECT COUNT(*) FROM shipments s WHERE s.order_id=o.id) AS shipments FROM orders o WHERE o.id=?', array($orderId));
    httpCheck($delivery['status'] === 'completed' && (int)$delivery['shipments'] === 1, 'Delivery completes the order with one shipment retained');
    $stage = 'review and dispute access';
    $reviewForm = httpForm($buyer->request('/order?id=' . $orderId)['body'], '/order/review');
    $badReview = $buyer->request('/order/review', array_merge($reviewForm, array('rating' => '3', 'body' => 'ok')));
    httpCheck($badReview['status'] === 422 && strpos($badReview['body'], 'role="alert"') !== false
        && strpos($badReview['body'], '>ok</textarea>') !== false, 'Invalid order review returns inline 422 error and retains comment');
    $review = array_merge($reviewForm, array('rating' => '4', 'body' => 'Synthetic HTTP review <script>unsafe()</script>'));
    httpCheck($buyer->request('/order/review', $review)['status'] === 303 && $buyer->request('/order/review', $review)['status'] === 422, 'Completed purchase permits one review and rejects duplicates');
    $sellerProfile = $anonymous->request('/seller-profile?id=' . $ids['seller'] . '&page=999');
    httpCheck($sellerProfile['status'] === 200 && strpos($sellerProfile['body'], 'Synthetic HTTP review &lt;script&gt;unsafe()&lt;/script&gt;') !== false
        && strpos($sellerProfile['body'], '<script>unsafe()</script>') === false, 'Seller review page clamps oversized page and escapes review text');
    $case = array_merge(httpForm($buyer->request('/order?id=' . $orderId)['body'], '/dispute/open'), array('kind' => 'return', 'subject' => 'Synthetic HTTP return', 'body' => 'This is an acceptance case for the synthetic order.'));
    $opened = $buyer->request('/dispute/open', $case);
    httpCheck($opened['status'] === 303 && preg_match('~\A/dispute\?id=[1-9][0-9]*\z~', $opened['location']) === 1, 'Buyer can open a return case on their completed order');
    httpCheck($other->request($opened['location'])['status'] === 403, 'Another account cannot view the order case');
    $caseId = (int)substr($opened['location'], strlen('/dispute?id='));
    $casePage = $buyer->request($opened['location']); $message = httpForm($casePage['body'], '/dispute/message');
    $message['body'] = 'A follow-up message from the HTTP acceptance buyer.';
    $reply = $buyer->request('/dispute/message', $message);
    httpCheck($reply['status'] === 303 && $reply['location'] === '/dispute?id=' . $caseId . '&page=1'
        && strpos($buyer->request($reply['location'])['body'], $message['body']) !== false, 'Case reply redirects to the page containing the committed message');
    httpCheck($buyer->request('/dispute/claim', array('_csrf' => httpCsrf($buyer), 'id' => (string)$caseId))['status'] === 403,
        'Buyer cannot invoke staff case assignment');
    $ordersPage = $buyer->request('/orders');
    httpCheck($ordersPage['status'] === 200 && strpos($ordersPage['body'], 'href="/order?id=' . $orderId . '"') !== false
        && strpos($ordersPage['body'], '>Next</a>') === false,
        'Order lookahead renders the buyer records without an empty next page');
    $casesPage = $buyer->request('/disputes');
    httpCheck($casesPage['status'] === 200 && strpos($casesPage['body'], 'href="/dispute?id=' . $caseId . '"') !== false
        && strpos($casesPage['body'], '>Next</a>') === false,
        'Case lookahead renders the participant records without an empty next page');
    $administrator = new AcceptanceClient($base);
    if (httpLogin($administrator, $emails['admin'], $password)['status'] !== 303) { throw new RuntimeException('Marked administrator could not sign in.'); }
    $accountsPage = $administrator->request('/admin/manage?section=users');
    $hasMoreAccounts = Store::one($pdo, 'SELECT id FROM users ORDER BY id DESC LIMIT 1 OFFSET 50') !== null;
    httpCheck($accountsPage['status'] === 200
        && (strpos($accountsPage['body'], 'href="/admin/manage?section=users&amp;page=2">Next</a>') !== false) === $hasMoreAccounts,
        'Administration lookahead matches the persisted following record');
    require __DIR__ . '/http-admin.php';
    $stage = 'session invalidation and logout';
    (new RoleAssignmentService($database))->assign($ids['admin'], $ids['buyer'], 'seller');
    $invalidated = $buyer->request('/account/profile');
    httpCheck($invalidated['status'] === 302 && $invalidated['location'] === '/login', 'Role change invalidates an existing browser session');
    httpCheck(httpLogin($buyer, $emails['buyer'], $password)['status'] === 303, 'Buyer can sign in again after role change');
    $sessionBeforeLogout = $buyer->sessionFingerprint();
    httpCheck(Store::one($pdo, 'SELECT HEX(session_id_hash) AS digest FROM auth_sessions WHERE session_id_hash=UNHEX(?)', array($sessionBeforeLogout)) !== null,
        'Authenticated browser session exists as a hash in database storage');
    $logout = $buyer->request('/logout', httpForm($buyer->request('/help')['body'], '/logout'));
    httpCheck($logout['status'] === 303 && $buyer->request('/account/profile')['status'] === 302,
        'Logout removes access to protected profile pages');
    httpCheck(Store::one($pdo, 'SELECT HEX(session_id_hash) AS digest FROM auth_sessions WHERE session_id_hash=UNHEX(?)', array($sessionBeforeLogout)) === null,
        'Logout destroys the old database session record');
} catch (Throwable $error) {
    $exitCode = 1; fwrite(STDERR, 'HTTP acceptance stopped during ' . $stage . '. Check private application logs; marked history is retained.' . PHP_EOL);
    if ($error->getMessage() === 'HTTP acceptance assertion failed.') { fwrite(STDERR, 'Failed check: ' . ($GLOBALS['httpLastAssertion'] ?? 'unknown') . PHP_EOL); }
} finally {
    if (is_resource($productionProcess)) { proc_terminate($productionProcess); for ($n = 0; $n < 30 && proc_get_status($productionProcess)['running']; $n++) { usleep(100000); } proc_close($productionProcess); }
    if (is_resource($process)) { proc_terminate($process); for ($n = 0; $n < 30 && proc_get_status($process)['running']; $n++) { usleep(100000); } proc_close($process); }
    try {
        if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
        if ($region !== null) { $admin->region($ids['admin'], array('region_id' => (string)$region, 'name' => $regionName, 'fee' => '25.00', 'approved_schedule' => '1')); }
    } catch (Throwable $cleanupError) { $exitCode = 1; fwrite(STDERR, "Fixture cleanup needs review; disable its synthetic region before other local shopping.\n"); }
    foreach ($orderIds as $id) {
        try { $detail = $orders->detail($ids['buyer'], $id); if ($detail['status'] === 'pending_payment') { $orders->pay($ids['buyer'], $id, $detail['attempts'][0]['idempotency_key'], 'failure'); } }
        catch (Throwable $cleanupError) { $exitCode = 1; fwrite(STDERR, "Marked pending order cleanup needs review.\n"); }
    }
    try { if ($product !== null) { $listings->archive($ids['seller'], $product); } }
    catch (Throwable $cleanupError) { $exitCode = 1; fwrite(STDERR, "Marked listing archival needs review.\n"); }
    foreach ($extraProducts as $extraProduct) {
        try {
            if (Store::one($pdo, 'SELECT status FROM products WHERE id=?', [$extraProduct])['status'] === 'archived') { continue; }
            // The production-gate auction was opened only for this marked fixture.
            Store::statement($pdo, 'UPDATE auctions a SET a.status="scheduled",a.starts_at=TIMESTAMPADD(HOUR,1,UTC_TIMESTAMP()),a.ends_at=TIMESTAMPADD(HOUR,2,UTC_TIMESTAMP()) WHERE a.product_id=? AND a.status="active" AND NOT EXISTS(SELECT 1 FROM bids b WHERE b.auction_id=a.id)', array($extraProduct));
            $listings->archive($ids['seller'], $extraProduct);
        }
        catch (Throwable $cleanupError) { $exitCode = 1; fwrite(STDERR, "Marked extra listing archival needs review.\n"); }
    }
    try { if ($category !== null) { $categories->setActive($ids['admin'], $category, false); } }
    catch (Throwable $cleanupError) { $exitCode = 1; fwrite(STDERR, "Marked category deactivation needs review.\n"); }
}
fwrite(STDOUT, 'HTTP fixture marker: ' . $marker . '. Financial and audit records retained; no migrations performed.' . PHP_EOL);
fwrite(STDOUT, 'HTTP assertions passed: ' . ($GLOBALS['httpPassed'] ?? 0) . '. Exit status: ' . $exitCode . '.' . PHP_EOL);
exit($exitCode);
