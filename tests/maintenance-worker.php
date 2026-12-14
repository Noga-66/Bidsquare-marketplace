<?php
declare(strict_types=1);

/** Operational CLI checks, with no scheduler changes or lifecycle changes to preexisting rows. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('BIDSQUARE_CONCURRENCY_HELPERS_ONLY',true);
require __DIR__.'/concurrency-marketplace.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Services\AuctionService;
use BidSquare\Services\CategoryService;
use BidSquare\Services\OrderService;
use BidSquare\Services\ProductListingService;

/** One-minute margin prevents preexisting records entering any worker stage during this short run. */
function workerUnrelatedCandidates(Database $database,PDO $pdo,array $fixtures):bool
{
    $auctionIds=$fixtures['auctions']??array();$orderIds=isset($fixtures['order'])?array($fixtures['order']):array();
    $dueAuctions=array_map('intval',array_column(Store::all($pdo,'SELECT id FROM auctions WHERE status IN ("scheduled","active") AND ends_at<=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 MINUTE)'),'id'));
    $dueOrders=array_map('intval',array_column(Store::all($pdo,'SELECT id FROM orders WHERE status="pending_payment" AND payment_deadline_at<=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 MINUTE)'),'id'));
    if(array_diff($dueAuctions,$auctionIds)||array_diff($dueOrders,$orderIds)){return true;}
    $categories=array_map('intval',array_column((new CategoryService($database))->publicCategories(),'id'));
    if(!$categories){return false;}
    $method=new ReflectionMethod(AuctionService::class,'pendingEndingSoonRecipient');$method->setAccessible(true);$pending=$method->invoke(null);
    $alerts=array_map('intval',array_column(Store::all($pdo,'SELECT a.id FROM auctions a INNER JOIN products p ON p.id=a.product_id '
        .'INNER JOIN users seller ON seller.id=p.seller_id WHERE a.status IN ("scheduled","active") AND a.ends_at>UTC_TIMESTAMP() '
        .'AND a.ends_at<=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 61 MINUTE) AND p.status="approved" AND p.purchase_type="auction" '
        .'AND p.delivery_option<>"pickup" AND seller.status="active" AND p.category_id IN ('.implode(',',$categories).') '
        .'AND (EXISTS(SELECT 1 FROM watchlist w INNER JOIN users recipient ON recipient.id=w.user_id WHERE w.product_id=p.id AND '.$pending.') '
        .'OR EXISTS(SELECT 1 FROM bids b INNER JOIN users recipient ON recipient.id=b.bidder_id WHERE b.auction_id=a.id AND '.$pending.'))'),'id'));
    return (bool)array_diff($alerts,$auctionIds);
}

function workerCommand(array $arguments): array
{
    $pipes=array();$process=proc_open(array_merge(array(PHP_BINARY,'-d','max_execution_time=25',dirname(__DIR__).'/bin/maintenance.php'),$arguments),
        array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,dirname(__DIR__),null,array('bypass_shell'=>true));
    if(!is_resource($process)){throw new RuntimeException('Could not launch owned maintenance process.');}
    fclose($pipes[0]);
    try{
        $output=stream_get_contents($pipes[1],4097);$errors=stream_get_contents($pipes[2],4097);
        if(!is_string($output)||!is_string($errors)||strlen($output)>4096||strlen($errors)>4096){throw new RuntimeException('Worker output exceeded its bound.');}
    }finally{fclose($pipes[1]);fclose($pipes[2]);}
    $exit=proc_close($process);return array('exit'=>$exit,'output'=>$output,'errors'=>$errors);
}

function workerCheck(bool $condition,string $message,int &$passed):void
{
    if(!$condition){throw new RuntimeException($message);}$passed++;fwrite(STDOUT,'PASS: '.$message.PHP_EOL);
}

if($argv!==array($argv[0],'--allow-test-writes')){fwrite(STDERR,"Use --allow-test-writes; no SQL attempted.\n");exit(2);}
$passed=0;$exit=1;$lockHeld=false;$fullRun=false;$skipped=false;
$fixtures=array('marker'=>'worker_'.bin2hex(random_bytes(8)),'auctions'=>array(),'products'=>array());
try{
    Environment::load(dirname(__DIR__).'/.env');$config=AppConfig::fromEnvironment();
    if($config->environment()!=='test'||!preg_match('/\A[a-zA-Z0-9_]+_test\z/',$config->databaseName())
        ||!in_array($config->databaseHost(),array('localhost','127.0.0.1'),true)){throw new RuntimeException('Dedicated local test environment required.');}
    $database=Database::getInstance($config,new Logger(dirname(__DIR__).'/storage/logs'));$pdo=$database->connect();
    if((string)$pdo->query('SELECT DATABASE()')->fetchColumn()!==$config->databaseName()){throw new RuntimeException('Unexpected selected database.');}
    concurrencyApprovedSchema($pdo);
    foreach(array('--batch=0','--batch=201','--unknown') as $argument){$result=workerCommand(array($argument));workerCheck($result['exit']===2,'Maintenance rejects '.$argument.' without operational work',$passed);}
    $result=workerCommand(array('--help'));workerCheck($result['exit']===0&&strpos($result['output'],'Usage:')!==false,'Maintenance help exits without processing records',$passed);
    $lockName='bidsquare:maintenance:'.substr(hash('sha256',strtolower($config->databaseName())),0,40);
    $acquire=$pdo->prepare('SELECT GET_LOCK(?,0)');$acquire->execute(array($lockName));
    if((string)$acquire->fetchColumn()!=='1'){throw new RuntimeException('Another worker owns the test coordination lock.');}$lockHeld=true;
    $result=workerCommand(array('--batch=1'));$payload=json_decode($result['output'],true);
    workerCheck($result['exit']===0&&$result['errors']===''&&is_array($payload)&&$payload===array('status'=>'skipped','reason'=>'worker_already_running'),
        'A second maintenance process skips safely while its database lock is held',$passed);
    $release=$pdo->prepare('SELECT RELEASE_LOCK(?)');$release->execute(array($lockName));
    workerCheck((string)$release->fetchColumn()==='1','Parent releases only its own maintenance advisory lock',$passed);$lockHeld=false;
    if(workerUnrelatedCandidates($database,$pdo,$fixtures)){
        $skipped=true;fwrite(STDOUT,'SKIP: An unrelated auction, order or alert recipient could enter the worker during the guarded time window.'.PHP_EOL);
    }else{
        $seller=concurrencyUser($pdo,$fixtures['marker'],'seller');$buyer=concurrencyUser($pdo,$fixtures['marker'],'buyer');$admin=concurrencyUser($pdo,$fixtures['marker'],'admin');
        $fixtures['users']=array('seller'=>$seller,'buyer'=>$buyer,'admin'=>$admin);
        Store::statement($pdo,'INSERT INTO categories (name,slug,is_active,created_at,updated_at) VALUES (?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())',array('Worker fixture '.$fixtures['marker'],$fixtures['marker']));
        $category=(int)$pdo->lastInsertId();$fixtures['category']=$category;
        Store::statement($pdo,'INSERT INTO delivery_regions (name,fee,is_active,updated_at) VALUES (?,"25.00",1,UTC_TIMESTAMP())',array('Worker Egypt '.$fixtures['marker']));
        $region=(int)$pdo->lastInsertId();$fixtures['region']=$region;
        $products=new ProductListingService($database);$auctions=new AuctionService($database);$orders=new OrderService($database);
        $fixed=concurrencyFixed($products,$seller,$admin,$category,$fixtures['marker'],'worker-expiry',1);$fixtures['products'][]=$fixed;
        $order=$orders->checkout($buyer,array('recipient_name'=>'Worker Buyer','phone'=>'01000000000','region_id'=>(string)$region,'address'=>'Marked worker fixture address, Cairo, Egypt.','quantities'=>array($fixed=>'1')));$fixtures['order']=$order;
        Store::statement($pdo,'UPDATE orders SET payment_deadline_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?',array($order));
        Store::statement($pdo,'UPDATE stock_reservations SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE order_id=?',array($order));
        $dueAuction=concurrencyAuction($products,$auctions,$pdo,$seller,$admin,$category,$fixtures['marker'],'worker-finalize');$fixtures['auctions'][]=$dueAuction;
        $dueProduct=(int)Store::one($pdo,'SELECT product_id FROM auctions WHERE id=?',array($dueAuction))['product_id'];$fixtures['products'][]=$dueProduct;
        Store::statement($pdo,'UPDATE auctions SET ends_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?',array($dueAuction));
        $alertAuction=concurrencyAuction($products,$auctions,$pdo,$seller,$admin,$category,$fixtures['marker'],'worker-alert');$fixtures['auctions'][]=$alertAuction;
        $alertProduct=(int)Store::one($pdo,'SELECT product_id FROM auctions WHERE id=?',array($alertAuction))['product_id'];$fixtures['products'][]=$alertProduct;
        Store::statement($pdo,'UPDATE auctions SET ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE) WHERE id=?',array($alertAuction));
        Store::statement($pdo,'INSERT INTO watchlist (user_id,product_id,created_at) VALUES (?,?,UTC_TIMESTAMP())',array($buyer,$alertProduct));
        if(workerUnrelatedCandidates($database,$pdo,$fixtures)){
            $skipped=true;fwrite(STDOUT,'SKIP: An unrelated lifecycle candidate appeared during setup; full worker was not invoked.'.PHP_EOL);
        }else{
            $result=workerCommand(array('--batch=10'));$payload=json_decode($result['output'],true);
            workerCheck($result['exit']===0&&$result['errors']===''&&is_array($payload)&&$payload===array('status'=>'completed','auctions_finalized'=>1,'orders_expired'=>1,'ending_soon_alerts'=>1,'failed_stages'=>array()),'Full maintenance process finalizes, expires and alerts exactly one marked fixture each',$passed);$fullRun=true;
            $auctionRow=Store::one($pdo,'SELECT status,finalized_at FROM auctions WHERE id=?',array($dueAuction));
            workerCheck($auctionRow['status']==='unsold'&&$auctionRow['finalized_at']!==null,'Worker finalizes the no-bid fixture as unsold',$passed);
            $orderRow=Store::one($pdo,'SELECT status FROM orders WHERE id=?',array($order));$stock=Store::one($pdo,'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?',array($fixed));
            $reservation=Store::one($pdo,'SELECT status FROM stock_reservations WHERE order_id=?',array($order));
            workerCheck($orderRow['status']==='expired'&&(int)$stock['stock_on_hand']===1&&(int)$stock['reserved_quantity']===0&&$reservation['status']==='released','Worker expiry releases the marked reservation without consuming stock',$passed);
            $alertCount=(int)Store::one($pdo,'SELECT COUNT(*) AS n FROM notifications WHERE user_id=? AND type="auction_ending_soon" AND JSON_UNQUOTE(JSON_EXTRACT(payload,\'$.auction_id\'))=?',array($buyer,(string)$alertAuction))['n'];
            workerCheck($alertCount===1,'Worker records one ending-soon notification for its marked watcher',$passed);
            if(workerUnrelatedCandidates($database,$pdo,$fixtures)){throw new RuntimeException('Unrelated candidate appeared before worker replay.');}
            $result=workerCommand(array('--batch=10'));$payload=json_decode($result['output'],true);
            workerCheck($result['exit']===0&&$result['errors']===''&&is_array($payload)&&$payload===array('status'=>'completed','auctions_finalized'=>0,'orders_expired'=>0,'ending_soon_alerts'=>0,'failed_stages'=>array()),'Repeating full maintenance is idempotent after all three fixture stages',$passed);
        }
    }
    $exit=0;
}catch(Throwable $error){fwrite(STDERR,'Maintenance checks stopped: '.get_class($error).'. Configuration and database details withheld.'.PHP_EOL);}
finally{
    if($lockHeld){try{$release=$pdo->prepare('SELECT RELEASE_LOCK(?)');$release->execute(array($lockName));}catch(Throwable $error){$exit=1;}}
    if(isset($pdo)&&$pdo instanceof PDO){
        try{
            if($pdo->inTransaction()){$pdo->rollBack();}
            if(isset($fixtures['order'])){(new OrderService($database))->expireOne($fixtures['order']);}
            foreach($fixtures['auctions'] as $id){Store::statement($pdo,'UPDATE auctions SET status="cancelled",finalized_at=COALESCE(finalized_at,UTC_TIMESTAMP()) WHERE id=? AND status IN ("active","scheduled")',array($id));}
            foreach($fixtures['products'] as $id){Store::statement($pdo,'UPDATE products SET status="archived" WHERE id=?',array($id));}
            if(isset($fixtures['category'])){Store::statement($pdo,'UPDATE categories SET is_active=0 WHERE id=?',array($fixtures['category']));}
            if(isset($fixtures['region'])){Store::statement($pdo,'UPDATE delivery_regions SET is_active=0 WHERE id=? AND name=?',array($fixtures['region'],'Worker Egypt '.$fixtures['marker']));}
        }catch(Throwable $error){$exit=1;fwrite(STDERR,'Marked worker fixture cleanup failed.'.PHP_EOL);}
    }
}
fwrite(STDOUT,'Maintenance checks: '.$passed.' passed; full lifecycle '.($fullRun?'executed':($skipped?'safely skipped':'not reached')).'.'.PHP_EOL);
fwrite(STDOUT,'Retained worker fixtures: '.json_encode($fixtures,JSON_THROW_ON_ERROR).PHP_EOL);exit($exit);
