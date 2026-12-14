<?php
declare(strict_types=1);

use BidSquare\Repositories\MarketplaceRepository as Store;

// Runs only inside the guarded loopback marketplace harness, against its own records.
if (PHP_SAPI !== 'cli' || !isset($administrator, $marker, $jsonHeaders, $ids['admin'])) { exit(2); }

$stage = 'administrator account creation';
httpCheck(str_contains($accountsPage['body'], 'href="/admin/users/create"')
    && $buyer->request('/admin/users/create')['status'] === 403
    && $seller->request('/admin/products/create')['status'] === 403,
    'Only administrators can open user and administrator listing creation');
$createUser = httpForm($administrator->request('/admin/users/create')['body'], '/admin/users/create');
$viewerEmail = $marker . '_viewer@example.invalid';
$createUser = array_merge($createUser, ['email'=>$viewerEmail,'password'=>$password,
    'password_confirmation'=>$password, 'access'=>'viewer']);
$bad = $administrator->request('/admin/users/create', array_merge($createUser, ['access'=>'admin']));
httpCheck($bad['status'] === 422 && !str_contains($bad['body'], $password),
    'Account creation refuses privileged roles and never redisplays the password');
$createdUser = $administrator->request('/admin/users/create', $createUser);
$viewerId = (int)(Store::one($pdo, 'SELECT id FROM users WHERE email_normalized=?', [$viewerEmail])['id'] ?? 0);
httpCheck($createdUser['status'] === 303 && $createdUser['location'] === '/admin/manage?section=users'
    && $viewerId > 0 && Store::one($pdo, 'SELECT role_id FROM user_roles WHERE user_id=?', [$viewerId]) === null,
    'Administrator creates an active view-only account with no membership grants');
httpCheck($administrator->request('/admin/users/create', $createUser)['status'] === 422,
    'Duplicate email is explained on the administrator form');
$found = $administrator->request('/admin/manage?section=users&q=' . rawurlencode($viewerEmail));
httpCheck($found['status'] === 200 && str_contains($found['body'], 'href="/admin/users/edit?id=' . $viewerId . '"')
    && str_contains($found['body'], 'User (view only)') && !str_contains($found['body'], $emails['seller']),
    'User search returns the matching account and its management action');

$stage = 'view-only browsing and account updates';
$viewer = new AcceptanceClient($base);
httpCheck(httpLogin($viewer, $viewerEmail, $password)['status'] === 303
    && str_contains($viewer->request('/account')['body'], 'view-only access'), 'View-only account signs in and sees its access level');
$viewCsrf = httpCsrf($viewer);
$detail = $viewer->request('/product?id=' . $product);
httpCheck($detail['status'] === 200 && str_contains($detail['body'], $marker)
    && !str_contains($detail['body'], 'action="/cart/add"') && !str_contains($detail['body'], 'action="/watchlist"')
    && !str_contains($detail['body'], 'href="/checkout'), 'Viewer can read listing details without purchase actions');
foreach (['/cart','/dashboard','/admin/manage','/seller/products','/watchlist','/checkout?id=' . $product] as $path) {
    httpCheck($viewer->request($path)['status'] === 403, 'View-only account cannot open ' . strtok($path, '?'));
}
foreach (['/cart/add','/watchlist','/products/create','/admin/users/create','/admin/products/archive','/auction/bid'] as $path) {
    httpCheck($viewer->request($path, ['_csrf'=>$viewCsrf, 'id'=>(string)$product, 'product_id'=>(string)$product])['status'] === 403,
        'View-only role check on ' . $path);
}
$editUrl = '/admin/users/edit?id=' . $viewerId;
$editPage = $administrator->request($editUrl)['body'];
$updateEmail = httpForm($editPage, '/admin/users/update', $viewerId);
$newEmail = $marker . '_updated@example.invalid';
$updateEmail['email'] = $newEmail;
httpCheck($administrator->request('/admin/users/update', $updateEmail)['status'] === 303
    && $viewer->request('/account')['status'] === 302 && httpLogin($viewer, $newEmail, $password)['status'] === 303,
    'Email update invalidates the previous session and enables login with the new address');
$roleForm = httpForm($editPage, '/admin/roles');
$roleForm['role'] = 'buyer';
$deniedRole = $administrator->request('/admin/roles', $roleForm);
httpCheck($deniedRole['status'] === 403 && str_contains($deniedRole['body'], 'Access denied')
    && str_contains($deniedRole['body'], 'Your account')
    && Store::one($pdo, 'SELECT role_id FROM user_roles WHERE user_id=?', [$viewerId]) === null,
    'A role change requires a specific grant or revoke operation and renders an authenticated 403 page');
$missingUser = $administrator->request('/admin/users/edit?id=999999999');
httpCheck($missingUser['status'] === 404 && str_contains($missingUser['body'], 'Your account'),
    'Missing administrator user edit returns 404 with signed-in navigation');
$catPage = $administrator->request('/admin/categories');
$catForm = httpForm($catPage['body'], '/admin/categories/create');
$catBad = $administrator->request('/admin/categories/create', array_merge($catForm, [
    'name' => 'Invalid Cat ' . $marker, 'slug' => 'INVALID SLUG!', 'description' => 'Kept cat desc',
]));
httpCheck($catBad['status'] === 422 && str_contains($catBad['body'], 'role="alert"')
    && str_contains($catBad['body'], 'Invalid Cat ' . $marker) && str_contains($catBad['body'], 'Kept cat desc'),
    'Invalid category creation returns styled 422 page and keeps submitted values');
httpCheck($administrator->request('/admin/roles', $roleForm + ['operation'=>'grant'])['status'] === 303
    && $viewer->request('/account')['status'] === 302 && httpLogin($viewer, $newEmail, $password)['status'] === 303
    && $viewer->request('/watchlist')['status'] === 200, 'Buyer grant requires sign-in before shopping tools become available');
httpCheck($administrator->request('/admin/roles', $roleForm + ['operation'=>'revoke'])['status'] === 303
    && $viewer->request('/account')['status'] === 302 && Store::one($pdo, 'SELECT role_id FROM user_roles WHERE user_id=?', [$viewerId]) === null,
    'Revoking the last buyer grant returns the account to view-only access');
$status = httpForm($editPage, '/admin/account-status', $viewerId);
$status['status'] = 'deactivated';
httpCheck($administrator->request('/admin/account-status', $status)['status'] === 303
    && Store::one($pdo, 'SELECT status FROM users WHERE id=?', [$viewerId])['status'] === 'deactivated'
    && httpLogin($viewer, $newEmail, $password)['status'] === 422,
    'Deactivation blocks sign-in while retaining the user');
httpCheck((int)Store::one($pdo, 'SELECT COUNT(*) AS n FROM audit_logs WHERE actor_user_id=? AND entity_type="user" '
    . 'AND entity_id=? AND action IN ("account.created","account.email_changed","account.status_changed")', [$ids['admin'], $viewerId])['n'] === 3,
    'Account creation, update and deactivation each preserve an administrator audit event');

$stage = 'administrator product creation and moderation';
$add = httpForm($administrator->request('/admin/products/create?seller_id=' . $ids['seller'])['body'], '/admin/products/create');
httpCheck($add['seller_id'] === (string)$ids['seller'], 'Seller selection from Users is preserved in the new listing form');
$add = array_merge($add, ['title'=>'Management ' . $marker, 'category_id'=>(string)$category, 'purchase_type'=>'fixed',
    'price'=>'350.25', 'condition_label'=>'New', 'stock_on_hand'=>'2', 'delivery_option'=>'delivery',
    'description'=>'A marked administration listing for this HTTP test.']);
httpCheck($administrator->request('/admin/products/create', array_merge($add, ['seller_id'=>(string)$ids['buyer']]))['status'] === 422,
    'Administrator listing creation requires an active seller');
$created = $administrator->request('/admin/products/create', $add);
httpCheck($created['status'] === 303 && preg_match('~\A/admin/products/edit\?id=([1-9][0-9]*)\z~', $created['location'], $match) === 1,
    'Administrator listing creation redirects to the image and review page');
$managed = (int)$match[1];
$extraProducts[] = $managed;
$stored = Store::one($pdo, 'SELECT seller_id,status FROM products WHERE id=?', [$managed]);
httpCheck($stored['status'] === 'pending_review' && (int)$stored['seller_id'] === $ids['seller']
    && $anonymous->request('/product?id=' . $managed)['status'] === 404,
    'A fixed listing belongs to the selected seller and stays private until approved');
$managedPage = $administrator->request($created['location']);
$edit = httpForm($managedPage['body'], '/admin/products/update');
httpCheck(str_contains($managedPage['body'], 'Image changes are disabled') && !str_contains($managedPage['body'], '/images/add')
    && $administrator->request('/admin/products/images/add', ['_csrf'=>$edit['_csrf'],'product_id'=>(string)$managed])['status'] === 422,
    'Unverified HTTP storage gate disables administrator uploads in the form and on the server');
$edit['title'] = 'Edited management ' . $marker;
$edit['price'] = '350.50';
$updated = $administrator->request('/admin/products/update', $edit);
httpCheck($updated['status'] === 303 && $updated['location'] === '/admin/manage?section=products'
    && Store::one($pdo, 'SELECT price FROM products WHERE id=?', [$managed])['price'] === '350.50',
    'Administrator edits persist the exact EGP value');
$queue = $administrator->request('/admin/products');
$badReview = $administrator->request('/admin/products/review', [
    '_csrf' => $edit['_csrf'], 'product_id' => (string)$managed, 'decision' => 'reject', 'note' => 'no',
]);
httpCheck($badReview['status'] === 422 && str_contains($badReview['body'], 'role="alert"')
    && str_contains($badReview['body'], '>no</textarea>'),
    'Invalid moderation rejection returns styled 422 page and preserves the rejection note');
httpCheck(str_contains($queue['body'], 'id="listing-' . $managed . '"') && str_contains($queue['body'], $edit['title'])
    && $administrator->request('/admin/products/review', ['_csrf'=>$edit['_csrf'], 'product_id'=>(string)$managed, 'decision'=>'approve'])['status'] === 303,
    'The moderation page exposes the edited listing for review');
$stage = 'AJAX category search and administrator archive';
$searchPath = '/products/ajax-search?slug=' . $marker . '&q=' . rawurlencode($edit['title']);
$ajax = $buyer->request($searchPath, null, $jsonHeaders);
$found = json_decode($ajax['body'], true);
httpCheck($ajax['status'] === 200 && $found['total'] === 1 && str_contains($found['html'], 'class="product-grid"')
    && str_contains($found['html'], '/product?id=' . $managed . '"') && str_contains($found['html'], 'action="/watchlist"')
    && str_contains($found['saved_filters_html'], 'name="category_id" value="' . $category . '"')
    && str_contains($found['saved_filters_html'], $edit['title']), 'AJAX result keeps the selected category, buyer actions and current saved filters');
$invalid = $buyer->request('/products/ajax-search?slug=' . $marker . '-unavailable', null, $jsonHeaders);
httpCheck($invalid['status'] === 422 && isset(json_decode($invalid['body'], true)['error']), 'Unavailable AJAX category returns an explanatory JSON error');
$inventory = $administrator->request('/admin/manage?section=products&q=' . rawurlencode($edit['title']));
httpCheck(str_contains($inventory['body'], 'data-listing-row="' . $managed . '"') && str_contains($inventory['body'], 'data-ajax-archive'),
    'Administrator product search finds the edited row and archive control');
$archive = httpForm($inventory['body'], '/admin/products/archive');
httpCheck($archive['product_id'] === (string)$managed
    && $administrator->request('/admin/products/archive', $archive, $jsonHeaders)['status'] === 422,
    'Administrator archive needs an explicit confirmation');
$archive['confirm_archive'] = '1';
$archived = $administrator->request('/admin/products/archive', $archive, $jsonHeaders);
$payload = json_decode($archived['body'], true);
httpCheck($archived['status'] === 200 && !empty($payload['archived']) && $payload['id'] === $managed
    && Store::one($pdo, 'SELECT status FROM products WHERE id=?', [$managed])['status'] === 'archived'
    && $anonymous->request('/product?id=' . $managed)['status'] === 404,
    'AJAX archive removes the listing from public view and retains its record');
$empty = json_decode($buyer->request($searchPath, null, $jsonHeaders)['body'], true);
httpCheck($empty['total'] === 0 && str_contains($empty['html'], 'No listings found'),
    'AJAX search replaces the last archived listing with an empty state');
httpCheck((int)Store::one($pdo, 'SELECT COUNT(*) AS n FROM audit_logs WHERE actor_user_id=? AND entity_type="product" '
    . 'AND entity_id=? AND action IN ("catalog.product_admin_created","catalog.product_admin_updated","catalog.product_admin_archived")',
    [$ids['admin'], $managed])['n'] === 3, 'Product creation, update and archive are attributed to the administrator');

$stage = 'administrator auction draft';
$auctionDraft = $administrator->request('/admin/products/create', array_merge($add, [
    'title'=>'Admin auction ' . $marker, 'purchase_type'=>'auction', 'price'=>'', 'stock_on_hand'=>'1']));
httpCheck($auctionDraft['status'] === 303 && preg_match('~\A/admin/products/edit\?id=([1-9][0-9]*)\z~', $auctionDraft['location'], $match) === 1,
    'Administrator may create an auction draft for a seller');
$draftId = (int)$match[1];
$extraProducts[] = $draftId;
$draftPage = $administrator->request($auctionDraft['location']);
httpCheck(Store::one($pdo, 'SELECT status FROM products WHERE id=?', [$draftId])['status'] === 'draft'
    && str_contains($draftPage['body'], 'The seller must set auction terms')
    && !str_contains($draftPage['body'], 'action="/admin/products/update"')
    && str_contains($seller->request('/products/edit?id=' . $draftId)['body'], '/auctions/setup?product_id=' . $draftId),
    'Auction scheduling stays with the owning seller before moderation');
$sellerArchive = $seller->request('/products/archive', ['_csrf'=>httpCsrf($seller),'product_id'=>(string)$draftId], $jsonHeaders);
httpCheck($sellerArchive['status'] === 200 && !empty(json_decode($sellerArchive['body'], true)['archived']),
    'Seller can archive their own draft through AJAX');
