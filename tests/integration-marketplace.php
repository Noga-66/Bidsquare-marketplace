<?php
declare(strict_types=1);

/**
 * Explicitly invoked service integration checks. Never creates/migrates/truncates/deletes a database.
 * Creates marked fixtures and retains their financial/audit history in a dedicated *_test database.
 * This script has NOT been executed as part of source implementation.
 */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/autoload.php';
require_once __DIR__.'/fixtures/observer.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Services\OrderService;
use BidSquare\Services\ProductListingService;
use BidSquare\Services\AuctionService;
use BidSquare\Services\CommunityService;
use BidSquare\Services\DisputeService;
use BidSquare\Services\DashboardService;
use BidSquare\Services\AuthorizationException;
use BidSquare\Services\CatalogValidationException;
use BidSquare\Services\MarketplaceAccess;
use BidSquare\Services\RoleAssignmentService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

final class IntegrationAssertionFailure extends RuntimeException {}

function verify(bool $condition,string $message):void{
    if(!$condition){throw new IntegrationAssertionFailure($message);}
    fwrite(STDOUT,'PASS: '.$message.PHP_EOL);
}
function denied(callable $work,string $message):void{
    try{$work();}catch(AuthorizationException $error){verify(true,$message);return;}
    throw new IntegrationAssertionFailure($message);
}
function invalid(callable $work,string $message):void{
    try{$work();}catch(CatalogValidationException $error){verify(true,$message);return;}
    throw new IntegrationAssertionFailure($message);
}

/** Clean up only this run's fixed-price reservations and synthetic delivery region. */
function integrationCleanup(PDO $pdo,OrderService $orders,array $fixtures):void{
    if($pdo->inTransaction()){$pdo->rollBack();}
    try{
        if(isset($fixtures['category'],$fixtures['users']['seller'],$fixtures['users']['buyer'],$fixtures['users']['other'])){
            $pending=Store::all($pdo,'SELECT o.id FROM orders o WHERE o.status="pending_payment" AND o.purchase_type="fixed" AND o.seller_id=? AND o.buyer_id IN (?,?) AND EXISTS (SELECT 1 FROM order_items i INNER JOIN products p ON p.id=i.product_id WHERE i.order_id=o.id AND p.category_id=?) ORDER BY o.id LIMIT 200',array($fixtures['users']['seller'],$fixtures['users']['buyer'],$fixtures['users']['other'],$fixtures['category']));
            foreach($pending as $row){
                $pdo->beginTransaction();
                try{
                    $order=Store::one($pdo,'SELECT status FROM orders WHERE id=? FOR UPDATE',array((int)$row['id']));
                    if($order!==null&&$order['status']==='pending_payment'){
                        Store::statement($pdo,'UPDATE orders SET payment_deadline_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?',array((int)$row['id']));
                        Store::statement($pdo,'UPDATE stock_reservations SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE order_id=? AND status="active"',array((int)$row['id']));
                    }
                    $pdo->commit();
                }catch(Throwable $error){if($pdo->inTransaction()){$pdo->rollBack();}throw $error;}
                $orders->expireOne((int)$row['id']);
            }
        }
    }finally{
        if(isset($fixtures['region'],$fixtures['marker'])){
            Store::statement($pdo,'UPDATE delivery_regions SET is_active=0,updated_at=UTC_TIMESTAMP() WHERE id=? AND name=?',array($fixtures['region'],'Synthetic test-only Cairo region '.$fixtures['marker']));
        }
    }
}

if($argv!==array($argv[0],'--allow-test-writes')){
    fwrite(STDERR,"Requires explicit approval and --allow-test-writes. No SQL was attempted.\n");exit(2);
}
$marker='it_'.bin2hex(random_bytes(8)); $fixtures=array('marker'=>$marker);
$exitCode=1;
try{
    Environment::load(dirname(__DIR__).'/.env');
    $config=AppConfig::fromEnvironment();
    if($config->environment()!=='test'||!preg_match('/\A[a-zA-Z0-9_]+_test\z/',$config->databaseName())
        ||!in_array($config->databaseHost(),array('127.0.0.1','localhost'),true)){
        throw new IntegrationAssertionFailure('Requires APP_ENV=test and a local dedicated DB_NAME ending _test. No SQL was attempted.');
    }
    $db=Database::getInstance($config,new Logger(dirname(__DIR__).'/storage/logs',$config->logRetentionDays()));
    $pdo=$db->connect();
    foreach(array('001_phase3_authentication','002_marketplace_listings','003_phase5_auctions','004_phase6_orders','005_phase8_community',
        '006_auction_estimates','007_product_attributes','008_listing_delivery_options') as $migration){
        if(Store::one($pdo,'SELECT migration_id FROM schema_migrations WHERE migration_id=?',array($migration))===null){throw new IntegrationAssertionFailure('Required verified migration 001 through 008 is missing.');}
    }
    // No schema adoption: ledger precheck is additional to the documented SHOW CREATE TABLE review.
    $actual=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    verify($actual===$config->databaseName(),'Connection selects the explicitly configured test database');
    $ids=array();
    foreach(array('buyer','seller','support','admin','other') as $key){
        $email=$marker.'_'.$key.'@example.invalid';
        Store::statement($pdo,'INSERT INTO users (email,email_normalized,password_hash,status,auth_version,created_at,updated_at) VALUES (?,?,?,"active",1,UTC_TIMESTAMP(),UTC_TIMESTAMP())',array($email,$email,password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT)));
        $ids[$key]=(int)$pdo->lastInsertId();
        Store::statement($pdo,'INSERT INTO user_roles (user_id,role_id,created_at) SELECT ?,id,UTC_TIMESTAMP() FROM roles WHERE name=?',array($ids[$key],$key==='other'?'buyer':$key));
    }
    $fixtures['users']=$ids;
    Store::statement($pdo,'INSERT INTO categories (name,slug,is_active,created_at,updated_at) VALUES (?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())',array('Integration fixture '.$marker,$marker));
    $category=(int)$pdo->lastInsertId(); $fixtures['category']=$category;
    Store::statement($pdo,'INSERT INTO delivery_regions (name,fee,is_active,updated_at) VALUES (?,"25.00",1,UTC_TIMESTAMP())',array('Synthetic test-only Cairo region '.$marker));
    $region=(int)$pdo->lastInsertId(); $fixtures['region']=$region;
    $products=new ProductListingService($db); $orders=new OrderService($db); $auctions=new AuctionService($db);
    $community=new CommunityService($db); $cases=new DisputeService($db); $admin=new DashboardService($db);
    $listing=array('category_id'=>(string)$category,'title'=>'Fixture product '.$marker,'description'=>'Integration fixture listing for transactional checks.','condition_label'=>'New','purchase_type'=>'fixed','price'=>'100.00','stock_on_hand'=>'5');
    $product=$products->create($ids['seller'],$listing); $fixtures['fixed_product']=$product;
    $products->submit($ids['seller'],$product); $products->moderate($ids['admin'],$product,'approve','');
    $address=array('recipient_name'=>'Integration Buyer','phone'=>'01000000000','region_id'=>(string)$region,'address'=>'Synthetic test address, Cairo, Egypt.');
    $checkout=array_merge($address,array('quantities'=>array($product=>'2')));
    $order=$orders->checkout($ids['buyer'],$checkout); $fixtures['fixed_order']=$order;
    $detail=$orders->detail($ids['buyer'],$order);
    verify($detail['total']==='225.00','Checkout derives EGP subtotal and delivery fee server-side');
    $adminEditInput=array_merge($listing,array('title'=>'Admin edited fixture '.$marker,'price'=>'125.00','stock_on_hand'=>'3'));
    $reservedEditRejected=false;
    try{$products->adminUpdate($ids['admin'],$product,$adminEditInput);}
    catch(CatalogValidationException $error){$reservedEditRejected=strpos($error->getMessage(),'reserved stock')!==false;}
    $reservedProduct=Store::one($pdo,'SELECT title,price,status,reserved_quantity FROM products WHERE id=?',array($product));
    verify($reservedEditRejected&&$reservedProduct['title']===$listing['title']&&$reservedProduct['price']==='100.00'
        &&$reservedProduct['status']==='approved'&&(int)$reservedProduct['reserved_quantity']===2,
        'Administrator edits cannot mutate a listing with reserved checkout stock');
    $reservedArchiveRejected=false;
    try{$products->adminArchive($ids['admin'],$product,true);}
    catch(CatalogValidationException $error){$reservedArchiveRejected=strpos($error->getMessage(),'reserved stock')!==false;}
    $reservedArchiveProduct=Store::one($pdo,'SELECT status FROM products WHERE id=?',array($product));
    verify($reservedArchiveRejected&&$reservedArchiveProduct['status']==='approved',
        'Administrator archiving cannot remove a listing with reserved checkout stock');
    $adminEditProduct=$products->create($ids['seller'],$listing); $fixtures['admin_edit_product']=$adminEditProduct;
    $products->submit($ids['seller'],$adminEditProduct); $products->moderate($ids['admin'],$adminEditProduct,'approve','');
    $adminProductRows=$admin->adminRecords($ids['admin'],'products',1);
    $adminProductListed=false;
    foreach($adminProductRows as $row){if((int)$row['id']===$adminEditProduct){$adminProductListed=$row['title']===$listing['title']&&(int)$row['auction_locked']===0;}}
    verify($adminProductListed,'Administrator product management lists listing ownership and lock state');
    $unauthorizedEditRejected=false;
    try{$products->adminUpdate($ids['seller'],$adminEditProduct,$adminEditInput);}
    catch(AuthorizationException $error){$unauthorizedEditRejected=true;}
    verify($unauthorizedEditRejected,'Administrator listing edit enforces the persisted admin role');
    $zeroStockRejected=false;
    try{$products->adminUpdate($ids['admin'],$adminEditProduct,array_merge($adminEditInput,array('stock_on_hand'=>'0')));}
    catch(CatalogValidationException $error){$zeroStockRejected=strpos($error->getMessage(),'at least one')!==false;}
    verify($zeroStockRejected,'Administrator edits reject fixed stock values prohibited by the database schema');
    $products->adminUpdate($ids['admin'],$adminEditProduct,$adminEditInput);
    $editedProduct=Store::one($pdo,'SELECT seller_id,title,price,status FROM products WHERE id=?',array($adminEditProduct));
    $adminEditAudit=Store::one($pdo,'SELECT actor_user_id,action FROM audit_logs WHERE entity_type="product" AND entity_id=? AND action="catalog.product_admin_updated" ORDER BY id DESC LIMIT 1',array($adminEditProduct));
    verify((int)$editedProduct['seller_id']===$ids['seller']&&$editedProduct['title']===$adminEditInput['title']
        &&$editedProduct['price']==='125.00'&&$editedProduct['status']==='pending_review'
        &&$adminEditAudit!==null&&(int)$adminEditAudit['actor_user_id']===$ids['admin'],
        'Administrator edits retain seller ownership, require renewed review and record the actor');
    $confirmationRejected=false;
    try{$products->adminArchive($ids['admin'],$adminEditProduct,false);}
    catch(CatalogValidationException $error){$confirmationRejected=strpos($error->getMessage(),'Confirm')!==false;}
    verify($confirmationRejected&&Store::one($pdo,'SELECT status FROM products WHERE id=?',array($adminEditProduct))['status']==='pending_review',
        'Administrator soft archive requires explicit confirmation');
    $products->adminArchive($ids['admin'],$adminEditProduct,true);
    $archivedProduct=Store::one($pdo,'SELECT seller_id,status FROM products WHERE id=?',array($adminEditProduct));
    $archiveAudit=Store::one($pdo,'SELECT actor_user_id,action FROM audit_logs WHERE entity_type="product" AND entity_id=? AND action="catalog.product_admin_archived" ORDER BY id DESC LIMIT 1',array($adminEditProduct));
    verify((int)$archivedProduct['seller_id']===$ids['seller']&&$archivedProduct['status']==='archived'
        &&$archiveAudit!==null&&(int)$archiveAudit['actor_user_id']===$ids['admin'],
        'Administrator archiving is soft, audited and preserves the seller-owned product');
    $admin->region($ids['admin'],array('region_id'=>(string)$region,'name'=>'Synthetic test-only Cairo region '.$marker,
        'fee'=>'30.00','is_active'=>'1','approved_schedule'=>'1'));
    $priorQuote=$orders->detail($ids['buyer'],$order);
    verify($priorQuote['delivery_fee']==='25.00'&&$priorQuote['total']==='225.00'
        &&$priorQuote['attempts'][0]['amount']==='225.00','Changing a delivery rate preserves an existing order and issued payment quote');
    $newQuote=$orders->checkout($ids['other'],$checkout);
    $newQuoteDetail=$orders->detail($ids['other'],$newQuote);
    verify($newQuoteDetail['delivery_fee']==='30.00'&&$newQuoteDetail['total']==='230.00'
        &&$newQuoteDetail['attempts'][0]['amount']==='230.00','A new checkout snapshots the updated server-side delivery rate');
    $orders->pay($ids['other'],$newQuote,$newQuoteDetail['attempts'][0]['idempotency_key'],'failure');
    $admin->region($ids['admin'],array('region_id'=>(string)$region,'name'=>'Synthetic test-only Cairo region '.$marker,
        'fee'=>'25.00','is_active'=>'1','approved_schedule'=>'1'));
    $stock=Store::one($pdo,'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?',array($product));
    verify((int)$stock['stock_on_hand']===5&&(int)$stock['reserved_quantity']===2,'Checkout reserves stock without consuming it');
    denied(function()use($orders,$ids,$order){$orders->detail($ids['other'],$order);},'Unrelated buyer cannot inspect another order');
    denied(function()use($orders,$ids,$order){$orders->detail($ids['support'],$order);},'Support cannot inspect orders without a linked case');
    $key=$detail['attempts'][0]['idempotency_key'];
    verify($orders->pay($ids['buyer'],$order,$key,'failure')==='failed','Fixed payment failure is recorded');
    verify($orders->pay($ids['buyer'],$order,$key,'success')==='failed','Replaying a key returns its original outcome');
    verify($orders->detail($ids['buyer'],$order)['status']==='payment_failed','Failed fixed payment closes the order');
    invalid(function()use($orders,$ids,$order){$orders->newAttempt($ids['buyer'],$order);},'Closed fixed order requires a new checkout');
    $stock=Store::one($pdo,'SELECT reserved_quantity FROM products WHERE id=?',array($product));
    verify((int)$stock['reserved_quantity']===0,'Failed fixed payment releases reservations immediately');
    $expired=$orders->checkout($ids['buyer'],$checkout); $fixtures['expired_order']=$expired;
    Store::statement($pdo,'UPDATE orders SET payment_deadline_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?',array($expired));
    verify($orders->expireOne($expired)&&!$orders->expireOne($expired),'Order expiry is idempotent');
    $stock=Store::one($pdo,'SELECT reserved_quantity FROM products WHERE id=?',array($product));
    verify((int)$stock['reserved_quantity']===0,'Expiry releases reservations once');

    // Older unrelated expiries must not hide stock on the product selected for checkout.
    $backlogListing=$listing; $backlogListing['title']='Expiry backlog fixture '.$marker; $backlogListing['stock_on_hand']='21';
    $backlogProduct=$products->create($ids['seller'],$backlogListing); $fixtures['backlog_product']=$backlogProduct;
    $products->submit($ids['seller'],$backlogProduct); $products->moderate($ids['admin'],$backlogProduct,'approve','');
    $backlogCheckout=array_merge($address,array('quantities'=>array($backlogProduct=>'1')));
    $fixtures['backlog_orders']=array();
    for($n=0;$n<21;$n++){
        $fixtures['backlog_orders'][]=$orders->checkout($ids['buyer'],$backlogCheckout);
    }
    $selectedExpired=$orders->checkout($ids['buyer'],array_merge($address,array('quantities'=>array($product=>'5'))));
    $fixtures['selected_expired_order']=$selectedExpired;
    $backlogPlaceholders=implode(',',array_fill(0,count($fixtures['backlog_orders']),'?'));
    Store::statement($pdo,'UPDATE orders SET payment_deadline_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 MINUTE) WHERE id IN ('.$backlogPlaceholders.')',$fixtures['backlog_orders']);
    Store::statement($pdo,'UPDATE stock_reservations SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 MINUTE) WHERE order_id IN ('.$backlogPlaceholders.')',$fixtures['backlog_orders']);
    Store::statement($pdo,'UPDATE orders SET payment_deadline_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE id=?',array($selectedExpired));
    Store::statement($pdo,'UPDATE stock_reservations SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE order_id=?',array($selectedExpired));
    $orders->listing($ids['other']);
    verify(Store::one($pdo,'SELECT status FROM orders WHERE id=?',[$selectedExpired])['status']==='pending_payment'
        && $orders->expireDue(20,$ids['other'])===0, 'Unrelated account order pages leave overdue reservations to their owners or the worker');
    $selectedReplacement=$orders->checkout($ids['buyer'],array_merge($address,array('quantities'=>array($product=>'5'))));
    $fixtures['selected_replacement_order']=$selectedReplacement;
    $selectedState=Store::one($pdo,'SELECT status FROM orders WHERE id=?',array($selectedExpired));
    $unrelatedState=Store::one($pdo,'SELECT COUNT(*) AS n FROM orders WHERE id IN ('.$backlogPlaceholders.') AND status="pending_payment"',$fixtures['backlog_orders']);
    verify($selectedState['status']==='expired'&&(int)$unrelatedState['n']===21,'Checkout expires its selected product reservations despite more than twenty older unrelated orders');
    $replacementDetail=$orders->detail($ids['buyer'],$selectedReplacement);
    $orders->pay($ids['buyer'],$selectedReplacement,$replacementDetail['attempts'][0]['idempotency_key'],'failure');

    invalid(function()use($orders,$ids,$backlogCheckout){$orders->checkout($ids['buyer'],$backlogCheckout);},'Checkout safely refuses when affected expiry cleanup exceeds its per-request bound');
    $backlogState=Store::one($pdo,'SELECT COUNT(*) AS n FROM orders WHERE id IN ('.$backlogPlaceholders.') AND status="pending_payment"',$fixtures['backlog_orders']);
    $backlogStock=Store::one($pdo,'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?',array($backlogProduct));
    verify((int)$backlogState['n']===1&&(int)$backlogStock['stock_on_hand']===21&&(int)$backlogStock['reserved_quantity']===1,'Bounded cleanup releases exactly twenty reservations without consuming stock');
    $backlogRetry=$orders->checkout($ids['buyer'],$backlogCheckout); $fixtures['backlog_retry_order']=$backlogRetry;
    $backlogState=Store::one($pdo,'SELECT COUNT(*) AS n FROM orders WHERE id IN ('.$backlogPlaceholders.') AND status="expired"',$fixtures['backlog_orders']);
    $backlogStock=Store::one($pdo,'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?',array($backlogProduct));
    verify((int)$backlogState['n']===21&&(int)$backlogStock['stock_on_hand']===21&&(int)$backlogStock['reserved_quantity']===1,'Checkout retry finishes the affected backlog and reserves only its new quantity');
    $backlogDetail=$orders->detail($ids['buyer'],$backlogRetry);
    $orders->pay($ids['buyer'],$backlogRetry,$backlogDetail['attempts'][0]['idempotency_key'],'failure');

    $paid=$orders->checkout($ids['buyer'],array_merge($address,array('quantities'=>array($product=>'5')))); $fixtures['paid_order']=$paid;
    $detail=$orders->detail($ids['buyer'],$paid); $key=$detail['attempts'][0]['idempotency_key'];
    verify($orders->pay($ids['buyer'],$paid,$key,'success')==='succeeded','Fixed payment succeeds before its original deadline');
    $stock=Store::one($pdo,'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?',array($product));
    verify((int)$stock['stock_on_hand']===0&&(int)$stock['reserved_quantity']===0,'Successful payment can consume the final stock unit');
    $orders->ship($ids['seller'],$paid,array('carrier'=>'Test carrier','tracking_number'=>$marker));
    $orders->ship($ids['seller'],$paid,array('carrier'=>'Updated carrier','tracking_number'=>$marker));
    $count=Store::one($pdo,'SELECT COUNT(*) AS n FROM shipments WHERE order_id=?',array($paid));
    verify((int)$count['n']===1,'Shipment updates preserve one shipment per order');
    $orders->complete($ids['buyer'],$paid);
    $community->review($ids['buyer'],$paid,array('rating'=>'5','body'=>'Integration review only.'));
    invalid(function()use($community,$ids,$paid){$community->review($ids['buyer'],$paid,array('rating'=>'4','body'=>'Duplicate review attempt.'));},'Duplicate order review is rejected');
    $case=$cases->open($ids['buyer'],$paid,array('kind'=>'return','subject'=>'Test return request','body'=>'Integration-only return request.')); $fixtures['case']=$case;
    denied(function()use($cases,$ids,$case){$cases->transition($ids['buyer'],$case,array('status'=>'resolved','note'=>'Unauthorized decision'));},'Buyer cannot decide a support case');
    $cases->claim($ids['support'],$case);
    $cases->transition($ids['support'],$case,array('status'=>'under_review','note'=>'Reviewing test case.'));
    $cases->message($ids['seller'],$case,array('body'=>'Test seller response.'));
    $cases->transition($ids['support'],$case,array('status'=>'resolved','note'=>'Test case resolved.'));
    $history=Store::one($pdo,'SELECT COUNT(*) AS n FROM dispute_status_history WHERE dispute_id=?',array($case));
    verify((int)$history['n']===3,'Opening and each case transition retain status history');
    $auctionListing=$listing; $auctionListing['purchase_type']='auction'; $auctionListing['price']=''; $auctionListing['stock_on_hand']='1';
    $auctionProduct=$products->create($ids['seller'],$auctionListing); $fixtures['auction_product']=$auctionProduct;
    $now=(string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(); $seconds=strtotime($now.' UTC');
    $auction=$auctions->createAuction($ids['seller'],$auctionProduct,array('starts_at'=>gmdate('Y-m-d H:i:s',$seconds+3600),'ends_at'=>gmdate('Y-m-d H:i:s',$seconds+7200),'starting_price'=>'100.00','minimum_increment'=>'10.00')); $fixtures['auction']=$auction;
    $products->submit($ids['seller'],$auctionProduct); $products->moderate($ids['admin'],$auctionProduct,'approve','');
    // Fixture clock control is confined to this marked auction in the dedicated test database.
    Store::statement($pdo,'UPDATE auctions SET starts_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE id=?',array($auction));
    denied(function()use($auctions,$ids,$auction){$auctions->placeBid($ids['seller'],$auction,'110.00');},'Seller self-bidding is denied');
    $auctions->placeBid($ids['buyer'],$auction,'110.00');
    invalid(function()use($auctions,$ids,$auction){$auctions->placeBid($ids['other'],$auction,'115.00');},'Bid below the persisted minimum increment is rejected');
    $auctions->placeBid($ids['other'],$auction,'120.00');
    $auctionEditInput=array_merge($auctionListing,array('title'=>'Admin auction edit '.$marker,'delivery_option'=>'delivery'));
    $activeAuctionEditRejected=false;
    try{$products->adminUpdate($ids['admin'],$auctionProduct,$auctionEditInput);}
    catch(CatalogValidationException $error){$activeAuctionEditRejected=strpos($error->getMessage(),'auction listing cannot be changed')!==false;}
    $activeAuctionArchiveRejected=false;
    try{$products->adminArchive($ids['admin'],$auctionProduct,true);}
    catch(CatalogValidationException $error){$activeAuctionArchiveRejected=strpos($error->getMessage(),'auction listing cannot be changed')!==false;}
    $lockedAuctionProduct=Store::one($pdo,'SELECT title,status FROM products WHERE id=?',array($auctionProduct));
    verify($activeAuctionEditRejected&&$activeAuctionArchiveRejected&&$lockedAuctionProduct['title']===$auctionListing['title']
        &&$lockedAuctionProduct['status']==='approved',
        'Administrator edit and archive preserve active bid history and reject a bid-locked auction');
    Store::statement($pdo,'UPDATE auctions SET ends_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?',array($auction));
    verify($auctions->finalizeDue(10,$ids['support'])===0 && $auctions->finalizeDue(10,$ids['buyer'])===1,
        'Only an involved dashboard finalizes its due auction');
    verify(!$auctions->finalizeIfDue($auction),'Auction finalization is idempotent');
    $winner=Store::one($pdo,'SELECT o.id,o.buyer_id,TIMESTAMPDIFF(SECOND,a.ends_at,o.payment_deadline_at) AS seconds FROM orders o INNER JOIN auctions a ON a.id=o.auction_id WHERE a.id=?',array($auction));
    verify($winner!==null&&(int)$winner['buyer_id']===$ids['other']&&(int)$winner['seconds']===86400,'Winner order has exactly twenty-four hours from auction end');
    $winnerId=(int)$winner['id']; $fixtures['auction_order']=$winnerId;
    $orders->confirmAuctionAddress($ids['other'],$winnerId,$address);
    $detail=$orders->detail($ids['other'],$winnerId); $deadline=$detail['payment_deadline_at'];
    $orders->pay($ids['other'],$winnerId,$detail['attempts'][0]['idempotency_key'],'failure');
    $orders->newAttempt($ids['other'],$winnerId); $detail=$orders->detail($ids['other'],$winnerId);
    verify($detail['status']==='pending_payment'&&$detail['payment_deadline_at']===$deadline,'Failed auction attempts preserve the original payment deadline');
    $orders->pay($ids['other'],$winnerId,$detail['attempts'][0]['idempotency_key'],'success');
    verify($orders->detail($ids['other'],$winnerId)['status']==='paid','Auction payment retry succeeds within its original window');

    // Establish an old repeatable-read snapshot, then revoke through a second connection.
    // Eligibility must use current memberships after it obtains the user lock.
    $observer = testObserver($config);
    verify(Database::getInstance()->connect() === $pdo && $pdo !== $observer,
        'The application shares its PDO and the independent test observer has a separate snapshot');
    $observer->beginTransaction();
    try{
        Store::all($observer,'SELECT role_id FROM user_roles WHERE user_id=?',array($ids['seller']));
        (new RoleAssignmentService($db))->revoke($ids['admin'],$ids['seller'],'seller');
        denied(function()use($observer,$ids){MarketplaceAccess::user($observer,$ids['seller'],array('seller'));},
            'A transaction with an older snapshot rejects a currently revoked seller role');
    }finally{if($observer->inTransaction()){$observer->rollBack();}}
    invalid(function()use($orders,$ids,$backlogCheckout){$orders->checkout($ids['buyer'],$backlogCheckout);},
        'Seller role revocation blocks new fixed-price purchases');
    (new RoleAssignmentService($db))->assign($ids['admin'],$ids['seller'],'seller');
    $admin->accountStatus($ids['admin'],$ids['seller'],'suspended');
    denied(function()use($products,$ids,$listing){$products->create($ids['seller'],$listing);},'Suspended seller cannot create listings');
    fwrite(STDOUT,"Service integration checks completed. HTTP, concurrency, upload ACL, and browser checks remain separate.\n");
    $exitCode=0;
}catch(Throwable $error){
    $message=$error instanceof IntegrationAssertionFailure?$error->getMessage():'Check failed; configuration and database error details are withheld.';
    fwrite(STDERR,'Integration check stopped: '.get_class($error).': '.$message.PHP_EOL);
}finally{
    if(isset($pdo,$db)&&$pdo instanceof PDO&&$db instanceof Database){
        try{integrationCleanup($pdo,new OrderService($db),$fixtures);}catch(Throwable $error){
            $exitCode=1;fwrite(STDERR,'Fixture cleanup failed: '.get_class($error).'. Retained fixture IDs identify the affected records.'.PHP_EOL);
        }
    }
}
fwrite(STDOUT,'Retained fixture references: '.json_encode($fixtures,JSON_THROW_ON_ERROR).PHP_EOL);
exit($exitCode);
