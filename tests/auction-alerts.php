<?php
declare(strict_types=1);

/** Fixture-only alert integration/concurrency checks; never creates a schema or deletes history. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('BIDSQUARE_CONCURRENCY_HELPERS_ONLY', true);
require __DIR__ . '/concurrency-marketplace.php';

use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Services\AuctionService;
use BidSquare\Services\CategoryService;

final class AlertInsertFailure extends PDOException {}
final class AlertFaultStatement extends PDOStatement
{
    public static $inserts = 0;
    protected function __construct() {}
    public function execute(?array $params = null): bool
    {
        if (strpos($this->queryString, 'INSERT INTO notifications ') === 0 && ++self::$inserts === 2) {
            throw new AlertInsertFailure('Intentional fixture notification failure.');
        }
        return parent::execute($params);
    }
}

function alertOne(Database $database, int $auction): int
{
    $method = new ReflectionMethod(AuctionService::class, 'notifyEndingSoonAuctionOnce');
    $method->setAccessible(true);
    return $method->invoke(new AuctionService($database), $auction);
}

function alertCount(PDO $pdo, int $auction, ?int $user = null): int
{
    return (int)Store::one($pdo, 'SELECT COUNT(*) AS n FROM notifications WHERE type="auction_ending_soon" '
        .'AND JSON_UNQUOTE(JSON_EXTRACT(payload,\'$.auction_id\'))=?'.($user===null?'':' AND user_id=?'),
        $user===null?array((string)$auction):array((string)$auction,$user))['n'];
}

function alertFixture(PDO $pdo, array &$fixtures, int $seconds = 1800): array
{
    $index=count($fixtures['auctions'])+1;
    Store::statement($pdo,'INSERT INTO products (seller_id,category_id,title,description,condition_label,purchase_type,status,price,stock_on_hand,reserved_quantity,delivery_option,created_at,updated_at) VALUES (?,?,?,?,"New","auction","approved",NULL,1,0,"delivery",UTC_TIMESTAMP(),UTC_TIMESTAMP())',
        array($fixtures['seller'],$fixtures['child'],'Alert fixture '.$index.' '.$fixtures['marker'],'Synthetic auction alert verification fixture.'));
    $product=(int)$pdo->lastInsertId();
    Store::statement($pdo,'INSERT INTO auctions (product_id,starts_at,ends_at,starting_price,current_price,minimum_increment,status,created_at,updated_at) VALUES (?,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP()),"100.00","100.00","10.00","active",UTC_TIMESTAMP(),UTC_TIMESTAMP())',array($product,$seconds));
    $auction=(int)$pdo->lastInsertId();
    $fixtures['auctions'][]=$auction; $fixtures['products'][]=$product;
    return array('auction'=>$auction,'product'=>$product);
}

function alertWatch(PDO $pdo, array $item, int $user): void
{
    Store::statement($pdo,'INSERT INTO watchlist (user_id,product_id,created_at) VALUES (?,?,UTC_TIMESTAMP())',array($user,$item['product']));
}

/** Equivalent public selector, with no LIMIT, verifies that a global batch cannot target unrelated rows. */
function alertCandidateIds(Database $database, PDO $pdo): array
{
    $categories=array_map('intval',array_column((new CategoryService($database))->publicCategories(),'id'));
    if(!$categories){return array();}
    $predicate=new ReflectionMethod(AuctionService::class,'pendingEndingSoonRecipient'); $predicate->setAccessible(true);
    $pending=$predicate->invoke(null);
    return array_map('intval',array_column(Store::all($pdo,'SELECT a.id FROM auctions a INNER JOIN products p ON p.id=a.product_id '
        .'INNER JOIN users seller ON seller.id=p.seller_id WHERE a.status IN ("scheduled","active") '
        .'AND a.ends_at>UTC_TIMESTAMP() AND a.ends_at<=UTC_TIMESTAMP()+INTERVAL 1 HOUR '
        .'AND p.status="approved" AND p.purchase_type="auction" AND p.delivery_option<>"pickup" '
        .'AND seller.status="active" AND p.category_id IN ('.implode(',',$categories).') '
        .'AND (EXISTS(SELECT 1 FROM watchlist w INNER JOIN users recipient ON recipient.id=w.user_id WHERE w.product_id=p.id AND '.$pending.') '
        .'OR EXISTS(SELECT 1 FROM bids b INNER JOIN users recipient ON recipient.id=b.bidder_id WHERE b.auction_id=a.id AND '.$pending.')) '
        .'ORDER BY a.ends_at,a.id'),'id'));
}

function alertBatch(Database $database, PDO $pdo, array $fixtures, int $limit): ?int
{
    if(array_diff(alertCandidateIds($database,$pdo),$fixtures['auctions'])){return null;}
    return (new AuctionService($database))->notifyEndingSoon($limit);
}

/** Observe all exact worker connections waiting before changing eligibility or releasing the auction. */
function alertBlocked(PDO $pdo, PDO $observer, string $lockSql, array $parameters, array $specs, ?callable $change = null): array
{
    $workers=array(); $pdo->beginTransaction();
    try{
        $lock=$pdo->prepare($lockSql); $lock->execute($parameters); $lock->fetch(PDO::FETCH_ASSOC);
        foreach($specs as $spec){$workers[]=concurrencyLaunch($spec);}
        $until=microtime(true)+8.0;
        do{
            $all=true;
            foreach($workers as &$worker){
                concurrencyPump($worker); $blocked=false;
                if($worker['ready']){
                    $wait=Store::one($observer,'SELECT COUNT(*) AS n FROM information_schema.INNODB_LOCK_WAITS w INNER JOIN information_schema.INNODB_TRX t ON t.trx_id=w.requesting_trx_id WHERE t.trx_mysql_thread_id=?',array($worker['connection_id']));
                    $blocked=(int)$wait['n']>0;
                }
                if(!$blocked&&!concurrencyRunning($worker)){concurrencyFail('Alert worker exited before its observed lock wait.');}
                $all=$all&&$blocked;
            }
            unset($worker); if($all){break;} usleep(20000);
        }while(microtime(true)<$until);
        if(!$all){concurrencyFail('Alert worker lock-wait barrier timed out.');}
        if($change!==null){$change($pdo);}
        $pdo->commit(); $until=microtime(true)+25.0;
        do{
            $running=false;
            foreach($workers as &$worker){concurrencyPump($worker); $running=concurrencyRunning($worker)||$running;}
            unset($worker); if(!$running){break;} usleep(10000);
        }while(microtime(true)<$until);
        if($running){concurrencyFail('Alert workers timed out.');}
        $results=array();
        foreach($workers as &$worker){
            concurrencyPump($worker); concurrencyClose($worker,false);
            if(!is_array($worker['result'])||$worker['exit_code']!==0||$worker['output']!==''){concurrencyFail('Invalid alert worker protocol result.');}
            $results[]=$worker['result'];
        }
        unset($worker); return $results;
    }finally{
        if($pdo->inTransaction()){$pdo->rollBack();}
        foreach($workers as &$worker){concurrencyClose($worker,true);} unset($worker);
    }
}

if($argv!==array($argv[0],'--allow-test-writes')){fwrite(STDERR,"Use --allow-test-writes; no SQL attempted.\n");exit(2);}
$passed=0; $skipped=array(); $exitCode=1;
$fixtures=array('marker'=>'alerts_'.bin2hex(random_bytes(8)),'auctions'=>array(),'products'=>array());
try{
    $config=concurrencyEnvironment(); list($database,$pdo)=concurrencyDatabase($config); concurrencyApprovedSchema($pdo);
    $observer = testObserver($config);
    $fixtures['seller']=concurrencyUser($pdo,$fixtures['marker'],'seller');
    foreach(array('watcher','dual','bidder','late','inactive') as $tag){$fixtures[$tag]=concurrencyUser($pdo,$fixtures['marker'],'buyer',$tag);}
    Store::statement($pdo,'INSERT INTO categories (name,slug,is_active,created_at,updated_at) VALUES (?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())',array('Auction alert fixture '.$fixtures['marker'],$fixtures['marker']));
    $fixtures['parent']=(int)$pdo->lastInsertId();
    Store::statement($pdo,'INSERT INTO categories (parent_id,name,slug,is_active,created_at,updated_at) VALUES (?,?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())',array($fixtures['parent'],'Auction alert child '.$fixtures['marker'],$fixtures['marker'].'_child'));
    $fixtures['child']=(int)$pdo->lastInsertId();

    $batch=array();
    foreach(array(1200,1500,1800) as $seconds){$item=alertFixture($pdo,$fixtures,$seconds); alertWatch($pdo,$item,$fixtures['watcher']);$batch[]=$item;}
    foreach($batch as $index=>$item){
        $sent=alertBatch($database,$pdo,$fixtures,1);
        if($sent===null){$skipped[]='Global batch progression: nonfixture eligible candidates exist.';foreach($batch as $remaining){alertOne($database,$remaining['auction']);}break;}
        concurrencyCheck($sent===1&&alertCount($pdo,$item['auction'])===1,'Batch one advances to eligible auction '.($index+1),$passed);
    }
    $sent=alertBatch($database,$pdo,$fixtures,1);
    if($sent!==null){concurrencyCheck($sent===0,'A fully notified earliest batch does not keep returning recipients',$passed);}

    $item=alertFixture($pdo,$fixtures); alertWatch($pdo,$item,$fixtures['watcher']);alertWatch($pdo,$item,$fixtures['dual']);
    $auctions=new AuctionService($database);$auctions->placeBid($fixtures['dual'],$item['auction'],'110.00');$auctions->placeBid($fixtures['bidder'],$item['auction'],'120.00');
    concurrencyCheck(alertOne($database,$item['auction'])===3&&alertCount($pdo,$item['auction'])===3&&alertCount($pdo,$item['auction'],$fixtures['dual'])===1,'Watcher/bidder union delivers once to each of three recipients',$passed);
    $payload=Store::one($pdo,'SELECT payload FROM notifications WHERE user_id=? AND type="auction_ending_soon" AND JSON_UNQUOTE(JSON_EXTRACT(payload,\'$.auction_id\'))=?',array($fixtures['watcher'],(string)$item['auction']));
    $decoded=json_decode($payload['payload'],true);$end=Store::one($pdo,'SELECT ends_at FROM auctions WHERE id=?',array($item['auction']));
    concurrencyCheck((int)$decoded['product_id']===$item['product']&&$decoded['ends_at']===$end['ends_at'],'Alert payload snapshots the correct product and UTC end',$passed);
    Store::statement($pdo,'UPDATE notifications SET read_at=UTC_TIMESTAMP() WHERE user_id=? AND type="auction_ending_soon" AND JSON_UNQUOTE(JSON_EXTRACT(payload,\'$.auction_id\'))=?',array($fixtures['watcher'],(string)$item['auction']));
    concurrencyCheck(alertOne($database,$item['auction'])===0&&alertCount($pdo,$item['auction'])===3,'Replay and reading an alert never cause redelivery',$passed);
    alertWatch($pdo,$item,$fixtures['late']);
    concurrencyCheck(alertOne($database,$item['auction'])===1&&alertCount($pdo,$item['auction'],$fixtures['late'])===1,'A late watcher receives one alert without duplicating the original audience',$passed);

    $inactive=alertFixture($pdo,$fixtures);alertWatch($pdo,$inactive,$fixtures['inactive']);alertWatch($pdo,$inactive,$fixtures['watcher']);
    Store::statement($pdo,'UPDATE users SET status="suspended" WHERE id=?',array($fixtures['inactive']));
    concurrencyCheck(alertOne($database,$inactive['auction'])===1&&alertCount($pdo,$inactive['auction'],$fixtures['inactive'])===0,'An inactive recipient is excluded while an active watcher receives an alert',$passed);

    $blocked=alertFixture($pdo,$fixtures);alertWatch($pdo,$blocked,$fixtures['watcher']);
    $assertExcluded=static function(string $label)use($database,$pdo,$blocked,&$passed):void{
        concurrencyCheck(!in_array($blocked['auction'],alertCandidateIds($database,$pdo),true)&&alertOne($database,$blocked['auction'])===0&&alertCount($pdo,$blocked['auction'])===0,$label,$passed);
    };
    foreach(array('draft','pending_review','rejected','suspended','archived') as $status){Store::statement($pdo,'UPDATE products SET status=? WHERE id=?',array($status,$blocked['product']));$assertExcluded('Nonpublic product status '.$status.' is excluded from selection and delivery');}
    Store::statement($pdo,'UPDATE products SET status="approved" WHERE id=?',array($blocked['product']));
    foreach(array('cancelled','unsold','awaiting_payment','sold','ended') as $status){Store::statement($pdo,'UPDATE auctions SET status=?,finalized_at=UTC_TIMESTAMP() WHERE id=?',array($status,$blocked['auction']));$assertExcluded('Terminal auction status '.$status.' is excluded from selection and delivery');}
    Store::statement($pdo,'UPDATE auctions SET status="active",finalized_at=NULL,ends_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?',array($blocked['auction']));$assertExcluded('An already ended auction receives no ending-soon alert');
    Store::statement($pdo,'UPDATE auctions SET ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 2 HOUR) WHERE id=?',array($blocked['auction']));$assertExcluded('An auction beyond the one-hour window receives no alert');
    Store::statement($pdo,'UPDATE auctions SET ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE) WHERE id=?',array($blocked['auction']));
    Store::statement($pdo,'UPDATE products SET delivery_option="pickup" WHERE id=?',array($blocked['product']));$assertExcluded('Legacy pickup-only auction is excluded');
    Store::statement($pdo,'UPDATE products SET delivery_option="delivery" WHERE id=?',array($blocked['product']));
    foreach(array('suspended','deactivated') as $status){Store::statement($pdo,'UPDATE users SET status=? WHERE id=?',array($status,$fixtures['seller']));$assertExcluded('Seller status '.$status.' suppresses alerts');}
    Store::statement($pdo,'UPDATE users SET status="active" WHERE id=?',array($fixtures['seller']));
    foreach(array('child','parent') as $level){Store::statement($pdo,'UPDATE categories SET is_active=0 WHERE id=?',array($fixtures[$level]));$assertExcluded('Inactive '.$level.' category suppresses selection and delivery');Store::statement($pdo,'UPDATE categories SET is_active=1 WHERE id=?',array($fixtures[$level]));}
    Store::statement($pdo,'UPDATE auctions SET status="scheduled",starts_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE) WHERE id=?',array($blocked['auction']));
    concurrencyCheck(alertOne($database,$blocked['auction'])===1,'Scheduled auction inside the ending window may notify before starting',$passed);

    $race=alertFixture($pdo,$fixtures);alertWatch($pdo,$race,$fixtures['watcher']);
    alertOne($database,$race['auction']);
    Store::statement($pdo,'UPDATE notifications SET read_at=UTC_TIMESTAMP() WHERE user_id=? AND type="auction_ending_soon" AND JSON_UNQUOTE(JSON_EXTRACT(payload,\'$.auction_id\'))=?',array($fixtures['watcher'],(string)$race['auction']));
    alertWatch($pdo,$race,$fixtures['dual']);alertWatch($pdo,$race,$fixtures['late']);$auctions->placeBid($fixtures['dual'],$race['auction'],'110.00');
    $results=alertBlocked($pdo,$observer,'SELECT id FROM auctions WHERE id=? FOR UPDATE',array($race['auction']),array(array('action'=>'alert','id'=>$race['auction']),array('action'=>'alert','id'=>$race['auction'])));
    $sum=0;foreach($results as $result){if(empty($result['ok'])){concurrencyFail('Concurrent alert caller rejected.');}$sum+=(int)$result['value'];}
    concurrencyCheck($sum===2&&alertCount($pdo,$race['auction'])===3&&alertCount($pdo,$race['auction'],$fixtures['dual'])===1,'Observed concurrent alert callers deduplicate pending dual-role users and already-read alerts',$passed);

    foreach(array('product','seller','category','status','window') as $change){
        $recheck=alertFixture($pdo,$fixtures);alertWatch($pdo,$recheck,$fixtures['watcher']);
        $results=alertBlocked($pdo,$observer,'SELECT id FROM auctions WHERE id=? FOR UPDATE',array($recheck['auction']),array(array('action'=>'alert','id'=>$recheck['auction'])),
            static function(PDO $locked)use($change,$recheck,$fixtures):void{
                if($change==='product'){Store::statement($locked,'UPDATE products SET status="archived" WHERE id=?',array($recheck['product']));}
                elseif($change==='seller'){Store::statement($locked,'UPDATE users SET status="suspended" WHERE id=?',array($fixtures['seller']));}
                elseif($change==='category'){Store::statement($locked,'UPDATE categories SET is_active=0 WHERE id=?',array($fixtures['parent']));}
                elseif($change==='status'){Store::statement($locked,'UPDATE auctions SET status="cancelled",finalized_at=UTC_TIMESTAMP() WHERE id=?',array($recheck['auction']));}
                else{Store::statement($locked,'UPDATE auctions SET ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 2 HOUR) WHERE id=?',array($recheck['auction']));}
            });
        concurrencyCheck(!empty($results[0]['ok'])&&$results[0]['value']===0&&alertCount($pdo,$recheck['auction'])===0,'Locked alert delivery rechecks changed '.$change.' eligibility',$passed);
        Store::statement($pdo,'UPDATE users SET status="active" WHERE id=?',array($fixtures['seller']));
        Store::statement($pdo,'UPDATE categories SET is_active=1 WHERE id=?',array($fixtures['parent']));
    }

    $late=alertFixture($pdo,$fixtures,8);alertWatch($pdo,$late,$fixtures['late']);
    $ends=Store::one($pdo,'SELECT ends_at FROM auctions WHERE id=?',array($late['auction']))['ends_at'];
    $result=concurrencyDeadlineWait($pdo,$observer,'SELECT id FROM users WHERE id=? FOR UPDATE',array($fixtures['late']),array('action'=>'alert','id'=>$late['auction']),$ends);
    concurrencyCheck(!empty($result['ok'])&&$result['value']===0&&alertCount($pdo,$late['auction'])===0,'Recipient lock wait crossing auction end suppresses late delivery',$passed);

    $rollback=alertFixture($pdo,$fixtures);alertWatch($pdo,$rollback,$fixtures['watcher']);alertWatch($pdo,$rollback,$fixtures['dual']);
    $statementClass=$pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);$injected=false;
    try{$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,array(AlertFaultStatement::class,array()));alertOne($database,$rollback['auction']);}
    catch(AlertInsertFailure $error){$injected=true;}
    finally{$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,$statementClass);}
    concurrencyCheck($injected&&!$pdo->inTransaction()&&alertCount($pdo,$rollback['auction'])===0,'An injected second-recipient failure rolls back the first notification',$passed);
    concurrencyCheck(alertOne($database,$rollback['auction'])===2&&alertCount($pdo,$rollback['auction'])===2,'Retry after rollback delivers exactly once to both recipients',$passed);
    $exitCode=0;
}catch(Throwable $error){
    $message=$error instanceof ConcurrencyAssertionFailure?$error->getMessage():'Configuration and database details withheld.';
    fwrite(STDERR,'Alert checks stopped: '.get_class($error).': '.$message.PHP_EOL);
}finally{
    if(isset($pdo)&&$pdo instanceof PDO){
        if($pdo->inTransaction()){$pdo->rollBack();}
        try{
            foreach($fixtures['auctions'] as $id){Store::statement($pdo,'UPDATE auctions SET status="cancelled",finalized_at=COALESCE(finalized_at,UTC_TIMESTAMP()) WHERE id=? AND status IN ("active","scheduled")',array($id));}
            foreach($fixtures['products'] as $id){Store::statement($pdo,'UPDATE products SET status="archived" WHERE id=?',array($id));}
            foreach(array('child','parent') as $level){if(isset($fixtures[$level])){Store::statement($pdo,'UPDATE categories SET is_active=0 WHERE id=?',array($fixtures[$level]));}}
        }catch(Throwable $cleanup){$exitCode=1;fwrite(STDERR,'Alert fixture cleanup failed: '.get_class($cleanup).PHP_EOL);}
    }
}
fwrite(STDOUT,'Alert checks: '.$passed.' passed; '.count($skipped).' skipped.'.PHP_EOL);
foreach(array_unique($skipped) as $reason){fwrite(STDOUT,'SKIP: '.$reason.PHP_EOL);}
fwrite(STDOUT,'Retained alert fixtures: '.json_encode($fixtures,JSON_THROW_ON_ERROR).PHP_EOL);
exit($exitCode);
