<?php
declare(strict_types=1);

// Explicit local test fixtures only. No real offers, credentials, uploads, or fee schedule are imported.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Repositories\UserRepository;
use BidSquare\Services\MarketplaceAccess;
use BidSquare\Services\RoleAssignmentService;
use BidSquare\Services\ProductListingService;
use BidSquare\Services\CategoryService;
use BidSquare\Services\CommunityService;
use BidSquare\Services\AuctionService;
use BidSquare\Services\ProductImageValidator;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;
use BidSquare\Support\ProductAttributes;

Environment::load(dirname(__DIR__).'/.env');
$config=AppConfig::fromEnvironment();
if(count($argv)!==3 || $argv[1]!=='--seed-test-demo' || !preg_match('/\A--actor-admin=([1-9][0-9]*)\z/',$argv[2],$match)
    || !in_array($config->environment(),array('local','test'),true)
    || !preg_match('/\A[A-Za-z0-9_]+_test\z/',$config->databaseName())
    || !in_array($config->databaseHost(),array('127.0.0.1','localhost'),true)) {
    fwrite(STDERR,"Usage: php bin/seed-demo.php --seed-test-demo --actor-admin=ID; requires approved local *_test DB and an existing administrator actor.\n");exit(2);
}
$actor=(int)$match[1]; $root=dirname(__DIR__); $mapPath=$root.'/storage/local-runtime/demo-catalog.json';
try {
    $db=Database::getInstance($config,new Logger($root.'/storage/logs',$config->logRetentionDays()));
    $pdo=$db->connect(); MarketplaceAccess::user($pdo,$actor,array('admin'),false);
    if((string)$pdo->query('SELECT DATABASE()')->fetchColumn()!==$config->databaseName()){throw new RuntimeException('Database selection mismatch.');}
    if(is_file($mapPath)){throw new RuntimeException('Demo catalog already exists; no accounts or products were changed. Passwords are printed only at initial creation.');}
    if(Store::one($pdo,'SELECT id FROM users WHERE email_normalized IN (?,?,?,?)',array('buyer.demo@example.invalid','seller.demo@example.invalid','support.demo@example.invalid','admin.demo@example.invalid'))!==null){throw new RuntimeException('Existing demo-named accounts require manual review; no adoption or password reset attempted.');}
    $manifest=json_decode((string)file_get_contents($root.'/public/assets/demo/manifest.json'),true,512,JSON_THROW_ON_ERROR);
    if(!is_array($manifest)||count($manifest)<8){throw new RuntimeException('Expected at least eight demo illustrations.');}
    foreach($manifest as $entry){
        if(!preg_match('/\A[a-z-]+\.png\z/',$entry['image'])){throw new RuntimeException('Invalid demo image filename.');}
        ProductImageValidator::inspect($root.'/public/assets/demo/'.$entry['image']);
    }
    $users=new UserRepository($db); $roles=new RoleAssignmentService($db); $community=new CommunityService($db);
    $accounts=array(); $ids=array();
    foreach(array('buyer','seller','support','admin') as $role){
        $email=$role.'.demo@example.invalid';
        $password='Demo!'.bin2hex(random_bytes(12));
        $id=$users->createRegisteredUser($email,$email,password_hash($password,PASSWORD_DEFAULT));
        if($role!=='buyer'){$roles->assign($actor,$id,$role);}
        $community->saveProfile($id,array('display_name'=>'Demo '.ucfirst($role),'phone'=>'01000000000','address'=>'Synthetic test address, Cairo, Egypt.','region_id'=>''));
        $ids[$role]=$id; $accounts[]=array('role'=>$role,'email'=>$email,'password'=>$password,'id'=>$id);
    }
    $categories=new CategoryService($db); $categoryIds=array();
    foreach(array_unique(array_column($manifest,'category')) as $name){
        $slug='demo-'.strtolower(trim((string)preg_replace('/[^a-z0-9]+/i','-',$name),'-'));
        $categoryIds[$name]=$categories->create($actor,array('name'=>'Demo '.$name,'slug'=>$slug,'description'=>'Synthetic local demo catalog.','parent_id'=>'','position'=>'0'));
    }
    $products=new ProductListingService($db); $auctions=new AuctionService($db);
    $images=array(); $productIds=array(); $auctionIds=array();
    $now=strtotime((string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn().' UTC');
    foreach($manifest as $entry){
        $isAuction=in_array($entry['slug'],array('camera','watch','record-player','vase'),true);
        $id=$products->create($ids['seller'],array('category_id'=>(string)$categoryIds[$entry['category']],
            'title'=>'Demo | '.$entry['title'],'description'=>'DEMO ONLY: an original illustration and synthetic listing for testing BidSquare. This is not a real item for sale. '.$entry['alt'],
            'condition_label'=>'Demo item','purchase_type'=>$isAuction?'auction':'fixed','price'=>$isAuction?'':$entry['suggested_price_egp'],'stock_on_hand'=>$isAuction?'1':'100'));
        $attrInput=array(); foreach(($entry['attributes'] ?? array()) as $attrKey=>$attrValue){$attrInput['attr_'.$attrKey]=$attrValue;}
        \BidSquare\Support\ProductAttributes::replace($pdo,(int)$id,\BidSquare\Support\ProductAttributes::fromInput($attrInput));
        if($isAuction){
            $auctionIds[]=$auctions->createAuction($ids['seller'],$id,array('starts_at'=>gmdate('Y-m-d H:i:s',$now+600),
                'ends_at'=>gmdate('Y-m-d H:i:s',$now+7*86400),'starting_price'=>$entry['suggested_price_egp'],'minimum_increment'=>'25.00'));
        }
        $products->submit($ids['seller'],$id); $products->moderate($actor,$id,'approve','');
        $images[(string)$id]=$entry['slug']; $productIds[]=$id;
    }
    // Images remain public, source-owned illustrations. Private upload gate is not bypassed or enabled.
    if(!is_dir(dirname($mapPath))&&!mkdir(dirname($mapPath),0750,true)){throw new RuntimeException('Demo metadata directory unavailable.');}
    $map=array('database'=>$config->databaseName(),'seller_id'=>$ids['seller'],'products'=>$productIds,'auctions'=>$auctionIds,'images'=>$images,'demo'=>true);
    if(file_put_contents($mapPath,json_encode($map,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),LOCK_EX)===false){throw new RuntimeException('Demo metadata could not be saved. Retain fixtures and inspect before retrying.');}
    fwrite(STDOUT,json_encode(array('demo'=>true,'products'=>$productIds,'auctions'=>$auctionIds,'accounts'=>$accounts,
        'credentials_notice'=>'Generated local test passwords shown once; never commit or put them in application logs.','uploads_enabled'=>false),JSON_THROW_ON_ERROR).PHP_EOL);
}catch(Throwable $error){fwrite(STDERR,'Demo seeding stopped: '.get_class($error).': '.$error->getMessage().PHP_EOL);exit(1);}
