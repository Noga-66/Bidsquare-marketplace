<?php
declare(strict_types=1);

// Included after web-regressions.php by run.php. No database or upload mutations.
runTest('Category descriptions accept Unicode schema limits and reject malformed optional fields', function (): void {
    $validate = new ReflectionMethod(\BidSquare\Services\CategoryService::class, 'validate');
    $validate->setAccessible(true);
    $input = array('name' => 'Category', 'slug' => 'category');
    // Decode an explicit Unicode escape so the fixture is independent of shell/file encodings.
    $input['description'] = str_repeat(json_decode('"\u0645"'), 500);
    $data = $validate->invoke(null, $input);
    check($data['description'] === $input['description'], 'A valid 500-character Arabic description was rejected or truncated.');
    foreach (array(
        array('description' => $input['description'] . 'x'),
        array('description' => "\xff"),
        array('description' => array('bad')),
        array('position' => array('1')),
        array('parent_id' => array('1')),
        array('parent_id' => null),
    ) as $invalid) {
        $rejected = false;
        try { $validate->invoke(null, array_merge($input, $invalid)); }
        catch (\BidSquare\Services\CatalogValidationException $error) { $rejected = true; }
        check($rejected, 'Malformed category data could reach a mutation or silently detach its parent.');
    }
}, $passed, $failed);

runTest('Malformed category toggles fail before any persistence access', function (): void {
    $controller = (new ReflectionClass(\BidSquare\Controllers\CatalogController::class))->newInstanceWithoutConstructor();
    foreach (array(null, array('1'), 'invalid', '') as $active) {
        $form = array('category_id' => '1');
        if ($active !== null) { $form['active'] = $active; }
        $request = new \BidSquare\Http\Request('POST', '/admin/categories/toggle', array(), $form);
        $response = $controller->toggleCategory($request);
        check($response->status() === 422, 'Malformed category status reached the mutation service.');
    }
}, $passed, $failed);

runTest('Listing attributes reject malformed edits and count Unicode without mbstring', function (): void {
    $name = str_repeat(json_decode('"\u0645"'), 80);
    check(\BidSquare\Support\ProductAttributes::validatedValue('designer', $name) === $name,
        'Valid Unicode designer text was rejected.');
    foreach (array($name . 'x', "\xff") as $invalid) {
        $rejected = false;
        try { \BidSquare\Support\ProductAttributes::validatedValue('designer', $invalid); }
        catch (\BidSquare\Services\CatalogValidationException $error) { $rejected = true; }
        check($rejected, 'Oversized or invalid UTF-8 designer text was accepted.');
    }
    foreach (array_keys(\BidSquare\Support\ProductAttributes::labels()) as $attribute) {
        $rejected = false;
        try { \BidSquare\Support\ProductAttributes::fromInput(array('attr_' . $attribute => array('bad'))); }
        catch (\BidSquare\Services\CatalogValidationException $error) { $rejected = true; }
        check($rejected, 'An array attribute silently cleared the existing value.');
    }
    $validate = new ReflectionMethod(\BidSquare\Services\ProductListingService::class, 'validateListing');
    $validate->setAccessible(true);
    $rejected = false;
    try {
        $validate->invoke(null, array('title' => 'Valid item', 'description' => 'A sufficiently detailed item.',
            'condition_label' => 'New', 'category_id' => '1', 'purchase_type' => 'auction', 'price' => '',
            'stock_on_hand' => '1', 'delivery_option' => array('pickup')), null);
    } catch (\BidSquare\Services\CatalogValidationException $error) {
        $rejected = $error->field() === 'delivery_option';
    }
    check($rejected, 'A malformed delivery option was silently replaced by delivery.');
}, $passed, $failed);

runTest('Category management form matches character limits in validation and schema', function (): void {
    $html = webRegressionRender('catalog/categories', array('title' => 'Categories', 'authUser' => array('id' => 1, 'roles' => array('admin')),
        'csrfToken' => 'category-token', 'categories' => array(array('id' => 1, 'parent_id' => null,
            'name' => 'Category', 'slug' => 'category', 'description' => null, 'position' => 0, 'is_active' => 1, 'product_count' => 0))));
    preg_match_all('~<input\b[^>]*name="(name|description)"[^>]*>~', $html, $fields, PREG_SET_ORDER);
    check(count($fields) === 4, 'Create/update category text fields were not rendered.');
    foreach ($fields as $field) {
        check(strpos($field[0], 'maxlength="' . ($field[1] === 'name' ? 120 : 500) . '"') !== false,
            'Category form permits a value longer than its server/schema limit.');
    }
}, $passed, $failed);

runTest('Administrator listing edits preserve seller ownership and return changes to review', function (): void {
    $product = array(
        'id' => 28, 'seller_id' => 12, 'seller_email' => 'seller@example.invalid', 'title' => 'Marked fixture listing',
        'description' => 'This fixture has enough descriptive text for the editor.', 'condition_label' => 'Good',
        'purchase_type' => 'fixed', 'status' => 'approved', 'price' => '125.00', 'stock_on_hand' => 3,
        'reserved_quantity' => 0, 'category_id' => 4, 'delivery_option' => 'delivery', 'auction_locked' => false,
        'moderation_note' => null, 'images' => array(), 'attributes' => array(),
    );
    $html = webRegressionRender('catalog/form', array(
        'title' => 'Administrator edit', 'authUser' => array('id' => 1, 'roles' => array('admin')),
        'csrfToken' => 'admin-edit-token', 'categories' => array(array('id' => 4, 'parent_id' => null, 'name' => 'Fixture category',
            'slug' => 'fixture-category', 'description' => null, 'position' => 0, 'is_active' => 1, 'product_count' => 1)),
        'product' => $product, 'error' => null, 'editing' => true, 'adminEditing' => true, 'uploadsEnabled' => false,
    ));
    check(strpos($html, 'action="/admin/products/update"') !== false
        && strpos($html, 'Seller #12 · seller@example.invalid') !== false
        && strpos($html, 'Saving sends this listing back to review.') !== false,
        'Administrator editor does not lose the listing owner or review requirement.');
    check(strpos($html, '/products/images/add') === false && strpos($html, 'action="/products/archive"') === false,
        'Administrator editor does not expose seller-only image or archive controls.');
    $product['reserved_quantity'] = 1;
    $locked = webRegressionRender('catalog/form', array(
        'title' => 'Administrator edit', 'authUser' => array('id' => 1, 'roles' => array('admin')),
        'csrfToken' => 'admin-edit-token', 'categories' => array(array('id' => 4, 'parent_id' => null, 'name' => 'Fixture category',
            'slug' => 'fixture-category', 'description' => null, 'position' => 0, 'is_active' => 1, 'product_count' => 1)),
        'product' => $product, 'error' => null, 'editing' => true, 'adminEditing' => true, 'uploadsEnabled' => false,
    ));
    check(strpos($locked, 'reserved stock') !== false && strpos($locked, 'name="title"') === false,
        'Reserved listings render a read-only administrator notice instead of editable fields.');
}, $passed, $failed);

runTest('View-only accounts can browse without basket, bid, favourite or saved-search controls', function (): void {
    $user = ['id'=>77,'status'=>'active','roles'=>[]];
    $data = webRegressionCatalogData($user);
    $data['result']['items'][] = webRegressionProduct(['id'=>42,'purchase_type'=>'auction','auction_id'=>90,
        'auction_accepts_bids'=>true,'auction_current_price'=>'10.00']);
    $pages = [webRegressionRender('catalog/index', $data),
        webRegressionRender('catalog/show', ['product'=>webRegressionProduct(),'authUser'=>$user,'csrfToken'=>'fixture'])];
    foreach ($pages as $html) {
        check(str_contains($html, 'action="/logout"') && !str_contains($html, 'href="/dashboard"')
            && !str_contains($html, 'href="/cart"') && !str_contains($html, 'href="/register"')
            && !str_contains($html, 'action="/watchlist"') && !str_contains($html, 'action="/searches"')
            && !str_contains($html, 'href="/checkout') && !str_contains($html, 'action="/cart/add"')
            && !str_contains($html, '>Place bid<'), 'Browse-only account was offered a restricted action.');
    }
}, $passed, $failed);

runTest('Administrator photo controls respect verified storage, stock, auction locks and the image limit', function (): void {
    $data = ['title'=>'Edit listing', 'adminEditing'=>true, 'editing'=>true, 'error'=>null, 'categories'=>[],
        'authUser'=>['id'=>1,'roles'=>['admin']], 'csrfToken'=>'fixture', 'uploadsEnabled'=>true,
        'product'=>webRegressionProduct(['seller_email'=>'owner@example.invalid','status'=>'pending_review',
            'images'=>[['id'=>12,'position'=>1,'width'=>600,'height'=>450]]])];
    $html = webRegressionRender('catalog/form', $data);
    $add = webRegressionFormsFor($html, '/admin/products/images/add');
    check(count($add) === 1 && str_contains($add[0], 'enctype="multipart/form-data"')
        && str_contains($add[0], 'name="image" type="file"') && str_contains($add[0], 'name="_csrf"')
        && str_contains($html, '/admin/products/images/preview?id=12')
        && count(webRegressionFormsFor($html, '/admin/products/images/remove')) === 1,
        'Admin image forms or private previews are missing.');
    foreach (['reserved_quantity'=>1, 'auction_locked'=>true, 'status'=>'archived'] as $key=>$value) {
        $locked = $data;
        $locked['product'][$key] = $value;
        check(!str_contains(webRegressionRender('catalog/form', $locked), '/images/'), 'Locked listing offered photo changes.');
    }
    $data['uploadsEnabled'] = false;
    $html = webRegressionRender('catalog/form', $data);
    check(!str_contains($html, '/images/') && str_contains($html, 'Image changes are disabled'), 'Unverified storage offered photo changes.');
    $data['uploadsEnabled'] = true;
    $data['product']['images'] = array_fill(0, 5, $data['product']['images'][0]);
    $html = webRegressionRender('catalog/form', $data);
    check(!webRegressionFormsFor($html, '/admin/products/images/add') && count(webRegressionFormsFor($html, '/admin/products/images/remove')) === 5,
        'A listing with five photos must allow removal but no further uploads.');
}, $passed, $failed);

runTest('Administrator product table only offers soft archive for unlocked listings', function (): void {
    $records = array(
        array('id' => 28, 'title' => 'Open listing', 'seller_id' => 12, 'seller_email' => 'seller@example.invalid',
            'category_name' => 'Fixture', 'purchase_type' => 'fixed', 'status' => 'approved', 'price' => '125.00',
            'stock_on_hand' => 3, 'reserved_quantity' => 0, 'updated_at' => '2026-12-13 12:00:00', 'auction_locked' => 0),
        array('id' => 29, 'title' => 'Reserved listing', 'seller_id' => 12, 'seller_email' => 'seller@example.invalid',
            'category_name' => 'Fixture', 'purchase_type' => 'fixed', 'status' => 'approved', 'price' => '125.00',
            'stock_on_hand' => 3, 'reserved_quantity' => 1, 'updated_at' => '2026-12-13 12:00:00', 'auction_locked' => 0),
    );
    $html = webRegressionRender('marketplace/admin', array(
        'title' => 'Administration: Products', 'authUser' => array('id' => 1, 'roles' => array('admin')),
        'csrfToken' => 'admin-token', 'pageNumber' => 1, 'hasNextPage' => false, 'records' => $records, 'section' => 'products',
    ));
    check(substr_count($html, 'action="/admin/products/archive"') === 1
        && substr_count($html, 'href="/admin/products/edit?id=') === 2,
        'Admin table provides edit links for all rows but archive only for listings without reservations.');
    check(strpos($html, 'name="_csrf" value="admin-token"') !== false
        && strpos($html, 'name="product_id" value="28"') !== false
        && strpos($html, 'name="confirm_archive" value="1"') !== false
        && strpos($html, 'name="product_id" value="29"') === false,
        'Soft-archive control requires confirmation and submits CSRF only for the eligible listing ID.');
}, $passed, $failed);

runTest('Auction bid-history navigation stops at a full final page', function (): void {
    $data = array('title' => 'Auction', 'authUser' => null, 'csrfToken' => null, 'pageNumber' => 2,
        'auction' => array('id' => 7, 'product_id' => 41, 'seller_id' => 8, 'title' => 'Auction item', 'description' => 'Item description',
            'current_price' => '1300.00', 'minimum_increment' => '50.00', 'status' => 'active',
            'starts_at' => '2026-12-01 00:00:00', 'ends_at' => '2026-12-31 00:00:00', 'delivery_option' => 'delivery', 'accepts_bids' => true),
        'bidActivity' => array('bid_count' => 200, 'recent_bids' => array()),
        'bids' => array_fill(0, 100, array('amount' => '1300.00', 'created_at' => '2026-12-12 10:00:00')));
    foreach (array(200 => false, 201 => true) as $total => $hasNext) {
        $data['bidActivity']['bid_count'] = $total;
        $html = webRegressionRender('auction/show', $data);
        preg_match('~<nav\b[^>]*aria-label="Bid history pages"[^>]*>(.*?)</nav>~s', $html, $navigation);
        check(isset($navigation[1]), 'Bid-history navigation is missing.');
        check((strpos($navigation[1], '>Next</a>') !== false) === $hasNext,
            'Bid-history navigation offered an empty page or omitted existing bids.');
    }
}, $passed, $failed);

runTest('Catalog validation errors are marked for dismissal after a successful AJAX search', function (): void {
    $data = webRegressionCatalogData(null);
    $data['error'] = 'Minimum price cannot exceed maximum price.';
    $html = webRegressionRender('catalog/index', $data);
    check(strpos($html, 'data-catalog-error') !== false
        && strpos($html, 'Minimum price cannot exceed maximum price.') !== false,
        'The server-rendered catalog validation error cannot be identified for clearing after recovery.');
}, $passed, $failed);

runTest('Missing image previews cannot be cached across users or permission changes', function (): void {
    $controller = (new ReflectionClass(\BidSquare\Controllers\CatalogController::class))->newInstanceWithoutConstructor();
    $responseMethod = new ReflectionMethod($controller, 'imageResponse');
    $responseMethod->setAccessible(true);
    foreach (array(false, true) as $public) {
        $response = $responseMethod->invoke($controller, null, $public);
        check($response->status() === 404 && $response->headers()['Cache-Control'] === 'no-store',
            'A missing image response can be cached without rechecking access.');
    }
}, $passed, $failed);

runTest('Apache production config permits bounded admin uploads and core services inherit deadlock retries', function (): void {
    $apache = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'apache' . DIRECTORY_SEPARATOR . 'bidsquare-production.conf.example');
    check(is_string($apache) && strpos($apache, '(?:/admin)?/products/images/add') !== false,
        'Production Apache template omits the administrator image upload endpoint.');
    foreach (array(
        \BidSquare\Services\ProductListingService::class,
        \BidSquare\Services\CategoryService::class,
        \BidSquare\Services\RoleAssignmentService::class,
    ) as $serviceClass) {
        check(is_subclass_of($serviceClass, \BidSquare\Services\TransactionalService::class),
            $serviceClass . ' must inherit TransactionalService deadlock retries.');
    }
}, $passed, $failed);

runTest('404 and 403 error responses preserve signed-in navigation and styled layouts', function (): void {
    $views = new \BidSquare\Views\View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views');
    $sessions = new \BidSquare\Services\SessionManager(\BidSquare\Database\Database::getInstance());
    $authAttr = array('auth_user' => array('id' => 9, 'email' => 'user@example.invalid', 'status' => 'active', 'roles' => array('admin')));
    $roles = new \BidSquare\Services\RoleAssignmentService(\BidSquare\Database\Database::getInstance());
    $roleController = new \BidSquare\Controllers\RoleController($roles, $sessions, $views);
    $deniedHtml = $roleController->assign(new \BidSquare\Http\Request('POST', '/admin/roles', array(), array(), array(), '', $authAttr));
    check($deniedHtml->status() === 403 && $deniedHtml->headers()['Cache-Control'] === 'no-store'
        && strpos($deniedHtml->body(), 'Access denied') !== false
        && strpos($deniedHtml->body(), 'Your account') !== false,
        'Role denial did not render a styled authenticated 403 page.');
    $deniedJson = $roleController->assign(new \BidSquare\Http\Request('POST', '/admin/roles', array(), array(), array('Accept' => 'application/json'), '', $authAttr));
    check($deniedJson->status() === 403 && json_decode($deniedJson->body(), true)['error'] === 'Role assignment was denied.',
        'JSON role denial did not return structured 403 JSON.');
    $catalogController = (new ReflectionClass(\BidSquare\Controllers\CatalogController::class))->newInstanceWithoutConstructor();
    $viewsProp = new ReflectionProperty(\BidSquare\Controllers\BaseController::class, 'views');
    $viewsProp->setAccessible(true);
    $viewsProp->setValue($catalogController, $views);
    $sessionsProp = new ReflectionProperty(\BidSquare\Controllers\CatalogController::class, 'sessions');
    $sessionsProp->setAccessible(true);
    $sessionsProp->setValue($catalogController, $sessions);
    $catalogNotFound = new ReflectionMethod($catalogController, 'notFound');
    $catalogNotFound->setAccessible(true);
    $notFoundResponse = $catalogNotFound->invoke($catalogController, new \BidSquare\Http\Request('GET', '/product', array(), array(), array(), '', $authAttr));
    check($notFoundResponse->status() === 404 && $notFoundResponse->headers()['Cache-Control'] === 'no-store'
        && strpos($notFoundResponse->body(), 'Your account') !== false,
        'Catalog 404 response lost authenticated header context.');
}, $passed, $failed);

runTest('Validation-recoverable moderation, category, order, dispute, and bid views keep input', function (): void {
    $mod = webRegressionRender('catalog/moderation', array(
        'title' => 'Listing review', 'authUser' => array('id' => 1, 'roles' => array('admin')), 'csrfToken' => 't',
        'notice' => null, 'error' => 'A rejection note is required.', 'errorProductId' => 55, 'oldNote' => 'bad',
        'products' => array(array('id' => 55, 'seller_id' => 7, 'title' => 'Item', 'description' => 'Description text.',
            'condition_label' => 'New', 'purchase_type' => 'fixed', 'price' => '100.00', 'stock_on_hand' => 1,
            'delivery_option' => 'delivery', 'submitted_at' => null, 'category_name' => 'Art', 'auction_id' => null,
            'images' => array(), 'attributes' => array())),
    ));
    check(strpos($mod, 'role="alert"') !== false && strpos($mod, '>bad</textarea>') !== false,
        'Moderation view did not preserve the rejection note on validation error.');
    $cats = webRegressionRender('catalog/categories', array(
        'title' => 'Category management', 'authUser' => array('id' => 1, 'roles' => array('admin')), 'csrfToken' => 't',
        'error' => 'That category slug is already in use.',
        'oldCreate' => array('name' => 'New Cat', 'slug' => 'existing-slug', 'description' => 'Keep me'),
        'categories' => array(),
    ));
    check(strpos($cats, 'role="alert"') !== false && strpos($cats, 'value="New Cat"') !== false && strpos($cats, 'value="Keep me"') !== false,
        'Category management view did not preserve create inputs on validation error.');
    $bid = webRegressionRender('auction/show', array(
        'title' => 'Item | Auction | BidSquare', 'authUser' => array('id' => 2, 'roles' => array('buyer')), 'csrfToken' => 't',
        'pageNumber' => 1, 'error' => 'Bid too low.', 'oldAmount' => '55.50',
        'auction' => array('id' => 7, 'product_id' => 41, 'seller_id' => 8, 'title' => 'Auction item', 'description' => 'Item description',
            'current_price' => '1300.00', 'minimum_increment' => '50.00', 'status' => 'active',
            'starts_at' => '2026-12-01 00:00:00', 'ends_at' => '2026-12-31 00:00:00', 'delivery_option' => 'delivery', 'accepts_bids' => true),
        'bidActivity' => array('bid_count' => 0, 'recent_bids' => array()), 'bids' => array(),
    ));
    check(strpos($bid, 'value="55.50"') !== false, 'Auction bid view lost the entered bid amount after validation error.');
}, $passed, $failed);
