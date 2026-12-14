<?php
declare(strict_types=1);

/**
 * Bounded, fixture-only concurrency checks for BidSquare's transactional services.
 *
 * Parent mode: php tests/concurrency-marketplace.php --allow-test-writes
 * Worker mode is an internal child-process protocol. Workers use independent PDO
 * connections and never write files. This script never creates/migrates/drops/
 * truncates databases and never deletes financial or audit history.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';
require_once __DIR__ . '/fixtures/observer.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Services\AuctionService;
use BidSquare\Services\CommunityService;
use BidSquare\Services\DisputeService;
use BidSquare\Services\OrderService;
use BidSquare\Services\ProductListingService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

final class ConcurrencyAssertionFailure extends RuntimeException {}

function concurrencyFail(string $message): void
{
    throw new ConcurrencyAssertionFailure($message);
}

function concurrencyCheck(bool $condition, string $message, int &$passed): void
{
    if (!$condition) { concurrencyFail($message); }
    $passed++;
    fwrite(STDOUT, 'PASS: ' . $message . PHP_EOL);
}

function concurrencyWorkerPayload(): array
{
    // Private, bounded parent/child protocol: payment keys never enter process arguments.
    $input = stream_get_contents(STDIN, 16385);
    if (!is_string($input) || strlen($input) > 16384) {
        concurrencyFail('Invalid concurrency worker payload.');
    }
    $payload = json_decode($input, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) { concurrencyFail('Invalid concurrency worker payload.'); }
    return $payload;
}

function concurrencyEnvironment(): AppConfig
{
    Environment::load(dirname(__DIR__) . '/.env');
    $config = AppConfig::fromEnvironment();
    if ($config->environment() !== 'test' || !preg_match('/\A[a-zA-Z0-9_]+_test\z/', $config->databaseName())
        || !in_array($config->databaseHost(), array('127.0.0.1', 'localhost'), true)) {
        concurrencyFail('Refused: use APP_ENV=test and the configured credentials for a local dedicated *_test database.');
    }
    return $config;
}

function concurrencyDatabase(AppConfig $config): array
{
    $logger = new Logger(dirname(__DIR__) . '/storage/logs', $config->logRetentionDays());
    $database = Database::getInstance($config, $logger);
    $pdo = $database->connect();
    $selected = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($selected !== $config->databaseName()) { concurrencyFail('Connected database differs from configured dedicated test database.'); }
    return array($database, $pdo);
}

function concurrencySend($channel, array $message): void
{
    $payload = json_encode($message, JSON_THROW_ON_ERROR) . "\n";
    $offset = 0;
    while ($offset < strlen($payload)) {
        $written = fwrite($channel, substr($payload, $offset));
        if ($written === false || $written === 0) { concurrencyFail('Concurrency protocol write failed.'); }
        $offset += $written;
    }
    fflush($channel);
}

function concurrencyWorker(array $options, $channel): void
{
    $action = isset($options['action']) && is_string($options['action']) ? $options['action'] : '';
    if (!in_array($action, array('bid', 'finalize', 'checkout', 'pay', 'expire', 'ship', 'review', 'case_claim', 'case_message', 'address', 'alert', 'auction_create', 'auction_update', 'archive'), true)) {
        concurrencyFail('Unknown concurrency worker action.');
    }
    $config = concurrencyEnvironment();
    list($database, $pdo) = concurrencyDatabase($config);
    // Parent waits for this line while holding the contested row lock.
    concurrencySend($channel, array('type' => 'ready', 'nonce' => $options['nonce'],
        'connection_id' => (int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn()));
    $value = null;
    switch ($action) {
        case 'auction_create':
        case 'auction_update':
            $service = new AuctionService($database);
            $input = array('starts_at'=>(string)$options['starts_at'], 'ends_at'=>(string)$options['ends_at'],
                'starting_price'=>'100.00', 'minimum_increment'=>'10.00');
            if ($action === 'auction_create') {
                $value = $service->createAuction((int)$options['user'], (int)$options['id'], $input);
            } else {
                $service->updateScheduledAuction((int)$options['user'], (int)$options['id'], $input);
                $value = 'updated';
            }
            break;
        case 'archive':
            (new ProductListingService($database))->archive((int)$options['user'], (int)$options['id']);
            $value = 'archived';
            break;
        case 'bid':
            $value = (new AuctionService($database))->placeBid((int)$options['user'], (int)$options['id'], (string)$options['amount']);
            $value = 'accepted';
            break;
        case 'finalize':
            $value = (new AuctionService($database))->finalizeIfDue((int)$options['id']);
            break;
        case 'checkout':
            $order = (new OrderService($database))->checkout((int)$options['user'], array(
                'recipient_name' => 'Concurrency Buyer', 'phone' => '01000000000',
                'region_id' => (string)$options['region'], 'address' => 'Concurrency fixture address, Cairo, Egypt.',
                'quantities' => array((int)$options['product'] => '1'),
            ));
            $value = $order;
            break;
        case 'pay':
            $value = (new OrderService($database))->pay((int)$options['user'], (int)$options['id'], (string)$options['key'], (string)($options['outcome'] ?? 'success'));
            break;
        case 'expire':
            $value = (new OrderService($database))->expireOne((int)$options['id']);
            break;
        case 'ship':
            (new OrderService($database))->ship((int)$options['user'], (int)$options['id'], array(
                'carrier' => (string)$options['carrier'], 'tracking_number' => (string)$options['tracking'],
            ));
            $value = 'shipped';
            break;
        case 'review':
            (new CommunityService($database))->review((int)$options['user'], (int)$options['id'], array(
                'rating' => '5', 'body' => 'Concurrent fixture review retained for verification.',
            ));
            $value = 'reviewed';
            break;
        case 'case_claim':
            (new DisputeService($database))->claim((int)$options['user'], (int)$options['id']);
            $value = 'claimed';
            break;
        case 'case_message':
            $value = (new DisputeService($database))->message((int)$options['user'], (int)$options['id'], array(
                'body' => (string)$options['body'],
            ));
            break;
        case 'address':
            (new OrderService($database))->confirmAuctionAddress((int)$options['user'], (int)$options['id'], array(
                'recipient_name'=>'Deadline Buyer','phone'=>'01000000000','region_id'=>(string)$options['region'],
                'address'=>'Marked deadline fixture address, Cairo, Egypt.',
            ));
            $value = 'confirmed';
            break;
        case 'alert':
            $method = new ReflectionMethod(AuctionService::class, 'notifyEndingSoonAuctionOnce');
            $method->setAccessible(true);
            $retry = new ReflectionMethod(AuctionService::class, 'retryTransaction');
            $retry->setAccessible(true);
            $service = new AuctionService($database);
            $value = $retry->invoke(null, static function () use ($method, $service, $options): int {
                return $method->invoke($service, (int)$options['id']);
            });
            break;
    }
    // Keep protocol output data-only and never echo configuration or exception details in a worker success.
    concurrencySend($channel, array('type' => 'result', 'ok' => true, 'value' => $value));
    unset($pdo);
}

function concurrencyLaunch(array $spec): array
{
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if ($listener === false) { concurrencyFail('Could not open a loopback concurrency channel.'); }
    stream_set_blocking($listener, false);
    $spec['endpoint'] = stream_socket_get_name($listener, false);
    $spec['nonce'] = bin2hex(random_bytes(32));
    $payload = json_encode($spec, JSON_THROW_ON_ERROR);
    if (strlen($payload) > 16384) { fclose($listener); concurrencyFail('Concurrency worker payload exceeds its bound.'); }
    $pipes = array();
    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(array(PHP_BINARY, __FILE__, '--worker'), array(
        0 => array('pipe', 'r'), 1 => array('file', $nullDevice, 'w'), 2 => array('file', $nullDevice, 'w'),
    ), $pipes, dirname(__DIR__), null, array('bypass_shell' => true, 'blocking_pipes' => false));
    if (!is_resource($process)) { fclose($listener); concurrencyFail('Could not launch a concurrency worker process.'); }
    $worker = array('process' => $process, 'pipes' => $pipes, 'listener' => $listener, 'channel' => null,
        'nonce' => $spec['nonce'], 'output' => '', 'result' => null, 'ready' => false, 'exit_code' => null);
    try {
        // The bounded payload fits in a pipe buffer; closing stdin signals a complete request.
        $written = fwrite($worker['pipes'][0], $payload);
        fclose($worker['pipes'][0]); unset($worker['pipes'][0]);
        if ($written !== strlen($payload)) { concurrencyFail('Could not send the concurrency worker payload.'); }
        return $worker;
    } catch (Throwable $error) {
        concurrencyClose($worker, true);
        throw $error;
    }
}

function concurrencyPump(array &$worker): void
{
    if (!is_resource($worker['channel'])) {
        $channel = @stream_socket_accept($worker['listener'], 0);
        if ($channel === false) { return; }
        stream_set_blocking($channel, false);
        $worker['channel'] = $channel;
        fclose($worker['listener']); $worker['listener'] = null;
    }
    $chunk = fread($worker['channel'], 8192);
    if (is_string($chunk) && $chunk !== '') {
        $worker['output'] .= $chunk;
        if (strlen($worker['output']) > 65536) { concurrencyFail('Concurrency worker output exceeded its bound.'); }
    }
    while (($newline = strpos($worker['output'], "\n")) !== false) {
        $line = substr($worker['output'], 0, $newline);
        $worker['output'] = substr($worker['output'], $newline + 1);
        $message = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($message)) { concurrencyFail('Concurrency worker returned an invalid message.'); }
        if (($message['type'] ?? '') === 'ready') {
            if (!isset($message['nonce']) || !is_string($message['nonce']) || !hash_equals($worker['nonce'], $message['nonce'])) {
                concurrencyFail('Concurrency worker authentication failed.');
            }
            $worker['ready'] = true;
            $worker['connection_id'] = (int)($message['connection_id'] ?? 0);
        } elseif (($message['type'] ?? '') === 'result' && $worker['ready']) {
            $worker['result'] = $message;
        } else { concurrencyFail('Concurrency worker protocol order was invalid.'); }
    }
}

function concurrencyRunning(array &$worker): bool
{
    $status = proc_get_status($worker['process']);
    if (!$status['running'] && (int)$status['exitcode'] >= 0) { $worker['exit_code'] = (int)$status['exitcode']; }
    return (bool)$status['running'];
}

function concurrencyClose(array &$worker, bool $terminate): void
{
    if (is_resource($worker['process']) && $terminate) {
        proc_terminate($worker['process']);
        $deadline = microtime(true) + 2.0;
        while (concurrencyRunning($worker) && microtime(true) < $deadline) { usleep(10000); }
        if (concurrencyRunning($worker)) { proc_terminate($worker['process'], 9); }
    }
    foreach ($worker['pipes'] as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
    $worker['pipes'] = array();
    foreach (array('channel', 'listener') as $field) {
        if (is_resource($worker[$field])) { fclose($worker[$field]); }
        $worker[$field] = null;
    }
    if (is_resource($worker['process'])) {
        $exit = proc_close($worker['process']);
        if ($worker['exit_code'] === null) { $worker['exit_code'] = $exit; }
    }
    $worker['process'] = null;
}

/** Start workers together and release a parent-held row lock only after all are ready. */
function concurrencyRace(PDO $pdo, string $lockSql, array $lockParameters, array $specs): array
{
    if (count($specs) < 2 || count($specs) > 4) { concurrencyFail('Concurrency race must contain two to four workers.'); }
    $workers = array();
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare($lockSql); $lock->execute($lockParameters); $lock->fetch(PDO::FETCH_ASSOC);
        foreach ($specs as $spec) { $workers[] = concurrencyLaunch($spec); }
        $deadline = microtime(true) + 8.0;
        do {
            $allReady = true;
            foreach ($workers as &$worker) {
                concurrencyPump($worker);
                if (!$worker['ready'] && !concurrencyRunning($worker)) { concurrencyFail('Concurrency worker exited before readiness.'); }
                $allReady = $allReady && $worker['ready'];
            }
            unset($worker);
            if ($allReady) { break; }
            usleep(10000);
        } while (microtime(true) < $deadline);
        if (!$allReady) { concurrencyFail('Concurrency worker readiness barrier timed out.'); }
        // All service calls now compete on the row locked by this parent transaction.
        $pdo->commit();
        $deadline = microtime(true) + 25.0;
        do {
            $running = false;
            foreach ($workers as &$worker) {
                concurrencyPump($worker);
                if (concurrencyRunning($worker)) { $running = true; }
            }
            unset($worker);
            if ($running) { usleep(10000); }
        } while ($running && microtime(true) < $deadline);
        if ($running) { concurrencyFail('Concurrency worker timeout.'); }
        $results = array();
        foreach ($workers as &$worker) {
            concurrencyPump($worker);
            concurrencyClose($worker, false);
            $json = $worker['result'];
            if (!is_array($json) || $worker['exit_code'] !== 0 || $worker['output'] !== '') {
                concurrencyFail('Concurrency worker did not return a clean protocol result.');
            }
            $json['exit_code'] = $worker['exit_code']; $results[] = $json;
        }
        return $results;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    } finally {
        unset($worker);
        foreach ($workers as &$worker) { concurrencyClose($worker, true); }
        unset($worker);
    }
}

function concurrencyApprovedSchema(PDO $pdo): void
{
    $expected = array('001_phase3_authentication','002_marketplace_listings','003_phase5_auctions','004_phase6_orders',
        '005_phase8_community','006_auction_estimates','007_product_attributes','008_listing_delivery_options');
    $actual = array_column(Store::all($pdo, 'SELECT migration_id FROM schema_migrations ORDER BY migration_id'), 'migration_id');
    if (array_diff($expected, $actual)) { concurrencyFail('Verified migrations 001 through 008 are required before concurrency checks.'); }
}

/** Prove a service has reached its contested lock before allowing its deadline to pass. */
function concurrencyDeadlineWait(PDO $pdo, PDO $observer, string $lockSql, array $parameters, array $spec, string $deadline): array
{
    $worker = null;
    $pdo->beginTransaction();
    try {
        $lock=$pdo->prepare($lockSql); $lock->execute($parameters); $lock->fetch(PDO::FETCH_ASSOC);
        $worker=concurrencyLaunch($spec);
        $until=microtime(true)+8.0; $blocked=false;
        do {
            concurrencyPump($worker);
            if ($worker['ready']) {
                $wait=Store::one($observer,'SELECT COUNT(*) AS n FROM information_schema.INNODB_LOCK_WAITS w '
                    .'INNER JOIN information_schema.INNODB_TRX t ON t.trx_id=w.requesting_trx_id WHERE t.trx_mysql_thread_id=?',
                    array($worker['connection_id']));
                $blocked=(int)$wait['n']>0;
            }
            if ($blocked) { break; }
            if (!concurrencyRunning($worker)) { concurrencyFail('Deadline worker exited before its lock wait was observed.'); }
            usleep(20000);
        } while(microtime(true)<$until);
        if (!$blocked) { concurrencyFail('Deadline worker did not enter the intended lock wait.'); }
        if ((string)$observer->query('SELECT UTC_TIMESTAMP()')->fetchColumn()>=$deadline) {
            concurrencyFail('Deadline elapsed before the worker lock wait was observed.');
        }
        $until=microtime(true)+12.0;
        while ((string)$observer->query('SELECT UTC_TIMESTAMP()')->fetchColumn()<$deadline) {
            if(microtime(true)>=$until){concurrencyFail('Deadline fixture clock wait exceeded its bound.');}
            usleep(50000);
        }
        $pdo->commit();
        $until=microtime(true)+10.0;
        do {
            concurrencyPump($worker);
            $running=concurrencyRunning($worker);
            if(!$running){break;}
            usleep(10000);
        }while(microtime(true)<$until);
        if($running){concurrencyFail('Deadline worker did not finish after releasing its lock.');}
        concurrencyPump($worker); concurrencyClose($worker,false);
        if(!is_array($worker['result'])||$worker['exit_code']!==0||$worker['output']!==''){
            concurrencyFail('Deadline worker returned an invalid protocol result.');
        }
        return $worker['result'];
    } finally {
        if($pdo->inTransaction()){$pdo->rollBack();}
        if(is_array($worker)){concurrencyClose($worker,true);}
    }
}

function concurrencyUser(PDO $pdo, string $marker, string $role, ?string $emailTag = null): int
{
    $email = $marker . '_' . ($emailTag === null ? $role : $emailTag) . '@example.invalid';
    Store::statement($pdo, 'INSERT INTO users (email,email_normalized,password_hash,status,auth_version,created_at,updated_at) VALUES (?,?,?,"active",1,UTC_TIMESTAMP(),UTC_TIMESTAMP())', array($email, $email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)));
    $id = (int)$pdo->lastInsertId();
    Store::statement($pdo, 'INSERT INTO user_roles (user_id,role_id,created_at) SELECT ?,id,UTC_TIMESTAMP() FROM roles WHERE name=?', array($id, $role));
    if (Store::one($pdo, 'SELECT user_id FROM user_roles WHERE user_id=? AND role_id=(SELECT id FROM roles WHERE name=?)', array($id, $role)) === null) { concurrencyFail('Fixture role seed is missing.'); }
    return $id;
}

function concurrencyCategory(PDO $pdo, string $marker): int
{
    Store::statement($pdo, 'INSERT INTO categories (name,slug,is_active,created_at,updated_at) VALUES (?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())', array('Concurrency ' . $marker, $marker));
    return (int)$pdo->lastInsertId();
}

function concurrencyRegion(PDO $pdo, string $marker): int
{
    Store::statement($pdo, 'INSERT INTO delivery_regions (name,fee,is_active,updated_at) VALUES (?,"25.00",1,UTC_TIMESTAMP())', array('Concurrency Egypt ' . $marker));
    return (int)$pdo->lastInsertId();
}

function concurrencyFixed(ProductListingService $products, int $seller, int $admin, int $category, string $marker, string $suffix, int $stock): int
{
    $id = $products->create($seller, array('category_id'=>(string)$category,'title'=>'Concurrency fixed '.$suffix.' '.$marker,
        'description'=>'Dedicated concurrency fixture product retained for transaction verification.','condition_label'=>'New',
        'purchase_type'=>'fixed','price'=>'100.00','stock_on_hand'=>(string)$stock));
    $products->submit($seller, $id); $products->moderate($admin, $id, 'approve', ''); return $id;
}

function concurrencyAuction(ProductListingService $products, AuctionService $auctions, PDO $pdo, int $seller, int $admin, int $category, string $marker, string $suffix): int
{
    $product = $products->create($seller, array('category_id'=>(string)$category,'title'=>'Concurrency auction '.$suffix.' '.$marker,
        'description'=>'Dedicated concurrency fixture auction retained for transaction verification.','condition_label'=>'New',
        'purchase_type'=>'auction','price'=>'','stock_on_hand'=>'1'));
    $now = (int)strtotime((string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn().' UTC');
    $auction = $auctions->createAuction($seller, $product, array('starts_at'=>gmdate('Y-m-d H:i:s',$now+3600),
        'ends_at'=>gmdate('Y-m-d H:i:s',$now+7200),'starting_price'=>'100.00','minimum_increment'=>'10.00'));
    $products->submit($seller, $product); $products->moderate($admin, $product, 'approve', '');
    Store::statement($pdo, 'UPDATE auctions SET starts_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE id=?', array($auction));
    return $auction;
}

function concurrencyRows(PDO $pdo, string $sql, array $parameters=array()): array
{
    return Store::all($pdo, $sql, $parameters);
}

/** Retain fixture history while releasing only this run's pending fixed stock reservations. */
function concurrencyCleanup(PDO $pdo, OrderService $orders, array $fixtures): void
{
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    try {
        if (isset($fixtures['category'], $fixtures['users']['seller'], $fixtures['users']['buyer1'], $fixtures['users']['buyer2'])) {
            $pending = Store::all($pdo, 'SELECT o.id FROM orders o WHERE o.status="pending_payment" AND o.purchase_type="fixed" AND o.seller_id=? AND o.buyer_id IN (?,?) AND EXISTS (SELECT 1 FROM order_items i INNER JOIN products p ON p.id=i.product_id WHERE i.order_id=o.id AND p.category_id=?) ORDER BY o.id LIMIT 200', array($fixtures['users']['seller'], $fixtures['users']['buyer1'], $fixtures['users']['buyer2'], $fixtures['category']));
            foreach ($pending as $row) {
                $pdo->beginTransaction();
                try {
                    $order = Store::one($pdo, 'SELECT status FROM orders WHERE id=? FOR UPDATE', array((int)$row['id']));
                    if ($order !== null && $order['status'] === 'pending_payment') {
                        Store::statement($pdo, 'UPDATE orders SET payment_deadline_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?', array((int)$row['id']));
                        Store::statement($pdo, 'UPDATE stock_reservations SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE order_id=? AND status="active"', array((int)$row['id']));
                    }
                    $pdo->commit();
                } catch (Throwable $error) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $error; }
                $orders->expireOne((int)$row['id']);
            }
        }
    } finally {
        if (isset($fixtures['region'], $fixtures['marker'])) {
            Store::statement($pdo, 'UPDATE delivery_regions SET is_active=0,updated_at=UTC_TIMESTAMP() WHERE id=? AND name=?', array($fixtures['region'], 'Concurrency Egypt ' . $fixtures['marker']));
        }
    }
}

// Other explicitly invoked test suites can reuse process helpers without running these fixtures.
if (defined('BIDSQUARE_CONCURRENCY_HELPERS_ONLY') && BIDSQUARE_CONCURRENCY_HELPERS_ONLY === true) { return; }

// Internal child process mode never creates fixtures and always returns a small JSON protocol result.
if (isset($argv[1]) && $argv[1] === '--worker') {
    $channel = null;
    try {
        if ($argv !== array($argv[0], '--worker')) { concurrencyFail('Worker arguments must use the private stdin protocol.'); }
        $options = concurrencyWorkerPayload();
        if (!isset($options['endpoint'],$options['nonce']) || !is_string($options['endpoint']) || !is_string($options['nonce'])
            || !preg_match('/\A127\.0\.0\.1:[1-9][0-9]{0,4}\z/', $options['endpoint'])
            || !preg_match('/\A[a-f0-9]{64}\z/', $options['nonce'])) { concurrencyFail('Invalid worker channel.'); }
        $channel = stream_socket_client('tcp://' . $options['endpoint'], $errorCode, $errorMessage, 2.0);
        if ($channel === false) { concurrencyFail('Could not connect the worker channel.'); }
        stream_set_timeout($channel, 3);
        concurrencyWorker($options, $channel);
    } catch (Throwable $error) {
        if (is_resource($channel)) {
            concurrencySend($channel, array('type'=>'result','ok'=>false,'class'=>get_class($error),'message'=>'Worker action was rejected.'));
        }
    } finally {
        if (is_resource($channel)) { fclose($channel); }
    }
    exit(0);
}

if ($argv !== array($argv[0], '--allow-test-writes')) {
    fwrite(STDERR, "Usage: php tests/concurrency-marketplace.php --allow-test-writes\nNo SQL was attempted.\n"); exit(2);
}
$passed = 0; $marker = 'cc_' . bin2hex(random_bytes(8)); $fixtures = array('marker'=>$marker);
$exitCode = 1;
try {
    $config = concurrencyEnvironment(); list($database, $pdo) = concurrencyDatabase($config);
    concurrencyApprovedSchema($pdo);
    $seller = concurrencyUser($pdo, $marker, 'seller'); $buyer1 = concurrencyUser($pdo, $marker, 'buyer', 'buyer1');
    $buyer2 = concurrencyUser($pdo, $marker, 'buyer', 'buyer2'); $admin = concurrencyUser($pdo, $marker, 'admin');
    $support1 = concurrencyUser($pdo, $marker, 'support', 'support1');
    $support2 = concurrencyUser($pdo, $marker, 'support', 'support2');
    $fixtures['users']=array('seller'=>$seller,'buyer1'=>$buyer1,'buyer2'=>$buyer2,'admin'=>$admin,'support1'=>$support1,'support2'=>$support2);
    $category = concurrencyCategory($pdo, $marker); $region = concurrencyRegion($pdo, $marker);
    $fixtures['category']=$category; $fixtures['region']=$region;
    $products = new ProductListingService($database); $auctions = new AuctionService($database); $orders = new OrderService($database);

    // Two independent bid transactions contend on one auction row.
    $bidAuction = concurrencyAuction($products,$auctions,$pdo,$seller,$admin,$category,$marker,'bids'); $fixtures['bid_auction']=$bidAuction;
    $bidResults = concurrencyRace($pdo,'SELECT id FROM auctions WHERE id=? FOR UPDATE',array($bidAuction),array(
        array('action'=>'bid','id'=>$bidAuction,'user'=>$buyer1,'amount'=>'110.00'),
        array('action'=>'bid','id'=>$bidAuction,'user'=>$buyer2,'amount'=>'120.00'),
    ));
    $accepted = 0; foreach ($bidResults as $result) { if (!empty($result['ok']) && $result['value']==='accepted') { $accepted++; } }
    $bidRow = Store::one($pdo,'SELECT COUNT(*) AS n,MAX(amount) AS highest FROM bids WHERE auction_id=?',array($bidAuction));
    $current = Store::one($pdo,'SELECT current_price,winner_user_id FROM auctions WHERE id=?',array($bidAuction));
    concurrencyCheck($accepted>=1 && $accepted<=2,'Concurrent bid workers produced bounded accepted outcomes',$passed);
    concurrencyCheck((int)$bidRow['n']===$accepted && (string)$bidRow['highest']==='120.00' && (string)$current['current_price']==='120.00','Auction row and bid history agree after the bid race',$passed);

    // Two finalizers contend on an ended auction; exactly one creates the winner order.
    $finalAuction = concurrencyAuction($products,$auctions,$pdo,$seller,$admin,$category,$marker,'finalize'); $fixtures['final_auction']=$finalAuction;
    $auctions->placeBid($buyer1,$finalAuction,'110.00');
    Store::statement($pdo,'UPDATE auctions SET ends_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?',array($finalAuction));
    $finalResults = concurrencyRace($pdo,'SELECT id FROM auctions WHERE id=? FOR UPDATE',array($finalAuction),array(
        array('action'=>'finalize','id'=>$finalAuction),array('action'=>'finalize','id'=>$finalAuction),
    ));
    $finalized = 0; foreach ($finalResults as $result) { if (!empty($result['ok']) && $result['value']===true) { $finalized++; } }
    $finalOrder = Store::one($pdo,'SELECT COUNT(*) AS n FROM orders WHERE auction_id=?',array($finalAuction));
    $finalRow = Store::one($pdo,'SELECT status FROM auctions WHERE id=?',array($finalAuction));
    concurrencyCheck($finalized===1,'Duplicate auction finalization has exactly one winner transition',$passed);
    concurrencyCheck((int)$finalOrder['n']===1 && $finalRow['status']==='awaiting_payment','Finalization creates exactly one pending winner order',$passed);

    // Two buyers contend for a single fixed unit.
    $checkoutProduct = concurrencyFixed($products,$seller,$admin,$category,$marker,'last-unit',1); $fixtures['checkout_product']=$checkoutProduct;
    $checkoutResults = concurrencyRace($pdo,'SELECT id FROM products WHERE id=? FOR UPDATE',array($checkoutProduct),array(
        array('action'=>'checkout','id'=>0,'user'=>$buyer1,'product'=>$checkoutProduct,'region'=>$region),
        array('action'=>'checkout','id'=>0,'user'=>$buyer2,'product'=>$checkoutProduct,'region'=>$region),
    ));
    $checkoutSuccess = 0; foreach ($checkoutResults as $result) { if (!empty($result['ok'])) { $checkoutSuccess++; $fixtures['checkout_orders'][]=(int)$result['value']; } }
    $checkoutStock = Store::one($pdo,'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?',array($checkoutProduct));
    $checkoutItems = Store::one($pdo,'SELECT COUNT(*) AS n FROM order_items WHERE product_id=?',array($checkoutProduct));
    concurrencyCheck($checkoutSuccess===1,'Competing checkouts reserve the last unit for exactly one buyer',$passed);
    concurrencyCheck((int)$checkoutItems['n']===1 && (int)$checkoutStock['reserved_quantity']===1,'Last-unit checkout leaves one active reservation and no overbooking',$passed);

    // Payment replay: two calls with one server-issued key consume one reservation once.
    $paymentProduct = concurrencyFixed($products,$seller,$admin,$category,$marker,'payment-replay',1); $fixtures['payment_product']=$paymentProduct;
    $paymentOrder = $orders->checkout($buyer1,array('recipient_name'=>'Concurrency Buyer','phone'=>'01000000000','region_id'=>(string)$region,'address'=>'Concurrency fixture address, Cairo, Egypt.','quantities'=>array($paymentProduct=>'1'))); $fixtures['payment_order']=$paymentOrder;
    $paymentDetail = $orders->detail($buyer1,$paymentOrder); $paymentKey = $paymentDetail['attempts'][0]['idempotency_key'];
    $paymentResults = concurrencyRace($pdo,'SELECT id FROM orders WHERE id=? FOR UPDATE',array($paymentOrder),array(
        array('action'=>'pay','id'=>$paymentOrder,'user'=>$buyer1,'key'=>$paymentKey),array('action'=>'pay','id'=>$paymentOrder,'user'=>$buyer1,'key'=>$paymentKey),
    ));
    $paymentValues = array(); foreach ($paymentResults as $result) { if (!empty($result['ok'])) { $paymentValues[]=$result['value']; } }
    $paymentRow=Store::one($pdo,'SELECT status FROM orders WHERE id=?',array($paymentOrder));
    $paymentCount=Store::one($pdo,'SELECT COUNT(*) AS n FROM payment_attempts WHERE order_id=? AND status="succeeded"',array($paymentOrder));
    $paymentStock=Store::one($pdo,'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?',array($paymentProduct));
    concurrencyCheck(count($paymentValues)===2 && $paymentValues===array('succeeded','succeeded'),'Concurrent payment replay returns one persisted success to both callers',$passed);
    concurrencyCheck($paymentRow['status']==='paid' && (int)$paymentCount['n']===1 && (int)$paymentStock['stock_on_hand']===0 && (int)$paymentStock['reserved_quantity']===0,'Payment replay consumes stock and records one successful attempt',$passed);

    // Payment and maintenance expiry contend after the same original deadline.
    $expiryProduct=concurrencyFixed($products,$seller,$admin,$category,$marker,'payment-expiry',1); $fixtures['expiry_product']=$expiryProduct;
    $expiryOrder=$orders->checkout($buyer1,array('recipient_name'=>'Concurrency Buyer','phone'=>'01000000000','region_id'=>(string)$region,'address'=>'Concurrency fixture address, Cairo, Egypt.','quantities'=>array($expiryProduct=>'1'))); $fixtures['expiry_order']=$expiryOrder;
    $expiryDetail=$orders->detail($buyer1,$expiryOrder); $expiryKey=$expiryDetail['attempts'][0]['idempotency_key'];
    Store::statement($pdo,'UPDATE orders SET payment_deadline_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?',array($expiryOrder));
    Store::statement($pdo,'UPDATE stock_reservations SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE order_id=?',array($expiryOrder));
    $expiryResults=concurrencyRace($pdo,'SELECT id FROM orders WHERE id=? FOR UPDATE',array($expiryOrder),array(
        array('action'=>'pay','id'=>$expiryOrder,'user'=>$buyer1,'key'=>$expiryKey),array('action'=>'expire','id'=>$expiryOrder),
    ));
    concurrencyCheck(!empty($expiryResults[0]['ok'])&&$expiryResults[0]['value']==='expired'
        &&!empty($expiryResults[1]['ok'])&&is_bool($expiryResults[1]['value']),'Payment racing expiry after its deadline returns the persisted expired result',$passed);
    $expiryRow=Store::one($pdo,'SELECT status,paid_at FROM orders WHERE id=?',array($expiryOrder));
    $expiryStock=Store::one($pdo,'SELECT stock_on_hand,reserved_quantity FROM products WHERE id=?',array($expiryProduct));
    $expiryReservations=Store::one($pdo,'SELECT COUNT(*) AS n,SUM(status="released") AS released FROM stock_reservations WHERE order_id=?',array($expiryOrder));
    $expiryPayments=Store::one($pdo,'SELECT COUNT(*) AS n,SUM(status="expired") AS expired,SUM(status="succeeded") AS succeeded FROM payment_attempts WHERE order_id=?',array($expiryOrder));
    $expiryAudits=Store::one($pdo,'SELECT COUNT(*) AS n FROM audit_logs WHERE action="order.expired" AND entity_type="order" AND entity_id=?',array($expiryOrder));
    concurrencyCheck($expiryRow['status']==='expired'&&$expiryRow['paid_at']===null
        &&(int)$expiryStock['stock_on_hand']===1&&(int)$expiryStock['reserved_quantity']===0
        &&(int)$expiryReservations['n']===1&&(int)$expiryReservations['released']===1
        &&(int)$expiryPayments['n']===1&&(int)$expiryPayments['expired']===1&&(int)$expiryPayments['succeeded']===0
        &&(int)$expiryAudits['n']===1,'Payment versus expiry releases one reservation once, preserves stock, and never records a successful payment',$passed);

    // Shipment upsert is raced after payment; the unique order key must keep one row.
    $shipResults = concurrencyRace($pdo,'SELECT id FROM orders WHERE id=? FOR UPDATE',array($paymentOrder),array(
        array('action'=>'ship','id'=>$paymentOrder,'user'=>$seller,'carrier'=>'Carrier A '.$marker,'tracking'=>'TR-A-'.$marker),
        array('action'=>'ship','id'=>$paymentOrder,'user'=>$seller,'carrier'=>'Carrier B '.$marker,'tracking'=>'TR-B-'.$marker),
    ));
    $shipSuccess=0; foreach($shipResults as $result){if(!empty($result['ok'])){$shipSuccess++;}}
    $shipment=Store::one($pdo,'SELECT COUNT(*) AS n FROM shipments WHERE order_id=?',array($paymentOrder));
    concurrencyCheck($shipSuccess===2 && (int)$shipment['n']===1,'Concurrent shipment writes preserve the one-shipment-per-order invariant',$passed);
    $orders->complete($buyer1,$paymentOrder);

    // Duplicate review inserts race after delivery confirmation; unique order FK allows one.
    $reviewResults=concurrencyRace($pdo,'SELECT id FROM orders WHERE id=? FOR UPDATE',array($paymentOrder),array(
        array('action'=>'review','id'=>$paymentOrder,'user'=>$buyer1),array('action'=>'review','id'=>$paymentOrder,'user'=>$buyer1),
    ));
    $reviewSuccess=0; foreach($reviewResults as $result){if(!empty($result['ok'])){$reviewSuccess++;}}
    $reviewCount=Store::one($pdo,'SELECT COUNT(*) AS n FROM reviews WHERE order_id=?',array($paymentOrder));
    concurrencyCheck($reviewSuccess===1 && (int)$reviewCount['n']===1,'Concurrent duplicate reviews leave one eligible order review',$passed);

    // Case claims serialize on the case; controls must reflect the same persisted permission rules.
    $cases = new DisputeService($database);
    $caseId = $cases->open($buyer1,$paymentOrder,array('kind'=>'return','subject'=>'Concurrency return '.$marker,
        'body'=>'Marked test conversation for claim and reply-page races.'));
    $fixtures['case']=$caseId;
    $unassigned=$cases->detail($support1,$caseId);
    concurrencyCheck($unassigned['can_claim']&&!$unassigned['can_transition'],'Unassigned support case offers claim before status changes',$passed);
    $claimResults=concurrencyRace($pdo,'SELECT id FROM disputes WHERE id=? FOR UPDATE',array($caseId),array(
        array('action'=>'case_claim','id'=>$caseId,'user'=>$support1),array('action'=>'case_claim','id'=>$caseId,'user'=>$support2),
    ));
    $claimSuccess=0; foreach($claimResults as $result){if(!empty($result['ok'])){$claimSuccess++;}}
    $assigned=Store::one($pdo,'SELECT assigned_to FROM disputes WHERE id=?',array($caseId));
    $assignedId=(int)$assigned['assigned_to'];
    $assignedCase=$cases->detail($assignedId,$caseId);
    concurrencyCheck($claimSuccess===1&&in_array($assignedId,array($support1,$support2),true)
        &&!$assignedCase['can_claim']&&$assignedCase['can_transition'],'Concurrent support claims assign one reviewer and enable only their status action',$passed);
    $otherSupport=$assignedId===$support1?$support2:$support1;
    $denied=false;
    try{$cases->detail($otherSupport,$caseId);}catch(\BidSquare\Services\AuthorizationException $error){$denied=true;}
    concurrencyCheck($denied,'Another support reviewer cannot inspect an assigned case',$passed);
    // This role addition is confined to a fresh marked buyer fixture.
    Store::statement($pdo,'INSERT INTO user_roles (user_id,role_id,created_at) SELECT ?,id,UTC_TIMESTAMP() FROM roles WHERE name="support"',array($buyer1));
    $ownCase=$cases->detail($buyer1,$caseId);
    $denied=false;
    try{$cases->claim($buyer1,$caseId);}catch(\BidSquare\Services\AuthorizationException $error){$denied=true;}
    concurrencyCheck(!$ownCase['can_claim']&&!$ownCase['can_transition']&&$denied,'Staff who bought an order cannot claim or decide their own case',$passed);

    // Ninety-nine messages followed by competing replies must return pages one and two.
    $pdo->beginTransaction();
    try{
        for($n=0;$n<98;$n++){
            Store::statement($pdo,'INSERT INTO dispute_messages (dispute_id,actor_id,body,created_at) VALUES (?,?,?,UTC_TIMESTAMP())',
                array($caseId,$buyer1,'Marked pagination fixture message '.($n+1)));
        }
        $pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction()){$pdo->rollBack();}throw $error;}
    $beforeReplies=$cases->detail($buyer1,$caseId);
    concurrencyCheck(count($beforeReplies['messages'])===99&&!$beforeReplies['has_next_messages'],
        'A final partial conversation page exposes no next page',$passed);
    $replyResults=concurrencyRace($pdo,'SELECT id FROM disputes WHERE id=? FOR UPDATE',array($caseId),array(
        array('action'=>'case_message','id'=>$caseId,'user'=>$buyer1,'body'=>'Concurrent buyer reply '.$marker),
        array('action'=>'case_message','id'=>$caseId,'user'=>$seller,'body'=>'Concurrent seller reply '.$marker),
    ));
    $replyPages=array(); foreach($replyResults as $result){if(!empty($result['ok'])){$replyPages[]=$result['value'];}}
    sort($replyPages,SORT_NUMERIC);
    $pageOne=$cases->detail($buyer1,$caseId,1); $pageTwo=$cases->detail($buyer1,$caseId,2);
    $messageCount=Store::one($pdo,'SELECT COUNT(*) AS n FROM dispute_messages WHERE dispute_id=?',array($caseId));
    concurrencyCheck($replyPages===array(1,2)&&(int)$messageCount['n']===101&&count($pageTwo['messages'])===1
        &&in_array($pageTwo['messages'][0]['body'],array('Concurrent buyer reply '.$marker,'Concurrent seller reply '.$marker),true),
        'Concurrent replies cross the 100-message page boundary without losing the committed reply destination',$passed);
    concurrencyCheck($pageOne['has_next_messages']&&!$pageTwo['has_next_messages'],
        'Conversation pagination reflects whether another stored message exists',$passed);
    $cases->transition($assignedId,$caseId,array('status'=>'under_review','note'=>'Review marked concurrency case.'));
    $cases->transition($assignedId,$caseId,array('status'=>'resolved','note'=>'Resolve marked concurrency case.'));
    $closed=$cases->detail($assignedId,$caseId);
    $rejected=false;
    try{$cases->message($buyer1,$caseId,array('body'=>'Rejected reply after resolution.'));}catch(\BidSquare\Services\CatalogValidationException $error){$rejected=true;}
    concurrencyCheck(!$closed['can_claim']&&!$closed['can_transition']&&$rejected,'Closed cases expose no staff actions and reject new replies',$passed);

    // Observe each exact worker connection blocked before crossing its fixture-only deadline.
    $observer = testObserver($config);
    foreach(array('auction_create','auction_update','archive') as $editMode){
        $editProduct=$products->create($seller,array('category_id'=>(string)$category,'title'=>'Timing '.$editMode.' '.$marker,
            'description'=>'Marked fixture for auction start changes during lock waits.','condition_label'=>'New',
            'purchase_type'=>'auction','price'=>'','stock_on_hand'=>'1'));
        $fixtures[$editMode.'_product']=$editProduct;
        $now=(int)strtotime((string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn().' UTC');
        $originalStart=gmdate('Y-m-d H:i:s',$now+3600); $originalEnd=gmdate('Y-m-d H:i:s',$now+7200);
        if($editMode!=='auction_create'){
            $editAuction=$auctions->createAuction($seller,$editProduct,array('starts_at'=>$originalStart,'ends_at'=>$originalEnd,
                'starting_price'=>'100.00','minimum_increment'=>'10.00'));
            $fixtures[$editMode.'_auction']=$editAuction;
        }
        $deadline=(string)$pdo->query('SELECT DATE_ADD(UTC_TIMESTAMP(),INTERVAL 8 SECOND)')->fetchColumn();
        if($editMode==='archive'){
            Store::statement($pdo,'UPDATE auctions SET starts_at=? WHERE id=?',array($deadline,$editAuction));
            $lockSql='SELECT id FROM auctions WHERE id=? FOR UPDATE'; $lockParameters=array($editAuction);
        }else{
            $lockSql='SELECT id FROM products WHERE id=? FOR UPDATE'; $lockParameters=array($editProduct);
        }
        $result=concurrencyDeadlineWait($pdo,$observer,$lockSql,$lockParameters,array('action'=>$editMode,'user'=>$seller,
            'id'=>$editProduct,'starts_at'=>$deadline,'ends_at'=>$originalEnd),$deadline);
        $storedProduct=Store::one($pdo,'SELECT status FROM products WHERE id=?',array($editProduct));
        $storedAuction=Store::one($pdo,'SELECT status,starts_at,ends_at FROM auctions WHERE product_id=?',array($editProduct));
        $unchanged=$editMode==='auction_create'?$storedAuction===null:
            ($storedAuction!==null&&$storedAuction['status']==='scheduled'&&$storedAuction['starts_at']===($editMode==='archive'?$deadline:$originalStart)
                &&$storedAuction['ends_at']===$originalEnd);
        concurrencyCheck(empty($result['ok'])&&($result['class']??'')===\BidSquare\Services\CatalogValidationException::class
            &&$storedProduct['status']==='draft'&&$unchanged,
            'Auction '.$editMode.' rejects a start crossed during an observed row-lock wait without changing terms',$passed);
    }
    foreach(array('address','failure') as $deadlineMode){
        $deadlineAuction=concurrencyAuction($products,$auctions,$pdo,$seller,$admin,$category,$marker,$deadlineMode.'-deadline');
        $fixtures[$deadlineMode.'_deadline_auction']=$deadlineAuction;
        $auctions->placeBid($buyer1,$deadlineAuction,'110.00');
        Store::statement($pdo,'UPDATE auctions SET ends_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?',array($deadlineAuction));
        $auctions->finalizeIfDue($deadlineAuction);
        $deadlineOrder=(int)Store::one($pdo,'SELECT id FROM orders WHERE auction_id=?',array($deadlineAuction))['id'];
        $fixtures[$deadlineMode.'_deadline_order']=$deadlineOrder;
        if($deadlineMode==='failure'){
            $orders->confirmAuctionAddress($buyer1,$deadlineOrder,array('recipient_name'=>'Deadline Buyer','phone'=>'01000000000',
                'region_id'=>(string)$region,'address'=>'Marked deadline fixture address, Cairo, Egypt.'));
            $deadlineKey=Store::one($pdo,'SELECT idempotency_key FROM payment_attempts WHERE order_id=? AND status="issued"',array($deadlineOrder))['idempotency_key'];
        }
        Store::statement($pdo,'UPDATE orders SET payment_deadline_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 8 SECOND) WHERE id=?',array($deadlineOrder));
        $deadline=(string)Store::one($pdo,'SELECT payment_deadline_at FROM orders WHERE id=?',array($deadlineOrder))['payment_deadline_at'];
        $spec=$deadlineMode==='address'
            ?array('action'=>'address','id'=>$deadlineOrder,'user'=>$buyer1,'region'=>$region)
            :array('action'=>'pay','id'=>$deadlineOrder,'user'=>$buyer1,'key'=>$deadlineKey,'outcome'=>'failure');
        $result=concurrencyDeadlineWait($pdo,$observer,
            $deadlineMode==='address'?'SELECT id FROM delivery_regions WHERE id=? FOR UPDATE':'SELECT id FROM users WHERE id=? FOR UPDATE',
            array($deadlineMode==='address'?$region:$seller),$spec,$deadline);
        $deadlineRow=Store::one($pdo,'SELECT status,address_confirmed,delivery_fee FROM orders WHERE id=?',array($deadlineOrder));
        $attempts=Store::one($pdo,'SELECT COUNT(*) AS n,SUM(status="failed") AS failed FROM payment_attempts WHERE order_id=?',array($deadlineOrder));
        concurrencyCheck(empty($result['ok'])&&($result['class']??'')===\BidSquare\Services\CatalogValidationException::class
            &&$deadlineRow['status']==='pending_payment'&&(int)$attempts['failed']===0
            &&($deadlineMode!=='address'||((int)$deadlineRow['address_confirmed']===0&&$deadlineRow['delivery_fee']==='0.00'&&(int)$attempts['n']===0)),
            ($deadlineMode==='address'?'Auction address confirmation':'Failed auction payment').' rejects a deadline crossed while waiting for its lock',$passed);
        concurrencyCheck($orders->expireOne($deadlineOrder),'Overdue '.$deadlineMode.' fixture expires safely after the rejected mutation',$passed);
    }

    fwrite(STDOUT,'Concurrency checks completed: '.$passed.' assertions passed. Fixture history is retained.'.PHP_EOL);
    $exitCode = 0;
} catch (Throwable $error) {
    $message = $error instanceof ConcurrencyAssertionFailure ? $error->getMessage() : 'Check failed; configuration and database error details are withheld.';
    fwrite(STDERR,'Concurrency check stopped: '.get_class($error).': '.$message.PHP_EOL);
} finally {
    if (isset($pdo, $database) && $pdo instanceof PDO && $database instanceof Database) {
        try { concurrencyCleanup($pdo, new OrderService($database), $fixtures); } catch (Throwable $error) {
            $exitCode = 1; fwrite(STDERR, 'Fixture cleanup failed: ' . get_class($error) . '. Retained fixture IDs identify the affected records.' . PHP_EOL);
        }
    }
}
fwrite(STDOUT,'Retained fixture references: '.json_encode($fixtures,JSON_THROW_ON_ERROR).PHP_EOL);
exit($exitCode);
