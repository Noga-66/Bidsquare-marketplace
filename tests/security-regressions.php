<?php
declare(strict_types=1);

/** Explicit test-only authentication and catalog regression fixtures; never migrates or deletes history. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Repositories\UserRepository;
use BidSquare\Services\AuthenticationService;
use BidSquare\Services\AuctionService;
use BidSquare\Services\AuthValidationException;
use BidSquare\Services\AuthorizationException;
use BidSquare\Services\CatalogValidationException;
use BidSquare\Services\CommunityService;
use BidSquare\Services\DashboardService;
use BidSquare\Services\CategoryService;
use BidSquare\Services\LoginRateLimiter;
use BidSquare\Services\OrderService;
use BidSquare\Services\PasswordResetService;
use BidSquare\Services\ProductListingService;
use BidSquare\Services\RoleAssignmentService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

$passed = 0;
function securityCheck(bool $condition, string $label): void {
    global $passed;
    if (!$condition) { throw new RuntimeException('Assertion: ' . $label); }
    $passed++; echo 'PASS: ', $label, PHP_EOL;
}
function securityReject(callable $work, string $class, string $label): void {
    try { $work(); } catch (Throwable $error) {
        if ($error instanceof $class) { securityCheck(true, $label); return; }
        throw $error;
    }
    securityCheck(false, $label);
}
function securityToken(PDO $pdo, int $user, bool $expired = false): string {
    $token = bin2hex(random_bytes(32));
    $statement = $pdo->prepare('INSERT INTO password_reset_tokens (user_id,token_hash,expires_at,created_at) VALUES (?,?,'
        . ($expired ? 'DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND)' : 'DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE)') . ',UTC_TIMESTAMP())');
    $statement->bindValue(1, $user, PDO::PARAM_INT);
    $statement->bindValue(2, hash('sha256', $token, true), PDO::PARAM_LOB);
    $statement->execute();
    return $token;
}
if ($argv !== array($argv[0], '--allow-test-writes')) { fwrite(STDERR, "Explicit --allow-test-writes required.\n"); exit(2); }
$marker = 'sec_' . bin2hex(random_bytes(8)); $ids = array(); $category = null; $productsMade = array(); $exitCode = 1; $stage = 'preflight';
$revocationOrder = null; $revocationRegion = null;
try {
    Environment::load(dirname(__DIR__) . '/.env'); $config = AppConfig::fromEnvironment();
    if ($config->environment() !== 'test' || $config->databaseName() !== 'bidsquare_test'
        || !in_array($config->databaseHost(), array('127.0.0.1','localhost'), true)) { throw new RuntimeException('Test environment required.'); }
    $db = Database::getInstance($config, new Logger(dirname(__DIR__) . '/storage/logs')); $pdo = $db->connect();
    securityCheck($pdo->query('SELECT DATABASE()')->fetchColumn() === 'bidsquare_test', 'Dedicated existing test database selected');
    $expectedMigrations = array('001_phase3_authentication','002_marketplace_listings','003_phase5_auctions','004_phase6_orders',
        '005_phase8_community','006_auction_estimates','007_product_attributes','008_listing_delivery_options');
    securityCheck($pdo->query('SELECT migration_id FROM schema_migrations ORDER BY migration_id')->fetchAll(PDO::FETCH_COLUMN) === $expectedMigrations,
        'Exact eight required migration records remain present');
    // A per-run HMAC key isolates rate-limit tests from visitor/login buckets.
    $testKey = bin2hex(random_bytes(32)); $password = bin2hex(random_bytes(20));
    $auth = new AuthenticationService($db, new UserRepository($db), $testKey, 5, 900, 900);
    $stage = 'registration and role rules';
    foreach (array('buyer','seller','admin','locked') as $role) {
        $ids[$role] = $auth->register(strtoupper($marker . '_' . $role) . '@example.invalid', $password);
    }
    $buyerEmail = $marker . '_buyer@example.invalid';
    $buyer = Store::one($pdo, 'SELECT email,password_hash,auth_version FROM users WHERE id=?', array($ids['buyer']));
    securityCheck($buyer['email'] === $buyerEmail && $buyer['password_hash'] !== $password && password_verify($password, $buyer['password_hash']), 'Registration normalizes email and stores a verifiable password hash');
    securityReject(function() use($auth,$buyerEmail,$password): void {$auth->register(strtoupper($buyerEmail),$password);}, AuthValidationException::class, 'Case-insensitive duplicate registration is rejected');
    $buyerRoles = Store::all($pdo,'SELECT r.name FROM roles r INNER JOIN user_roles ur ON ur.role_id=r.id WHERE ur.user_id=?',array($ids['buyer']));
    securityCheck(array_column($buyerRoles,'name') === array('buyer'), 'Registration grants only buyer privileges');
    Store::statement($pdo,'INSERT INTO user_roles (user_id,role_id,created_at) SELECT ?,id,UTC_TIMESTAMP() FROM roles WHERE name="admin"',array($ids['admin']));
    $roles = new RoleAssignmentService($db); $roles->assign($ids['admin'],$ids['seller'],'seller');
    securityReject(function() use($roles,$ids): void {$roles->assign($ids['buyer'],$ids['buyer'],'admin');},AuthorizationException::class,'Buyer cannot grant administrator privileges');
    $roles->assign($ids['admin'],$ids['buyer'],'seller');
    $version=(int)Store::one($pdo,'SELECT auth_version FROM users WHERE id=?',array($ids['buyer']))['auth_version'];
    $roles->assign($ids['admin'],$ids['buyer'],'seller');
    securityCheck($version === (int)$buyer['auth_version']+1 && (int)Store::one($pdo,'SELECT auth_version FROM users WHERE id=?',array($ids['buyer']))['auth_version'] === $version,'Role grant invalidates prior sessions once; duplicate grant is idempotent');
    $roles->revoke($ids['admin'],$ids['buyer'],'seller');
    securityCheck((int)Store::one($pdo,'SELECT auth_version FROM users WHERE id=?',array($ids['buyer']))['auth_version'] === $version+1,'Role revocation increments session authorization version');
    $stage = 'login and reset';
    securityCheck((int)$auth->login($buyerEmail,$password,'192.0.2.41')['id'] === $ids['buyer'],'Valid persisted credentials sign in');
    for($i=0;$i<5;$i++) {
        try {$auth->login($marker.'_locked@example.invalid','incorrect-password','192.0.2.42'); securityCheck(false,'Wrong password rejected');}
        catch(AuthValidationException $error) {if($error->getMessage() !== AuthenticationService::GENERIC_LOGIN_ERROR){throw $error;}}
    }
    try {$auth->login($marker.'_locked@example.invalid',$password,'192.0.2.42'); securityCheck(false,'Blocked login rejected');}
    catch(AuthValidationException $error) {securityCheck($error->getMessage() === AuthenticationService::RATE_LIMIT_ERROR,'Repeated failed logins block subsequent attempts');}
    $resets = new PasswordResetService($db,new UserRepository($db),new LoginRateLimiter($db,$testKey,5,900,900),null,$config->appUrl(),true);
    $before=(int)Store::one($pdo,'SELECT COUNT(*) AS n FROM password_reset_tokens WHERE user_id=?',array($ids['buyer']))['n'];
    $resets->request($buyerEmail,'192.0.2.43');
    securityCheck(!$resets->deliveryAvailable() && (int)Store::one($pdo,'SELECT COUNT(*) AS n FROM password_reset_tokens WHERE user_id=?',array($ids['buyer']))['n'] === $before,'Disabled reset delivery creates no token');
    $expired = securityToken($pdo,$ids['buyer'],true); $newPassword=bin2hex(random_bytes(20));
    securityReject(function() use($resets,$expired,$newPassword): void {$resets->complete($expired,$newPassword);},AuthValidationException::class,'Expired reset token cannot change password');
    $token=securityToken($pdo,$ids['buyer']); $sibling=securityToken($pdo,$ids['buyer']);
    securityReject(function() use($resets,$token): void {$resets->complete($token,'short');},AuthValidationException::class,'Invalid replacement password leaves reset retry available');
    $beforeVersion=(int)Store::one($pdo,'SELECT auth_version FROM users WHERE id=?',array($ids['buyer']))['auth_version'];
    $resets->complete($token,$newPassword);
    $resetUser=Store::one($pdo,'SELECT password_hash,auth_version FROM users WHERE id=?',array($ids['buyer']));
    securityCheck(password_verify($newPassword,$resetUser['password_hash']) && !password_verify($password,$resetUser['password_hash']) && (int)$resetUser['auth_version']===$beforeVersion+1,'Reset changes password and invalidates old authorization versions');
    securityReject(function() use($resets,$token,$newPassword): void {$resets->complete($token,$newPassword);},AuthValidationException::class,'Consumed reset token is single use');
    securityReject(function() use($resets,$sibling,$newPassword): void {$resets->complete($sibling,$newPassword);},AuthValidationException::class,'Successful reset invalidates other outstanding links');
    securityCheck((int)Store::one($pdo,'SELECT COUNT(*) AS n FROM password_reset_tokens WHERE user_id=? AND used_at IS NULL',array($ids['buyer']))['n']===0,'Only consumed hashed reset records remain');
    // Exercise reset during a shared-IP block using only this run's private fixture key.
    $lockedEmail=$marker.'_locked@example.invalid';
    $ipHash=LoginRateLimiter::bucketHash($testKey,'login','ip:192.0.2.42');
    $emailHash=LoginRateLimiter::bucketHash($testKey,'login','email:'.$lockedEmail);
    $readIp=function() use($pdo,$ipHash): array {
        return Store::one($pdo,'SELECT attempts,window_started_at,blocked_until FROM auth_rate_limits WHERE scope=? AND bucket_hash=?',array('login_ip',$ipHash));
    };
    $blockedState=$readIp();
    try {$auth->login($buyerEmail,$newPassword,'192.0.2.42'); securityCheck(false,'Shared-IP block rejected');}
    catch(AuthValidationException $error) {securityCheck($error->getMessage()===AuthenticationService::RATE_LIMIT_ERROR,
        'A shared-IP block rejects another account even with its correct reset password');}
    securityCheck(Store::one($pdo,'SELECT attempts FROM auth_rate_limits WHERE scope=? AND bucket_hash=?',
        array('login_email',LoginRateLimiter::bucketHash($testKey,'login','email:'.$buyerEmail)))===null,
        'Blocked source creates no new email bucket for the other account');
    $lockedToken=securityToken($pdo,$ids['locked']);
    $resets->complete($lockedToken,$newPassword);
    securityCheck($readIp()===$blockedState,'Password reset preserves an active source block');
    try {$auth->login($lockedEmail,$newPassword,'192.0.2.42'); securityCheck(false,'Post-reset block rejected');}
    catch(AuthValidationException $error) {securityCheck($error->getMessage()===AuthenticationService::RATE_LIMIT_ERROR
        && $readIp()===$blockedState,'Retries with a reset password neither bypass nor extend the block');}
    // Advance only these synthetic buckets past the window and block boundaries.
    foreach(array(array('login_ip',$ipHash),array('login_email',$emailHash)) as $bucket) {
        Store::statement($pdo,'UPDATE auth_rate_limits SET window_started_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 901 SECOND), '
            .'blocked_until=CASE WHEN blocked_until IS NULL THEN NULL ELSE DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) END '
            .'WHERE scope=? AND bucket_hash=?',$bucket);
    }
    securityCheck((int)$auth->login($lockedEmail,$newPassword,'192.0.2.42')['id']===$ids['locked']
        && Store::one($pdo,'SELECT attempts FROM auth_rate_limits WHERE scope=? AND bucket_hash=?',array('login_ip',$ipHash))===null
        && Store::one($pdo,'SELECT attempts FROM auth_rate_limits WHERE scope=? AND bucket_hash=?',array('login_email',$emailHash))===null,
        'Expired block permits the reset password and successful login clears both fixture buckets');
    unset($token,$sibling,$expired,$lockedToken,$password,$newPassword);

    $stage = 'catalog and profile regressions';
    $categories = new CategoryService($db); $products = new ProductListingService($db); $community=new CommunityService($db); $admin=new DashboardService($db);
    $category=$categories->create($ids['admin'],array('name'=>'Security fixture '.$marker,'slug'=>str_replace('_','-',$marker),'position'=>'0'));
    $fixed=array('title'=>'Zero stock '.$marker,'description'=>'Synthetic source regression listing only.','condition_label'=>'New','category_id'=>(string)$category,'purchase_type'=>'fixed','price'=>'15.00','stock_on_hand'=>'0','delivery_option'=>'delivery');
    $fixedId=$products->create($ids['seller'],$fixed); $productsMade[]=$fixedId;
    $products->update($ids['seller'],$fixedId,array_merge($fixed,array('title'=>'Edited zero stock '.$marker)));
    securityCheck((int)$products->sellerProduct($ids['seller'],$fixedId)['stock_on_hand']===0,'Sold-out fixed listings can be created and edited without restocking');
    $auction=array_merge($fixed,array('title'=>'Auction fixture '.$marker,'purchase_type'=>'auction','price'=>''));
    securityReject(function() use($products,$ids,$auction): void {$products->create($ids['seller'],$auction);},CatalogValidationException::class,'Auction listing still requires exactly one unit');
    $profile=array('display_name'=>'Regression Buyer','phone'=>'01000000000','address'=>'Synthetic address for validation only.','region_id'=>'');
    $community->saveProfile($ids['buyer'],$profile);
    securityReject(function() use($community,$ids,$profile): void {$community->saveProfile($ids['buyer'],array_merge($profile,array('region_id'=>array('invalid'))));},CatalogValidationException::class,'Malformed profile region is rejected instead of clearing the default');
    securityReject(function() use($admin,$ids,$marker): void {$admin->region($ids['admin'],array('name'=>$marker,'fee'=>'10.00','approved_schedule'=>'1','region_id'=>'invalid','is_active'=>'1'));},CatalogValidationException::class,'Malformed administration region cannot create a new record');
    securityReject(function() use($admin,$ids,$marker): void {$admin->region($ids['admin'],array('name'=>$marker,'fee'=>'10.00','approved_schedule'=>'1','is_active'=>array('1')));},CatalogValidationException::class,'Malformed administration active flag is rejected');
    $unicode=str_repeat("\u{1F60A}",100); $designer=str_repeat("\u{65E5}",80);
    $community->saveSearch($ids['buyer'],array('name'=>'Unicode '.$marker,'q'=>$unicode,'attr_designer'=>$designer,'seller_id'=>(string)$ids['seller']));
    $stored=Store::one($pdo,'SELECT filters_json FROM saved_searches WHERE user_id=? AND name=?',array($ids['buyer'],'Unicode '.$marker));
    $filters=json_decode($stored['filters_json'],true,32,JSON_THROW_ON_ERROR);
    securityCheck($filters['q']===$unicode && $filters['attr_designer']===$designer && $filters['seller_id']===(string)$ids['seller'],'Saved search retains Unicode keyword and designer above 200 bytes with seller criteria');
    securityReject(function() use($community,$ids): void {$community->saveSearch($ids['buyer'],array('name'=>'Invalid filter','q'=>array('x')));},CatalogValidationException::class,'Malformed saved search filter is rejected');
    securityCheck((int)Store::one($pdo,'SELECT COUNT(*) AS n FROM saved_searches WHERE user_id=?',array($ids['buyer']))['n']===1,'Invalid saved-search request leaves stored searches unchanged');

    $stage = 'fixed-first catalog order and pagination';
    $auctions=new AuctionService($db); $fixedByPrice=array(); $auctionsByPrice=array(); $creationOrder=array(); $purchaseTypes=array();
    // Interleave creation and give auctions lower prices: grouping must happen before pagination and price sorting.
    for($i=1;$i<=13;$i++) {
        $price=200-$i;
        $id=$products->create($ids['seller'],array_merge($fixed,array('title'=>'Catalog fixed '.$i.' '.$marker,'stock_on_hand'=>'1','price'=>$price.'.00')));
        $productsMade[]=$id; $creationOrder[]=$id; $purchaseTypes[$id]='fixed'; $fixedByPrice[$price]=$id;
        $products->submit($ids['seller'],$id); $products->moderate($ids['admin'],$id,'approve','');
        if(in_array($i,array(1,6,13),true)) {
            $price=30-$i;
            $id=$products->create($ids['seller'],array_merge($fixed,array('title'=>'Catalog auction '.$i.' '.$marker,'stock_on_hand'=>'1','purchase_type'=>'auction','price'=>'')));
            $productsMade[]=$id; $creationOrder[]=$id; $purchaseTypes[$id]='auction'; $auctionsByPrice[$price]=$id;
            $auctions->createAuction($ids['seller'],$id,array('starts_at'=>gmdate('Y-m-d H:i:s',time()+3600),
                'ends_at'=>gmdate('Y-m-d H:i:s',time()+7200),'starting_price'=>$price.'.00','minimum_increment'=>'1.00'));
            $products->submit($ids['seller'],$id); $products->moderate($ids['admin'],$id,'approve','');
        }
    }
    ksort($fixedByPrice,SORT_NUMERIC); ksort($auctionsByPrice,SORT_NUMERIC);
    $expectedFixed=array_values($fixedByPrice); $expectedAuctions=array_values($auctionsByPrice);
    $search=array('category_id'=>(string)$category,'seller_id'=>(string)$ids['seller'],'sort'=>'price_asc','per_page'=>'12');
    $pageOne=$products->search($search); $pageTwo=$products->search(array_merge($search,array('page'=>'2')));
    securityCheck($pageOne['total']===16 && count($pageOne['items'])===12 && $pageTwo['total']===16 && count($pageTwo['items'])===4,
        'Mixed catalog count and page sizes include every visible fixture once');
    securityCheck(array_map('intval',array_column($pageOne['items'],'id'))===array_slice($expectedFixed,0,12),
        'First catalog page contains fixed listings sorted by price despite cheaper auctions');
    securityCheck(array_map('intval',array_column($pageTwo['items'],'id'))===array_merge(array_slice($expectedFixed,12),$expectedAuctions),
        'Second page finishes fixed listings before sorted auctions without duplicates');
    $descending=$products->search(array_merge($search,array('sort'=>'price_desc','per_page'=>'24')));
    securityCheck(array_map('intval',array_column($descending['items'],'id'))===array_merge(array_reverse($expectedFixed),array_reverse($expectedAuctions)),
        'Descending price stays descending within each fixed and auction group');
    $auctionOnly=$products->search(array_merge($search,array('type'=>'auction')));
    securityCheck($auctionOnly['total']===3 && array_map('intval',array_column($auctionOnly['items'],'id'))===$expectedAuctions,
        'Auction-only filter preserves its own price ordering');
    $fixedOnly=$products->search(array_merge($search,array('type'=>'fixed','per_page'=>'24')));
    securityCheck($fixedOnly['total']===13 && array_map('intval',array_column($fixedOnly['items'],'id'))===$expectedFixed,
        'Fixed-only filter excludes auctions and returns every matching fixture');
    $wrongSeller=$products->search(array_merge($search,array('seller_id'=>(string)$ids['buyer'])));
    securityCheck($wrongSeller['total']===0 && $wrongSeller['items']===array(),'Seller restriction remains authoritative with grouped sorting');
    $bounded=$products->search(array_merge($search,array('max_price'=>'100.00')));
    securityCheck($bounded['total']===3 && array_map('intval',array_column($bounded['items'],'id'))===$expectedAuctions,
        'Price filter uses auction amounts and fixed prices before grouping');
    $clamped=$products->search(array_merge($search,array('page'=>'999')));
    securityCheck($clamped['page']===2 && array_column($clamped['items'],'id')===array_column($pageTwo['items'],'id'),
        'Oversized catalog page clamps to the grouped final page');
    foreach(array_reverse($creationOrder) as $index=>$id) {
        $community->watch($ids['buyer'],$id,false);
        // Distinct fixture-only timestamps make saved order observable independently of insertion speed.
        Store::statement($pdo,'UPDATE watchlist SET created_at=DATE_ADD("2020-01-01 00:00:00",INTERVAL ? SECOND) WHERE user_id=? AND product_id=?',array($index,$ids['buyer'],$id));
    }
    $expectedWatchFixed=array_values(array_filter($creationOrder,static function(int $id) use($purchaseTypes):bool {return $purchaseTypes[$id]==='fixed';}));
    $expectedWatchAuctions=array_values(array_filter($creationOrder,static function(int $id) use($purchaseTypes):bool {return $purchaseTypes[$id]==='auction';}));
    securityCheck(array_map('intval',array_column($community->library($ids['buyer'])['products'],'id'))===array_merge($expectedWatchFixed,$expectedWatchAuctions),
        'Favourites show fixed listings first while preserving saved order within each type');

    $stage = 'seller role revocation lifecycle';
    $pendingProduct = $products->create($ids['seller'], array_merge($fixed, array('title'=>'Pending revoke '.$marker,'stock_on_hand'=>'1')));
    $productsMade[] = $pendingProduct; $products->submit($ids['seller'], $pendingProduct);
    $activeProduct = $expectedAuctions[0];
    $activeAuction = (int) Store::one($pdo, 'SELECT id FROM auctions WHERE product_id=?', array($activeProduct))['id'];
    Store::statement($pdo, 'UPDATE auctions SET starts_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE id=?', array($activeAuction));
    $auctions->placeBid($ids['buyer'], $activeAuction, '100.00');
    $beforeBids = Store::all($pdo, 'SELECT * FROM bids WHERE auction_id=? ORDER BY id', array($activeAuction));
    $beforeNotifications = (int) Store::one($pdo, 'SELECT COUNT(*) AS n FROM notifications WHERE user_id=? AND type="auction_cancelled"', array($ids['buyer']))['n'];
    $sellerVersion = (int) Store::one($pdo, 'SELECT auth_version FROM users WHERE id=?', array($ids['seller']))['auth_version'];
    Store::statement($pdo, 'INSERT INTO delivery_regions (name,fee,is_active,updated_at) VALUES (?,"25.00",1,UTC_TIMESTAMP())', array('Revocation fixture '.$marker));
    $revocationRegion = (int) $pdo->lastInsertId(); $orders = new OrderService($db);
    $revocationOrder = $orders->checkout($ids['buyer'], array('quantities'=>array($expectedFixed[0]=>'1'),
        'recipient_name'=>'Security Buyer','phone'=>'01000000000','region_id'=>(string)$revocationRegion,'address'=>'Synthetic revocation test address, Cairo.'));
    $beforeOrder = Store::one($pdo, 'SELECT * FROM orders WHERE id=?', array($revocationOrder));
    $beforeReservations = Store::all($pdo, 'SELECT * FROM stock_reservations WHERE order_id=? ORDER BY id', array($revocationOrder));
    $beforeStock = Store::one($pdo, 'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?', array($expectedFixed[0]));
    $roles->revoke($ids['admin'], $ids['seller'], 'seller');
    securityCheck((int) Store::one($pdo,'SELECT auth_version FROM users WHERE id=?',array($ids['seller']))['auth_version'] === $sellerVersion+1,
        'Seller revocation invalidates existing sessions');
    securityCheck((int) Store::one($pdo,'SELECT COUNT(*) AS n FROM products WHERE seller_id=? AND category_id=? AND status IN ("approved","pending_review")',array($ids['seller'],$category))['n']===0
        && Store::one($pdo,'SELECT status FROM products WHERE id=?',array($pendingProduct))['status']==='suspended',
        'Seller revocation suspends approved and pending-review listings');
    securityCheck((int) Store::one($pdo,'SELECT COUNT(*) AS n FROM auctions a INNER JOIN products p ON p.id=a.product_id WHERE p.seller_id=? AND p.category_id=? AND a.status IN ("scheduled","active")',array($ids['seller'],$category))['n']===0
        && Store::one($pdo,'SELECT status FROM auctions WHERE id=?',array($activeAuction))['status']==='cancelled',
        'Seller revocation cancels active and scheduled auctions');
    securityCheck(Store::all($pdo,'SELECT * FROM bids WHERE auction_id=? ORDER BY id',array($activeAuction))===$beforeBids
        && (int) Store::one($pdo,'SELECT COUNT(*) AS n FROM notifications WHERE user_id=? AND type="auction_cancelled"',array($ids['buyer']))['n']===$beforeNotifications+1,
        'Seller revocation preserves accepted bids and notifies each bidder once');
    securityCheck(Store::one($pdo,'SELECT * FROM orders WHERE id=?',array($revocationOrder))===$beforeOrder
        && Store::all($pdo,'SELECT * FROM stock_reservations WHERE order_id=? ORDER BY id',array($revocationOrder))===$beforeReservations
        && Store::one($pdo,'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?',array($expectedFixed[0]))===$beforeStock,
        'Seller revocation preserves financial orders, reservations and stock counters');
    securityCheck($products->search($search)['total']===0 && $auctions->publicAuction($activeAuction)===null,
        'Revoked seller listings and cancelled auctions disappear from public discovery');
    $savedAfterRevocation=$community->library($ids['buyer'])['products'];
    securityCheck(count($savedAfterRevocation)===count($creationOrder)
        && count(array_filter($savedAfterRevocation,static function(array $product):bool{return $product['available'];}))===0,
        'Saved listings survive seller revocation and are marked unavailable');
    securityReject(function() use($community,$ids,$expectedFixed): void {$community->watch($ids['buyer'],$expectedFixed[0],false);}, CatalogValidationException::class,
        'A revoked seller listing cannot be added to favourites again');
    securityReject(function() use($products,$ids,$fixed): void {$products->create($ids['seller'],$fixed);}, AuthorizationException::class,
        'Revoked seller cannot create another listing');
    $roles->revoke($ids['admin'], $ids['seller'], 'seller');
    securityCheck((int) Store::one($pdo,'SELECT auth_version FROM users WHERE id=?',array($ids['seller']))['auth_version']===$sellerVersion+1
        && (int) Store::one($pdo,'SELECT COUNT(*) AS n FROM notifications WHERE user_id=? AND type="auction_cancelled"',array($ids['buyer']))['n']===$beforeNotifications+1
        && (int) Store::one($pdo,'SELECT COUNT(*) AS n FROM audit_logs WHERE actor_user_id=? AND action="auth.role_revoked" AND entity_id=?',array($ids['admin'],$ids['seller']))['n']===1,
        'Repeated seller revocation preserves one audit, version change and cancellation notification');
    $roles->assign($ids['admin'], $ids['seller'], 'seller');
    securityCheck($products->search($search)['total']===0
        && Store::one($pdo,'SELECT status FROM auctions WHERE id=?',array($activeAuction))['status']==='cancelled',
        'Restoring seller privileges does not reopen suspended listings or cancelled auctions');
    $admin->accountStatus($ids['admin'],$ids['buyer'],'suspended');
    securityReject(function() use($community,$ids,$profile): void {$community->saveProfile($ids['buyer'],$profile);},AuthorizationException::class,'Suspended account cannot mutate its profile');
    $exitCode=0;
} catch(Throwable $error) {
    fwrite(STDERR,'Security regression failed during '.$stage.' ('.get_class($error).'); private data withheld.'.PHP_EOL);
} finally {
    if(isset($pdo)&&$pdo->inTransaction()){$pdo->rollBack();}
    try {
        if(isset($pdo)&&$ids) {
            $placeholders=implode(',',array_fill(0,count($ids),'?'));
            Store::statement($pdo,'UPDATE password_reset_tokens SET used_at=COALESCE(used_at,UTC_TIMESTAMP()) WHERE user_id IN ('.$placeholders.')',array_values($ids));
        }
        if(isset($pdo) && $revocationOrder !== null) {
            Store::statement($pdo,'UPDATE orders SET payment_deadline_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=? AND status="pending_payment"',array($revocationOrder));
            Store::statement($pdo,'UPDATE stock_reservations SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE order_id=? AND status="active"',array($revocationOrder));
            $orders->expireOne($revocationOrder);
        }
        if(isset($pdo) && $revocationRegion !== null) {Store::statement($pdo,'UPDATE delivery_regions SET is_active=0,updated_at=UTC_TIMESTAMP() WHERE id=? AND name=?',array($revocationRegion,'Revocation fixture '.$marker));}
        if(isset($products)) {foreach($productsMade as $productId){
            $state=Store::one($pdo,'SELECT status FROM products WHERE id=?',array($productId));
            if($state!==null && in_array($state['status'],array('draft','pending_review','rejected','approved'),true)){$products->archive($ids['seller'],$productId);}
        }}
        if($category!==null){$categories->setActive($ids['admin'],$category,false);}
    } catch(Throwable $cleanup) {$exitCode=1;fwrite(STDERR,"Marked security fixture cleanup needs review.\n");}
}
echo 'Security regressions: ', $passed, ' passed; exit ', $exitCode, '. Fixture ', $marker, '. History retained.', PHP_EOL;
exit($exitCode);
