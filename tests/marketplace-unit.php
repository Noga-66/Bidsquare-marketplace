<?php
declare(strict_types=1);

// Included by run.php; no database connection, uploads, or application-server requests.
runTest('Production default services reject simulated payments and commitments before database access', function (): void {
    $names = array('APP_ENV','APP_DEBUG','APP_KEY');
    $saved = array(); foreach ($names as $name) { $saved[$name] = getenv($name); }
    try {
        putenv('APP_ENV=production'); putenv('APP_DEBUG=false'); putenv('APP_KEY=' . str_repeat('a', 64));
        $unavailable = \BidSquare\Database\Database::getInstance();
        // The default constructors must use the runtime environment, never this DB's test label.
        $orders = new \BidSquare\Services\OrderService($unavailable);
        $auctions = new \BidSquare\Services\AuctionService($unavailable);
        check(!$orders->paymentsAvailable(), 'Production default service enabled simulated payments.');
        $attempts = array(
            static function () use ($orders): void { $orders->pay(4, 9, str_repeat('b', 64), 'success'); },
            static function () use ($orders): void { $orders->pay(4, 9, str_repeat('b', 64), 'failure'); },
            static function () use ($orders): void { $orders->newAttempt(4, 9); },
            static function () use ($orders): void { $orders->checkout(4, array()); },
            static function () use ($orders): void { $orders->confirmAuctionAddress(4, 9, array()); },
            static function () use ($auctions): void { $auctions->placeBid(4, 7, '1500.00'); },
        );
        foreach ($attempts as $attempt) {
            $denied = false;
            try { $attempt(); } catch (\BidSquare\Services\CatalogValidationException $error) {
                $denied = $error->getMessage() === \BidSquare\Services\PaymentAvailability::UNAVAILABLE_MESSAGE;
            }
            check($denied, 'Production action was not rejected before opening the unavailable database.');
        }
        foreach (array('local','test') as $environment) {
            putenv('APP_ENV=' . $environment);
            $enabled = new \BidSquare\Services\OrderService($unavailable);
            check($enabled->paymentsAvailable(), 'Local/test runtime lost simulation access.');
            try { $enabled->pay(4, 9, 'invalid-key', 'success'); }
            catch (\BidSquare\Services\CatalogValidationException $error) {
                check(strpos($error->getMessage(), 'valid simulated payment attempt') !== false, 'Local/test payment did not reach ordinary validation.');
            }
        }
    } finally {
        foreach ($saved as $name=>$value) { putenv($value === false ? $name : $name . '=' . $value); }
    }
},$passed,$failed);

runTest('EGP uses exact piastres and canonical decimal strings', function (): void {
    foreach (array('0'=>0,'0.01'=>1,'12.3'=>1230,'9999999999.99'=>999999999999) as $value=>$expected) {
        check(\BidSquare\Support\Money::cents((string)$value)===$expected,'EGP amount was rounded or parsed incorrectly.');
        check(\BidSquare\Support\Money::cents(\BidSquare\Support\Money::decimal($expected))===$expected,'EGP round trip lost precision.');
    }
    check(\BidSquare\Support\Money::decimal(\BidSquare\Support\Money::cents('0.10')+\BidSquare\Support\Money::cents('0.20'))==='0.30','EGP addition used floating-point arithmetic.');
},$passed,$failed);

runTest('EGP display preserves exact piastres while grouping thousands', function (): void {
    foreach (array('0'=>'0.00','0.01'=>'0.01','999.9'=>'999.90','1000.01'=>'1,000.01','820000.00'=>'820,000.00','9999999999.99'=>'9,999,999,999.99') as $amount=>$display) {
        check(\BidSquare\Support\Money::display((string) $amount)===$display, 'Displayed EGP amount lost digits or precision.');
        check(\BidSquare\Support\Money::cents(str_replace(',', '', $display))===\BidSquare\Support\Money::cents((string) $amount), 'Display grouping changed the monetary value.');
    }
},$passed,$failed);

runTest('EGP rejects unsafe formats and decimal overflow',function():void{
    foreach(array('-1','1e3','NaN','1.001','1,000',' 1','10000000000','01','') as $value){
        $rejected=false;
        try{\BidSquare\Support\Money::cents($value);}catch(\BidSquare\Services\CatalogValidationException $error){$rejected=true;}
        check($rejected,'Invalid EGP value was accepted.');
    }
    foreach(array(-1,1000000000000) as $value){
        $rejected=false;
        try{\BidSquare\Support\Money::decimal($value);}catch(\BidSquare\Services\CatalogValidationException $error){$rejected=true;}
        check($rejected,'Out-of-range decimal was accepted.');
    }
},$passed,$failed);

runTest('Marketplace text validation counts UTF-8 characters',function():void{
    check(\BidSquare\Services\MarketplaceAccess::text(array('name'=>'  Cairo  '),'name',2,5)==='Cairo','Text was not trimmed.');
    $rejected=false;
    try{\BidSquare\Services\MarketplaceAccess::text(array('name'=>array('bad')),'name',2,5);}catch(\BidSquare\Services\CatalogValidationException $error){$rejected=true;}
    check($rejected,'Array input was accepted as text.');
    $rejected=false;
    try{\BidSquare\Services\MarketplaceAccess::text(array('name'=>"\xFF"),'name',1,100);}catch(\BidSquare\Services\CatalogValidationException $error){$rejected=true;}
    check($rejected,'Malformed UTF-8 was accepted.');
},$passed,$failed);

runTest('Buyer dashboard excludes staff tools',function():void{
    $views=new \BidSquare\Views\View(dirname(__DIR__).'/app/Views');
    $html=$views->render('marketplace/dashboard',array('title'=>'Dashboard','csrfToken'=>'token','overview'=>array('roles'=>array('buyer'),'purchases'=>array(),'bids'=>array())));
    check(strpos($html,'href="/watchlist"')!==false,'Buyer watchlist navigation is missing.');
    check(strpos($html,'href="/admin/manage"')===false,'Buyer was shown administrator tools.');
    check(strpos($html,'href="/products/create"')===false,'Buyer was shown seller listing creation.');
},$passed,$failed);

runTest('Notification content is escaped and link IDs are numeric',function():void{
    $views=new \BidSquare\Views\View(dirname(__DIR__).'/app/Views');
    $html=$views->render('marketplace/notifications',array('title'=>'Notifications','csrfToken'=>'<unsafe>',
        'notifications'=>array(array('id'=>1,'type'=>'<script>alert(1)</script>','payload'=>'{"order_id":"1\" onclick=\"evil"}', 'read_at'=>null,'created_at'=>'2026-12-07 12:00:00'))));
    check(strpos($html,'<script>alert(1)</script>')===false,'Notification type was rendered as HTML.');
    check(strpos($html,'href="/order?id=1"')!==false,'Notification link was not coerced to a safe integer ID.');
    check(strpos($html,'value="&lt;unsafe&gt;"')!==false,'CSRF value was not escaped.');
},$passed,$failed);
