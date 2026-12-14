<?php
declare(strict_types=1);

// Included by run.php. These checks render real views and call request/authorization
// behavior without opening a database connection or starting an application server.

function webRegressionViews(): \BidSquare\Views\View
{
    return new \BidSquare\Views\View(dirname(__DIR__) . '/app/Views');
}

runTest('Case messages expose Next only when another conversation page exists', function (): void {
    $case = array('id'=>7,'order_id'=>9,'subject'=>'Case <review>','kind'=>'dispute','status'=>'resolved',
        'assigned_to'=>null,'history'=>array(),'has_next_messages'=>false,
        'messages'=>array_fill(0,100,array('actor_id'=>3,'created_at'=>'2026-12-13 10:00:00','body'=>'A safe message.')));
    $data = array('title'=>'Case #7','case'=>$case,'csrfToken'=>'case-token','pageNumber'=>1);
    $html = webRegressionRender('marketplace/dispute',$data);
    check(strpos($html,'&amp;page=2')===false,'A full final conversation page offered an empty Next page.');
    $data['case']['has_next_messages']=true;
    $html = webRegressionRender('marketplace/dispute',$data);
    check(strpos($html,'&amp;page=2')!==false,'A further conversation page cannot be reached.');
}, $passed, $failed);

function webRegressionRender(string $template, array $data, ?\BidSquare\Views\View $views = null): string
{
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        return ($views ?? webRegressionViews())->render($template, $data);
    } finally {
        restore_error_handler();
    }
}

function webRegressionProduct(array $overrides = array()): array
{
    return array_merge(array(
        'id' => 41, 'seller_id' => 8, 'category_id' => 3,
        'title' => 'Leather bag <script>bad()</script>', 'description' => 'A carefully described bag.',
        'condition_label' => 'Lightly used', 'purchase_type' => 'fixed', 'status' => 'approved',
        'price' => '1250.00', 'stock_on_hand' => 3, 'reserved_quantity' => 0,
        'delivery_option' => 'delivery', 'category_name' => 'Bags', 'image_id' => null,
        'images' => array(), 'attributes' => array(), 'demo_image_url' => null,
        'auction_id' => null, 'auction_current_price' => null, 'auction_ends_at' => null,
        'estimate_low' => null, 'estimate_high' => null, 'bid_count' => 0,
    ), $overrides);
}

function webRegressionCatalogData(?array $user, array $filters = array()): array
{
    return array(
        'title' => 'Marketplace listings | BidSquare', 'pageTitle' => 'Marketplace listings',
        'baseUrl' => '/products', 'baseQuery' => array(), 'feedTab' => null, 'feedTabs' => array(),
        'category' => null, 'children' => array(), 'categories' => array(),
        'authUser' => $user, 'csrfToken' => 'csrf-<test>', 'filters' => $filters,
        'result' => array('items' => array(webRegressionProduct()), 'total' => 1, 'page' => 1, 'page_size' => 12),
    );
}

/** Return complete rendered forms, rejecting nested or unterminated forms. */
function webRegressionForms(string $html): array
{
    preg_match_all('~</?form\b[^>]*>~i', $html, $matches, PREG_OFFSET_CAPTURE);
    $forms = array();
    $start = null;
    foreach ($matches[0] as $match) {
        if (stripos($match[0], '</form') === 0) {
            check($start !== null, 'Rendered page contains a form end without an opening form.');
            $forms[] = substr($html, $start, $match[1] + strlen($match[0]) - $start);
            $start = null;
        } else {
            check($start === null, 'Rendered page nests independent forms, changing submitted fields.');
            $start = $match[1];
        }
    }
    check($start === null, 'Rendered page contains an unclosed form.');
    return $forms;
}

function webRegressionFormsFor(string $html, string $action): array
{
    return array_values(array_filter(webRegressionForms($html), static function (string $form) use ($action): bool {
        return preg_match('~\A<form\b[^>]*\baction="' . preg_quote($action, '~') . '"~i', $form) === 1;
    }));
}

runTest('Login destinations allow only known local pages and numeric resource IDs', function (): void {
    foreach (array('/watchlist', '/dashboard', '/orders', '/notifications', '/disputes', '/checkout?id=41', '/auction?id=1', '/order?id=999999999999999999') as $destination) {
        check(\BidSquare\Support\LoginDestination::normalize($destination) === $destination, 'A valid marketplace return destination was lost.');
    }
    foreach (array(
        'https://example.test', '//example.test', '/\\example.test', '/admin/manage', '/logout',
        '/checkout?id=0', '/checkout?id=-1', '/checkout?id=01', '/checkout?id=1000000000000000000',
        '/checkout?id=1&next=//example.test', '/checkout?id[]=1', '/order?id=1#elsewhere',
        '/%2fexample.test', '/checkout%3Fid=1', "/watchlist\r\nLocation: https://example.test", '',
    ) as $destination) {
        check(\BidSquare\Support\LoginDestination::normalize($destination) === '', 'An untrusted post-login destination was accepted.');
    }
}, $passed, $failed);

runTest('Login return requests retain checkout identity without replaying mutations', function (): void {
    $destination = '\BidSquare\Support\LoginDestination';
    check($destination::forRequest(new \BidSquare\Http\Request('GET', '/checkout', array('id' => '41', 'total' => '0.01'))) === '/checkout?id=41', 'Checkout return lost the product ID or retained an untrusted total.');
    check($destination::forRequest(new \BidSquare\Http\Request('HEAD', '/order', array('id' => '9'))) === '/order?id=9', 'Safe HEAD request lost its return page.');
    check($destination::forRequest(new \BidSquare\Http\Request('POST', '/checkout', array('id' => '41'))) === '', 'A mutation was turned into a replay destination.');
    check($destination::forRequest(new \BidSquare\Http\Request('GET', '/checkout', array('id' => array('41')))) === '', 'Array resource ID was accepted for a return destination.');
}, $passed, $failed);

runTest('Anonymous checkout resumes after login and staff cannot bypass buyer eligibility', function (): void {
    $guard = new \BidSquare\Middleware\RequireRoleMiddleware(array('buyer', 'seller'), webRegressionViews());
    $calls = 0;
    $next = static function (\BidSquare\Http\Request $request) use (&$calls): \BidSquare\Http\Response {
        $calls++;
        return \BidSquare\Http\Response::html('authorized checkout');
    };
    $request = new \BidSquare\Http\Request('GET', '/checkout', array('id' => '41'));
    $anonymous = $guard->process($request, $next);
    check($anonymous->status() === 302 && $anonymous->headers()['Location'] === '/login?next=%2Fcheckout%3Fid%3D41', 'Anonymous checkout did not preserve its safe return page.');
    check($anonymous->headers()['Cache-Control'] === 'no-store', 'Authentication redirect may be cached.');
    $staff = $request->withAttribute('auth_user', array('id' => 4, 'status' => 'active', 'roles' => array('support', 'admin')));
    check($guard->process($staff, $next)->status() === 403, 'Staff-only account was granted purchase access.');
    $suspended = $request->withAttribute('auth_user', array('id' => 4, 'status' => 'suspended', 'roles' => array('buyer')));
    check($guard->process($suspended, $next)->status() === 302, 'Suspended buyer reached checkout.');
    $buyer = $request->withAttribute('auth_user', array('id' => 4, 'status' => 'active', 'roles' => array('buyer')));
    check($guard->process($buyer, $next)->body() === 'authorized checkout' && $calls === 1, 'Role guard invoked checkout for an ineligible account.');
}, $passed, $failed);

runTest('Signed-in login page redirects use the same destination allowlist', function (): void {
    // Constructors do not connect; loginForm exits through its authenticated branch.
    $logger = new \BidSquare\Support\Logger(sys_get_temp_dir());
    $database = \BidSquare\Database\Database::getInstance();
    $users = new \BidSquare\Repositories\UserRepository($database);
    $key = str_repeat('a', 64);
    $controller = new \BidSquare\Controllers\AuthController(
        webRegressionViews(),
        new \BidSquare\Services\AuthenticationService($database, $users, $key, 5, 300, 300, $logger),
        new \BidSquare\Services\PasswordResetService($database, $users, new \BidSquare\Services\LoginRateLimiter($database, $key, 5, 300, 300, $logger), null, 'http://localhost', false),
        new \BidSquare\Services\SessionManager($database), $logger
    );
    foreach (array('/checkout?id=41' => '/checkout?id=41', '//example.test' => '/account', "/watchlist\r\nX-Test: 1" => '/account') as $input => $expected) {
        $request = (new \BidSquare\Http\Request('GET', '/login', array('next' => $input)))
            ->withAttribute('auth_user', array('id' => 4, 'status' => 'active', 'roles' => array('buyer')));
        $response = $controller->loginForm($request);
        check($response->status() === 303 && $response->headers()['Location'] === $expected, 'Already signed-in login flow escaped the return allowlist.');
    }
}, $passed, $failed);

runTest('Catalog favorites submit independently with the correct authenticated context', function (): void {
    $html = webRegressionRender('catalog/index', webRegressionCatalogData(array('id' => 4, 'status' => 'active', 'roles' => array('buyer'))));
    $favorites = webRegressionFormsFor($html, '/watchlist');
    check(count($favorites) === 1, 'Signed-in catalog card lost its favorite action.');
    check(strpos($favorites[0], 'method="post"') !== false && strpos($favorites[0], 'name="id" value="41"') !== false, 'Favorite action used the wrong HTTP method or listing.');
    check(strpos($favorites[0], 'name="_csrf" value="csrf-&lt;test&gt;"') !== false, 'Favorite form lost its escaped CSRF token.');
    $filters = webRegressionFormsFor($html, '/products');
    $filterForm = array_values(array_filter($filters, static function (string $form): bool { return strpos($form, 'id="catalog-filters"') !== false; }));
    check(count($filterForm) === 1 && strpos($filterForm[0], 'name="_csrf"') === false, 'Filter GET form includes private favorite fields.');
    check(strpos($html, '<select name="sort" form="catalog-filters">') !== false && strpos($html, '<select name="per_page" form="catalog-filters">') !== false, 'Sort or page size is disconnected from the submitted filters.');
    check(strpos($html, '<script>bad()</script>') === false, 'Untrusted listing title became executable markup.');
}, $passed, $failed);

runTest('Reusing a View does not leak account state or favorite tokens to anonymous pages', function (): void {
    $views = webRegressionViews();
    $signedIn = webRegressionRender('catalog/index', webRegressionCatalogData(array('id' => 4, 'status' => 'active', 'roles' => array('buyer'))), $views);
    check(count(webRegressionFormsFor($signedIn, '/logout')) === 1 && strpos($signedIn, 'href="/account"') !== false, 'Signed-in navigation lost account or sign-out controls.');
    $anonymousData = webRegressionCatalogData(null);
    $anonymousData['csrfToken'] = null;
    $anonymous = webRegressionRender('catalog/index', $anonymousData, $views);
    check(count(webRegressionFormsFor($anonymous, '/logout')) === 0 && count(webRegressionFormsFor($anonymous, '/watchlist')) === 0, 'Anonymous page inherited signed-in mutations.');
    check(strpos($anonymous, 'csrf-&lt;test&gt;') === false && strpos($anonymous, 'href="/login"') !== false, 'Anonymous navigation retained a prior private token or account state.');
}, $passed, $failed);

runTest('Catalog, favourites and detail show the exact demo price and mapped original image', function (): void {
    $product = webRegressionProduct(array(
        'id' => 212, 'title' => 'Demo | Pearl-and-crystal floral hair ornament',
        'price' => '820000.00', 'category_name' => 'Demo Accessories', 'condition_label' => 'Demo item',
        'demo_image_url' => '/assets/luxury/jewelry-pearl-floral-hair-ornament.jpg', 'available' => true,
    ));
    $data = webRegressionCatalogData(null);
    $data['result']['items'] = array($product);
    $pages = array(
        webRegressionRender('catalog/index', $data),
        webRegressionRender('marketplace/library', array('library' => array('products' => array($product), 'searches' => array()), 'csrfToken' => 'library-token', 'authUser' => null)),
        webRegressionRender('catalog/show', array('product' => $product, 'authUser' => null, 'csrfToken' => null)),
    );
    foreach ($pages as $html) {
        check(strpos($html, 'EGP 820,000.00') !== false, 'The displayed amount changed or lost thousands grouping.');
        check(strpos($html, 'src="' . $product['demo_image_url'] . '"') !== false, 'The available demo listing lost its original mapped image.');
        check(strpos($html, $product['title']) !== false && strpos($html, 'Demo item') !== false, 'The display concealed the listing\'s demo designation.');
        check(strpos($html, 'class="image-placeholder') === false, 'The available mapped image was replaced by a placeholder.');
    }
    $product['image_id'] = 91;
    check(\BidSquare\Support\ProductCardImage::source($product) === '/product-image?id=91', 'A demo mapping overrode the seller\'s real listing image.');
}, $passed, $failed);

runTest('Favourites retain auction actions below exact prices and handle missing auction terms', function (): void {
    $auction = webRegressionProduct(array('purchase_type' => 'auction', 'price' => null, 'available' => true,
        'auction_id' => 7, 'auction_current_price' => '1234567.89', 'bid_count' => 2,
        'auction_starts_at' => '2020-01-01 00:00:00', 'auction_ends_at' => '2099-01-01 00:00:00', 'auction_accepts_bids' => true));
    $html = webRegressionRender('marketplace/library', array('library' => array('products' => array($auction), 'searches' => array()), 'csrfToken' => 'library-token', 'authUser' => null));
    $priceAt = strpos($html, 'EGP 1,234,567.89');
    $bidsAt = strpos($html, '>2 bids<');
    $actionAt = strpos($html, '>Place bid</a>');
    check($priceAt !== false && $bidsAt !== false && $actionAt !== false && $priceAt < $bidsAt && $bidsAt < $actionAt,
        'Auction price, bid information and action appeared in the wrong order.');
    $auction['available'] = false;
    $auction['auction_current_price'] = null;
    $html = webRegressionRender('marketplace/library', array('library' => array('products' => array($auction), 'searches' => array()), 'csrfToken' => 'library-token', 'authUser' => null));
    check(strpos($html, 'This listing is currently unavailable.') !== false && strpos($html, 'class="product-price"') === false,
        'Missing auction terms broke the saved listing or invented a zero price.');
    check(strpos($html, 'data-auction-card-action') === false, 'Unavailable auction offered a bidding action.');
}, $passed, $failed);

runTest('Staff catalog cards do not offer purchase-role favorite mutations', function (): void {
    foreach (array('support', 'admin') as $role) {
        $html = webRegressionRender('catalog/index', webRegressionCatalogData(array('id' => 4, 'status' => 'active', 'roles' => array($role))));
        check(count(webRegressionFormsFor($html, '/watchlist')) === 0, 'Staff-only card offered a buyer/seller mutation.');
    }
}, $passed, $failed);

runTest('Homepage cards propagate buyer context across every featured section', function (): void {
    $html = webRegressionRender('home', array(
        'title' => 'BidSquare | Marketplace & Auctions', 'listingTotal' => 1, 'categories' => array(),
        'authUser' => array('id' => 4, 'status' => 'active', 'roles' => array('buyer')), 'csrfToken' => 'home-token',
        'featured' => [webRegressionProduct()], 'fixedItems' => [webRegressionProduct(['id'=>42])],
        'auctionItems' => [webRegressionProduct(['id'=>43,'purchase_type'=>'auction','auction_id'=>92,'auction_current_price'=>'120.00'])],
    ));
    $forms = webRegressionFormsFor($html, '/watchlist');
    check(count($forms) === 3, 'One of the homepage card sections omitted authenticated favorite context.');
    foreach ([41,42,43] as $id) {
        check(substr_count($html, 'name="id" value="' . $id . '"') === 1, 'Homepage duplicated a product favourite.');
    }
    foreach ($forms as $form) {
        check(strpos($form, 'name="_csrf" value="home-token"') !== false, 'Homepage favorite used a missing or unrelated token.');
    }
}, $passed, $failed);

runTest('Catalog filters retain category and seller restrictions with safe array input handling', function (): void {
    $data = webRegressionCatalogData(null, array('category_id' => '3', 'seller_id' => '8', 'condition' => 'Lightly used'));
    $data['categories'] = array(array('id' => 3, 'parent_id' => null, 'name' => 'Bags', 'slug' => 'bags'));
    $html = webRegressionRender('catalog/index', $data);
    $forms = webRegressionFormsFor($html, '/products');
    $filter = implode('', array_filter($forms, static function (string $form): bool { return strpos($form, 'id="catalog-filters"') !== false; }));
    check(strpos($filter, 'name="seller_id" value="8"') !== false, 'Applying filters dropped the seller restriction.');
    foreach (array('category_id' => '3', 'condition' => 'Lightly used') as $name => $value) {
        preg_match('~<select\b[^>]*\bname="' . preg_quote($name, '~') . '"[^>]*>(.*?)</select>~s', $filter, $select);
        check(isset($select[1]) && preg_match('~<option\b[^>]*\bvalue="' . preg_quote($value, '~') . '"[^>]*\bselected\b~', $select[1]) === 1,
            'Applying filters dropped the selected ' . $name . '.');
    }
    $data['filters'] = array('category_id' => array('3'));
    webRegressionRender('catalog/index', $data);
    $data['baseUrl'] = '/feed';
    $data['feedTab'] = 'buy-now';
    $html = webRegressionRender('catalog/index', $data);
    check(strpos($html, 'href="/feed?tab=buy-now">Clear all</a>') !== false, 'Clearing feed filters switched to another tab.');
}, $passed, $failed);

runTest('Auction bid forms reflect server eligibility and preserve private return identity', function (): void {
    $auction = array(
        'id' => 7, 'product_id' => 41, 'seller_id' => 8, 'title' => 'Auction bag', 'description' => 'A described item.',
        'current_price' => '1200.00', 'minimum_increment' => '50.00', 'status' => 'active',
        'starts_at' => '2026-12-01 00:00:00', 'ends_at' => '2026-12-31 00:00:00',
        'delivery_option' => 'delivery', 'accepts_bids' => true,
    );
    $data = array('title' => 'Auction | BidSquare', 'auction' => $auction,
        'authUser' => array('id' => 4, 'status' => 'active', 'roles' => array('buyer')), 'csrfToken' => 'bid-token',
        'bids' => array(), 'bidActivity' => array('bid_count' => 0, 'recent_bids' => array()), 'pageNumber' => 1);
    $open = webRegressionRender('auction/show', $data);
    $bidForms = webRegressionFormsFor($open, '/auction/bid');
    check(count($bidForms) === 1 && strpos($bidForms[0], ' disabled') === false, 'Eligible active auction did not offer an enabled bid form.');
    $data['auction']['accepts_bids'] = false;
    $scheduled = webRegressionRender('auction/show', $data);
    check(substr_count(webRegressionFormsFor($scheduled, '/auction/bid')[0], ' disabled') === 2, 'Server-ineligible auction left bid controls enabled.');
    $data['auction']['delivery_option'] = 'pickup';
    $pickup = webRegressionRender('auction/show', $data);
    check(count(webRegressionFormsFor($pickup, '/auction/bid')) === 0, 'Pickup-only auction allowed bid submission.');
    $data['auction'] = $auction;
    $data['authUser']['id'] = 8;
    check(count(webRegressionFormsFor(webRegressionRender('auction/show', $data), '/auction/bid')) === 0, 'Seller saw a form for bidding on their own auction.');
    $data['authUser'] = null;
    $anonymous = webRegressionRender('auction/show', $data);
    check(strpos($anonymous, 'href="/login?next=%2Fauction%3Fid%3D7"') !== false, 'Anonymous bidder lost the auction return page.');
}, $passed, $failed);

runTest('Auction history displays recent activity separately from paginated history', function (): void {
    $data = array(
        'title' => 'Auction | BidSquare', 'authUser' => null, 'csrfToken' => null, 'pageNumber' => 2,
        'auction' => array('id' => 7, 'product_id' => 41, 'seller_id' => 8, 'title' => 'Auction bag', 'description' => 'Description',
            'current_price' => '1300.00', 'minimum_increment' => '50.00', 'status' => 'active',
            'starts_at' => '2026-12-01 00:00:00', 'ends_at' => '2026-12-31 00:00:00', 'delivery_option' => 'delivery', 'accepts_bids' => true),
        'bidActivity' => array('bid_count' => 101, 'recent_bids' => array(array('amount' => '1300.00', 'created_at' => '2026-12-12 10:00:00'))),
        'bids' => array(array('amount' => '1000.00', 'created_at' => '2026-12-10 10:00:00')),
    );
    $html = webRegressionRender('auction/show', $data);
    check(strpos($html, '101 accepted bid(s)') !== false, 'Bid count incorrectly reflects the current history page size.');
    preg_match('~<ol id="live-bids">(.*?)</ol>~s', $html, $recent);
    check(isset($recent[1]) && strpos($recent[1], '1300.00') !== false && strpos($recent[1], '1000.00') === false, 'Live activity copied an older history page.');
    check(strpos($html, '<ol start="101">') !== false && strpos($html, 'EGP 1000.00') !== false, 'Paginated bid history lost its position or historical amount.');
    check(strpos($html, 'datetime="2026-12-12T10:00:00Z"') !== false, 'Bid timestamps lost the UTC marker needed for local rendering.');
}, $passed, $failed);

runTest('Listing drafts render auction creation without a required fixed price', function (): void {
    $data = array('title' => 'Create a listing | BidSquare', 'authUser' => array('id' => 8, 'status' => 'active', 'roles' => array('seller')),
        'csrfToken' => 'listing-token', 'categories' => array(), 'editing' => false, 'product' => array(), 'error' => null);
    $html = webRegressionRender('catalog/form', $data);
    preg_match('~<input\b[^>]*id="price"[^>]*>~', $html, $price);
    check(isset($price[0]) && !preg_match('~\brequired\b~', $price[0]), 'Without JavaScript, fixed-price validation blocks choosing a timed auction.');
    check(strpos($html, '<noscript>') !== false && strpos($html, 'set quantity to 1') !== false, 'Auction creation has no native-form guidance.');
    $data['product'] = array('purchase_type' => 'auction', 'attributes' => array('designer' => 'Maker <script>bad()</script>'));
    $data['error'] = 'Please correct the title.';
    $html = webRegressionRender('catalog/form', $data);
    check(strpos($html, 'Maker &lt;script&gt;bad()&lt;/script&gt;') !== false && strpos($html, '<script>bad()</script>') === false, 'Retrying listing validation lost or failed to escape the submitted attribute.');
}, $passed, $failed);

runTest('Checkout exposes exact delivery quotes while retaining native server-priced form fields', function (): void {
    $html = webRegressionRender('marketplace/checkout', array(
        'title' => 'Checkout', 'authUser' => array('id' => 4, 'status' => 'active', 'roles' => array('buyer')),
        'csrfToken' => 'quote-token', 'checkoutSource' => 'direct', 'checkoutProductId' => 41,
        'cart' => array('subtotal' => '1200.05', 'errors' => array(), 'items' => array(array(
            'id' => 41, 'title' => 'A listed bag', 'price' => '1200.05', 'quantity' => '1',
            'available_quantity' => 3, 'available' => true, 'eligible' => true,
            'image_id' => null, 'demo_image_url' => null, 'line_total' => '1200.05', 'error' => null,
        ))),
        'profile' => array('region_id' => 6), 'regions' => array(array('id' => 6, 'name' => 'Cairo <test>', 'fee' => '45.10')),
    ));
    $form = webRegressionFormsFor($html, '/checkout')[0];
    check(strpos($html, 'src="/assets/js/checkout.js"') !== false && strpos($form, 'data-unit-price="1200.05"') !== false,
        'Delivery quote script or exact item price was omitted.');
    check(strpos($form, 'name="quantities[41]"') !== false && strpos($form, 'data-delivery-fee="45.10" selected') !== false,
        'Native quantity or preselected regional fee is missing.');
    check(strpos($form, 'name="source" value="direct"') !== false && strpos($form, 'name="product_id" value="41"') !== false,
        'Direct checkout lost the submitted selection identity.');
    foreach (array('subtotal', 'delivery', 'total') as $output) {
        check(strpos($form, 'data-quote-' . $output) !== false, 'Delivery quote is missing an amount display.');
    }
    check(!preg_match('~name="(?:total|subtotal|delivery_fee)"~', $form), 'Client amount preview became a submitted authoritative total.');
    check(strpos($form, 'Cairo &lt;test&gt;') !== false && strpos($form, '<noscript>') !== false, 'Fee option escaping or native-form fallback is missing.');
}, $passed, $failed);

runTest('Auction delivery confirmation previews its fixed subtotal without replacing the saved order totals', function (): void {
    $order = array('id' => 9, 'buyer_id' => 4, 'seller_id' => 8, 'purchase_type' => 'auction', 'status' => 'pending_payment',
        'subtotal' => '1300.25', 'delivery_fee' => '0.00', 'total' => '1300.25', 'address_confirmed' => 0,
        'payment_deadline_at' => '2026-12-31 00:00:00', 'items' => array(), 'attempts' => array(), 'shipment' => null,
        'can_pay' => true, 'review' => null, 'case' => null);
    $html = webRegressionRender('marketplace/order', array('title' => 'Order #9', 'order' => $order,
        'authUser' => array('id' => 4, 'status' => 'active', 'roles' => array('buyer')), 'csrfToken' => 'quote-token',
        'profile' => array(), 'regions' => array(array('id' => 6, 'name' => 'Cairo', 'fee' => '45.10'))));
    $form = webRegressionFormsFor($html, '/order/address')[0];
    check(strpos($form, 'data-unit-price="1300.25"') !== false && strpos($form, 'data-quote-total') !== false,
        'Auction delivery quote does not use the immutable winning subtotal.');
    check(strpos($form, 'data-quote-quantity') === false && strpos($html, 'src="/assets/js/checkout.js"') !== false,
        'Auction quote incorrectly permits quantity changes or omits its script.');
    check(strpos($html, 'EGP 1300.25 + delivery fee to be confirmed') !== false && !preg_match('~name="(?:total|subtotal|delivery_fee)"~', $form),
        'Auction amount preview replaced the order snapshot or submitted a client-calculated amount.');
}, $passed, $failed);

runTest('Production default views omit payment, checkout and bidding controls despite injected flags', function (): void {
    $saved = array(); foreach (array('APP_ENV','APP_DEBUG','APP_KEY') as $name) { $saved[$name] = getenv($name); }
    try {
        putenv('APP_ENV=production'); putenv('APP_DEBUG=false'); putenv('APP_KEY=' . str_repeat('c', 64));
        $views = webRegressionViews();
        $order = array('id' => 9, 'buyer_id' => 4, 'seller_id' => 8, 'purchase_type' => 'fixed', 'status' => 'pending_payment',
            'subtotal' => '100.00', 'delivery_fee' => '25.00', 'total' => '125.00', 'address_confirmed' => 1,
            'recipient_name' => 'Test Buyer', 'phone' => '01000000000', 'address_snapshot' => 'Synthetic address', 'region_name' => 'Test',
            'payment_deadline_at' => '2026-12-31 00:00:00', 'items' => array(), 'shipment' => null, 'can_pay' => true,
            'review' => null, 'case' => null, 'attempts' => array(array('id' => 12, 'status' => 'issued', 'amount' => '125.00', 'idempotency_key' => str_repeat('d', 64))));
        $context = array('authUser' => array('id' => 4, 'roles' => array('buyer')), 'csrfToken' => 'test-token',
            'paymentsAvailable' => true, 'paymentUnavailableMessage' => 'Injected enabled flag');
        $html = webRegressionRender('marketplace/order', array_merge($context, array('order' => $order)), $views);
        check(count(webRegressionFormsFor($html, '/order/pay')) === 0 && count(webRegressionFormsFor($html, '/order/attempt')) === 0,
            'Production order exposed simulated payment or retry forms.');
        check(strpos($html, str_repeat('d', 64)) === false && strpos($html, 'Online payments, checkout and bidding are currently unavailable.') !== false,
            'Production exposed an issued payment key or accepted injected availability text.');
        $checkout = webRegressionRender('marketplace/checkout', $context, $views);
        check(count(webRegressionFormsFor($checkout, '/checkout')) === 0 && strpos($checkout, 'Online payments unavailable') !== false,
            'Production checkout displayed a stock-reservation form.');
        $auction = array('id' => 7, 'product_id' => 41, 'seller_id' => 8, 'title' => 'Test auction', 'description' => 'Description',
            'current_price' => '100.00', 'minimum_increment' => '5.00', 'status' => 'active', 'starts_at' => '2020-01-01 00:00:00',
            'ends_at' => '2099-01-01 00:00:00', 'delivery_option' => 'delivery', 'accepts_bids' => true);
        $html = webRegressionRender('auction/show', array_merge($context, array('auction' => $auction,
            'bids' => array(), 'bidActivity' => array('bid_count' => 0, 'recent_bids' => array()))), $views);
        check(count(webRegressionFormsFor($html, '/auction/bid')) === 0 && strpos($html, 'Online payments, checkout and bidding are currently unavailable.') !== false,
            'Production active auction exposed a bid form.');
        $html = webRegressionRender('catalog/show', array_merge($context, array('product' => webRegressionProduct())), $views);
        check(strpos($html, '>Buy this item</a>') === false && count(webRegressionFormsFor($html, '/cart/add')) === 0,
            'Production product offered an unavailable purchase.');
    } finally {
        foreach ($saved as $name=>$value) { putenv($value === false ? $name : $name . '=' . $value); }
    }
}, $passed, $failed);

runTest('Sold-out fixed listings can be edited without offering a buyer a purchase action', function (): void {
    $product = webRegressionProduct(array('stock_on_hand' => 0));
    $html = webRegressionRender('catalog/form', array(
        'title' => 'Edit listing', 'authUser' => array('id' => 8, 'roles' => array('seller')),
        'csrfToken' => 'edit-token', 'categories' => array(), 'product' => $product,
        'editing' => true, 'uploadsEnabled' => false,
    ));
    $form = webRegressionFormsFor($html, '/products/update')[0];
    preg_match('~<input\b[^>]*\bid="stock_on_hand"[^>]*>~', $form, $quantity);
    check(isset($quantity[0]) && strpos($quantity[0], 'min="0"') !== false && strpos($quantity[0], 'value="0"') !== false,
        'The edit form forces an out-of-stock seller to restock.');
    $html = webRegressionRender('catalog/show', array(
        'title' => 'Sold-out listing', 'authUser' => array('id' => 4, 'roles' => array('buyer')),
        'csrfToken' => 'buyer-token', 'product' => $product,
    ));
    check(strpos($html, 'Currently sold out') !== false && strpos($html, 'href="/checkout?id=41"') === false,
        'A sold-out listing offered direct checkout.');
    check(count(webRegressionFormsFor($html, '/cart/add')) === 0, 'A sold-out listing offered adding stock to a basket.');
}, $passed, $failed);

runTest('Seller review navigation stops at the final full page', function (): void {
    $data = array(
        'title' => 'Seller', 'authUser' => null, 'csrfToken' => null, 'pageNumber' => 999,
        'seller' => array(
            'id' => 8, 'display_name' => 'Seller <test>', 'summary' => array('review_count' => 60, 'average_rating' => '4.0'),
            'reviews' => array_fill(0, 30, array('rating' => 4, 'body' => 'Review <test>')),
            'review_page' => 2, 'review_page_count' => 2, 'listings' => array('items' => array()),
        ),
    );
    $html = webRegressionRender('marketplace/seller', $data);
    preg_match('~<nav\b[^>]*aria-label="Review pages"[^>]*>(.*?)</nav>~s', $html, $pages);
    check(isset($pages[1]) && strpos($pages[1], 'href="/seller-profile?id=8&amp;page=1"') !== false,
        'Review navigation used the unbounded request page instead of the actual page.');
    check(strpos($pages[1], '>Next</a>') === false && strpos($pages[1], 'Page 2 of 2') !== false,
        'A full final review page linked to an empty next page.');
    check(strpos($html, 'Review &lt;test&gt;') !== false, 'Review content was not escaped.');
    $data['seller']['summary']['review_count'] = 30;
    $data['seller']['review_page'] = 1;
    $data['seller']['review_page_count'] = 1;
    check(strpos(webRegressionRender('marketplace/seller', $data), 'aria-label="Review pages"') === false,
        'A single full review page offered unnecessary navigation.');
}, $passed, $failed);

runTest('Basket checkout retains every line and blocks unavailable stock without client totals', function (): void {
    $data = array(
        'title' => 'Checkout', 'authUser' => array('id' => 4, 'roles' => array('buyer')), 'csrfToken' => 'basket-token',
        'checkoutSource' => 'cart', 'checkoutProductId' => null, 'profile' => array(),
        'regions' => array(array('id' => 6, 'name' => 'Cairo', 'fee' => '45.10')),
        'cart' => array('subtotal' => '2500.15', 'errors' => array(), 'items' => array(
            array('id' => 41, 'title' => 'First item', 'price' => '1200.05', 'quantity' => '2',
                'available_quantity' => 3, 'available' => true, 'eligible' => true, 'line_total' => '2400.10'),
            array('id' => 42, 'title' => 'Second item', 'price' => '100.05', 'quantity' => '1',
                'available_quantity' => 1, 'available' => true, 'eligible' => true, 'line_total' => '100.05'),
        )),
    );
    $form = webRegressionFormsFor(webRegressionRender('marketplace/checkout', $data), '/checkout')[0];
    check(strpos($form, 'name="source" value="cart"') !== false && strpos($form, 'name="product_id"') === false,
        'Basket checkout was converted into a direct single-item purchase.');
    foreach (array(41 => '2', 42 => '1') as $id => $quantity) {
        preg_match('~<input\b[^>]*name="quantities\[' . $id . '\]"[^>]*>~', $form, $input);
        check(isset($input[0]) && strpos($input[0], 'value="' . $quantity . '"') !== false, 'Basket quantity was lost for item ' . $id . '.');
    }
    check(!preg_match('~name="(?:total|subtotal|delivery_fee)"~', $form), 'Basket checkout submits a client-computed total.');
    $data['cart']['items'][1]['available_quantity'] = 0;
    $form = webRegressionFormsFor(webRegressionRender('marketplace/checkout', $data), '/checkout')[0];
    check(preg_match('~<button\b[^>]*type="submit"[^>]*\bdisabled\b~', $form) === 1,
        'An unavailable basket line left checkout enabled.');
}, $passed, $failed);
