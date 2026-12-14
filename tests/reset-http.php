<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('BIDSQUARE_HTTP_HELPERS_ONLY', true);
require __DIR__ . '/http-marketplace.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Repositories\UserRepository;
use BidSquare\Services\AuthenticationService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

function resetHttpToken(PDO $pdo, int $userId, bool $expired = false): string {
    $token = bin2hex(random_bytes(32));
    $statement=$pdo->prepare('INSERT INTO password_reset_tokens (user_id,token_hash,expires_at,created_at) VALUES (?,?,'
        .($expired?'DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND)':'DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE)').',UTC_TIMESTAMP())');
    $statement->bindValue(1,$userId,PDO::PARAM_INT);$statement->bindValue(2,hash('sha256',$token,true),PDO::PARAM_LOB);$statement->execute();
    return $token;
}
function resetHttpFields(AcceptanceClient $client,string $token,string $password): array {
    return array_merge(httpForm($client->request('/reset-password')['body'],'/reset-password'),
        array('token'=>$token,'password'=>$password,'password_confirmation'=>$password));
}
$marker='reset-http-'.bin2hex(random_bytes(8));$process=null;$userId=null;$exitCode=1;$stage='preflight';
try {
    Environment::load(dirname(__DIR__).'/.env');$config=AppConfig::fromEnvironment();
    if($argv!==array($argv[0],'--allow-test-writes')||$config->environment()!=='test'||$config->databaseName()!=='bidsquare_test'
        ||!in_array($config->databaseHost(),array('127.0.0.1','localhost'),true)||$config->appKey()===''||!extension_loaded('curl')||!extension_loaded('dom')){
        throw new RuntimeException('Explicit local test environment required.');
    }
    $db=Database::getInstance($config,new Logger(dirname(__DIR__).'/storage/logs'));$pdo=$db->connect();
    httpCheck($pdo->query('SELECT DATABASE()')->fetchColumn()==='bidsquare_test','Reset HTTP uses the dedicated existing test database');
    $password=bin2hex(random_bytes(20));$replacement=bin2hex(random_bytes(20));$email=$marker.'@example.invalid';
    $auth=new AuthenticationService($db,new UserRepository($db),$config->appKey(),5,900,900);
    $userId=$auth->register($email,$password);
    $stage='loopback server';$runtime=dirname(__DIR__).'/storage/local-runtime/'.$marker;
    if(!mkdir($runtime,0770,true)&&!is_dir($runtime)){throw new RuntimeException('Runtime directory unavailable.');}
    $listener=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);if($listener===false){throw new RuntimeException('Loopback unavailable.');}
    $address=stream_socket_get_name($listener,false);fclose($listener);$port=(int)substr(strrchr($address,':'),1);
    $environment=getenv();$environment['APP_ENV']='test';$environment['UPLOAD_STORAGE_VERIFIED']='false';
    // Isolate HTTP rate-limit buckets without changing the private environment file.
    $environment['APP_KEY']=bin2hex(random_bytes(32));
    $process=proc_open(array(PHP_BINARY,'-d','display_errors=0','-S','127.0.0.1:'.$port,'-t',dirname(__DIR__).'/public',dirname(__DIR__).'/public/index.php'),
        array(0=>array('pipe','r'),1=>array('file',$runtime.'/server-out.log','a'),2=>array('file',$runtime.'/server-error.log','a')),$pipes,dirname(__DIR__),$environment);
    if(!is_resource($process)){throw new RuntimeException('Loopback start failed.');}fclose($pipes[0]);
    for($n=0;$n<60;$n++){$probe=@stream_socket_client('tcp://127.0.0.1:'.$port,$errno,$error,0.1);if(is_resource($probe)){fclose($probe);break;}usleep(50000);}
    $base='http://127.0.0.1:'.$port;$signedIn=new AcceptanceClient($base);$recovery=new AcceptanceClient($base);$another=new AcceptanceClient($base);
    $json=array('Accept: application/json');$stage='authenticated state and CSRF';
    httpCheck(httpLogin($signedIn,$email,$password)['status']===303&&$signedIn->request('/account/profile')['status']===200,'Browser session authenticates before password reset');
    $sessionBefore=$signedIn->sessionFingerprint();$beforeVersion=(int)Store::one($pdo,'SELECT auth_version FROM users WHERE id=?',array($userId))['auth_version'];
    $token=resetHttpToken($pdo,$userId);$sibling=resetHttpToken($pdo,$userId);$expired=resetHttpToken($pdo,$userId,true);
    $fields=resetHttpFields($recovery,$token,$replacement);$bad=$fields;unset($bad['_csrf']);
    httpCheck($recovery->request('/reset-password',$bad,$json)['status']===403,'Reset rejects missing CSRF before processing token');
    $bad=$fields;$bad['_csrf']='incorrect';
    httpCheck($recovery->request('/reset-password',$bad,$json)['status']===403,'Reset rejects incorrect CSRF');
    $bad=$fields;$bad['password_confirmation']='different-valid-password';
    $mismatch=$recovery->request('/reset-password',$bad,$json);$decoded=json_decode($mismatch['body'],true);
    httpCheck($mismatch['status']===422&&isset($decoded['error'])&&strpos($mismatch['body'],$token)===false,'Confirmation mismatch returns safe JSON without exposing the token');
    $bad=$fields;$bad['password']='short';$bad['password_confirmation']='short';
    $short=$recovery->request('/reset-password',$bad,$json);
    httpCheck($short['status']===422&&isset(json_decode($short['body'],true)['error']),'Replacement password validation returns JSON suitable for retry');
    $unconsumed=Store::one($pdo,'SELECT used_at FROM password_reset_tokens WHERE token_hash=UNHEX(?)',array(hash('sha256',$token)));
    httpCheck($unconsumed!==null&&$unconsumed['used_at']===null,'Rejected reset submissions preserve the valid link');
    $bad=$fields;$bad['token']=$expired;
    httpCheck($recovery->request('/reset-password',$bad,$json)['status']===422,'Expired reset token fails over HTTP');
    $stage='successful reset and invalidation';
    $success=$recovery->request('/reset-password',$fields,$json);$result=json_decode($success['body'],true);
    httpCheck($success['status']===200&&($result['redirect']??'')==='/login'&&strpos($success['body'],$token)===false
        &&in_array('no-store',$success['headers']['cache-control']??array(),true),'Successful reset responds with noncached sign-in destination and no token');
    $user=Store::one($pdo,'SELECT password_hash,auth_version FROM users WHERE id=?',array($userId));
    httpCheck(password_verify($replacement,$user['password_hash'])&&!password_verify($password,$user['password_hash'])&&(int)$user['auth_version']===$beforeVersion+1,'Real reset changes password and advances authorization version once');
    $stale=$signedIn->request('/account/profile');
    httpCheck($stale['status']===302&&$stale['location']==='/login'&&$signedIn->sessionFingerprint()!==$sessionBefore,'Previously authenticated browser loses access and rotates its stale session');
    httpCheck(Store::one($pdo,'SELECT session_id_hash FROM auth_sessions WHERE session_id_hash=UNHEX(?)',array($sessionBefore))===null,'Invalidated old session hash is removed from database storage');
    $reuse=resetHttpFields($another,$token,$replacement);
    httpCheck($another->request('/reset-password',$reuse,$json)['status']===422,'Consumed reset token cannot be reused over HTTP');
    $reuse['token']=$sibling;
    httpCheck($another->request('/reset-password',$reuse,$json)['status']===422,'Sibling reset link is invalid after password change');
    httpCheck(httpLogin($signedIn,$email,$password)['status']===422&&httpLogin($signedIn,$email,$replacement)['status']===303,'Old credentials fail and replacement credentials sign in');
    $signedIn->request('/logout',httpForm($signedIn->request('/help')['body'],'/logout'));
    $logs=(string)@file_get_contents($runtime.'/server-error.log').(string)@file_get_contents($runtime.'/server-out.log');
    httpCheck(strpos($logs,$token)===false&&strpos($logs,$sibling)===false&&strpos($logs,$expired)===false,'Loopback access logs contain no raw reset tokens');
    unset($token,$sibling,$expired,$fields,$bad,$reuse,$password,$replacement);$exitCode=0;
} catch(Throwable $error) {
    fwrite(STDERR,'Reset HTTP failed during '.$stage.' ('.get_class($error).'); private details withheld.'.PHP_EOL);
    if($error->getMessage()==='HTTP acceptance assertion failed.'){fwrite(STDERR,'Failed assertion: '.($GLOBALS['httpLastAssertion']??'unknown').PHP_EOL);}
} finally {
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    if(isset($pdo)&&$userId!==null){
        try{Store::statement($pdo,'UPDATE password_reset_tokens SET used_at=COALESCE(used_at,UTC_TIMESTAMP()) WHERE user_id=?',array($userId));
            Store::statement($pdo,'UPDATE users SET status="deactivated",auth_version=auth_version+1,updated_at=UTC_TIMESTAMP() WHERE id=?',array($userId));
        }catch(Throwable $cleanup){$exitCode=1;fwrite(STDERR,"Reset fixture cleanup needs review.\n");}
    }
}
fwrite(STDOUT,'Reset HTTP assertions: '.($GLOBALS['httpPassed']??0).' passed; exit '.$exitCode.'. Fixture '.$marker.'; audit/hash history retained.'.PHP_EOL);
exit($exitCode);
