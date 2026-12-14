<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\OrderService;
use BidSquare\Services\CommunityService;
use BidSquare\Services\DisputeService;
use BidSquare\Services\DashboardService;
use BidSquare\Services\ProductListingService;
use BidSquare\Services\AuctionService;
use BidSquare\Services\SessionManager;
use BidSquare\Services\CartService;
use BidSquare\Services\CatalogValidationException;
use BidSquare\Services\AuthorizationException;
use BidSquare\Views\View;

final class MarketplaceController extends BaseController
{
    private $orders; private $community; private $disputes; private $dashboard; private $products; private $auctions; private $sessions; private $cart;

    public function __construct(View $views,OrderService $orders,CommunityService $community,DisputeService $disputes,
        DashboardService $dashboard,ProductListingService $products,AuctionService $auctions,SessionManager $sessions,?CartService $cart=null)
    {
        parent::__construct($views);
        $this->orders=$orders; $this->community=$community; $this->disputes=$disputes;
        $this->dashboard=$dashboard; $this->products=$products; $this->auctions=$auctions; $this->sessions=$sessions;
        $this->cart=$cart??new CartService($products,$sessions);
    }

    public function page(Request $request,string $page): Response
    {
        $user=$request->attribute('auth_user');
        if(!is_array($user)||!isset($user['id'])){return self::redirect('/login');}
        $id=self::id($request->query(),'id'); $uid=(int)$user['id'];
        $pageNumber=self::id($request->query(),'page',1);
        $data=array('authUser'=>$user,'csrfToken'=>$this->sessions->csrfToken(),'pageNumber'=>$pageNumber);
        try{
            switch($page){
                case 'dashboard':
                    $this->auctions->finalizeDue(10, $uid);
                    $this->orders->expireDue(20, $uid);
                    $data['overview']=$this->dashboard->overview($uid); $data['title']='Dashboard'; break;
                case 'profile':
                    return $this->profilePage($user);
                case 'checkout':
                    return $this->checkoutPage($request,$user);
                case 'orders':
                    $rows=$this->orders->listing($uid,$pageNumber,true);
                    $data['hasNextPage']=count($rows)>30; $data['orders']=array_slice($rows,0,30); $data['title']='Orders'; break;
                case 'order':
                    return $this->orderPage($user, $id);
                case 'library':
                    return $this->libraryPage($user);
                case 'notifications': $data['notifications']=$this->community->notifications($uid); $data['title']='Notifications'; break;
                case 'disputes':
                    $rows=$this->disputes->listing($uid,$pageNumber,true);
                    $data['hasNextPage']=count($rows)>30; $data['disputes']=array_slice($rows,0,30); $data['title']='Cases and returns'; break;
                case 'dispute':
                    return $this->disputePage($user, $id, $pageNumber);
                case 'admin':
                    $section=self::value($request->query(),'section','users');
                    return $this->adminPage($request, $user, $section, $pageNumber);
                default: throw new CatalogValidationException('Page was not found.');
            }
            return $this->render('marketplace/'.$page,$data);
        }catch(CatalogValidationException $e){return $this->error($e->getMessage(),422,$data);}
        catch(AuthorizationException $e){return $this->error('You do not have access to this record.',403,$data);}
    }

    public function mutate(Request $request,string $action): Response
    {
        $user=$request->attribute('auth_user');
        if(!is_array($user)||!isset($user['id'])){return self::redirect('/login');}
        $uid=(int)$user['id']; $form=$request->form(); $id=self::id($form,'id');
        $destination='/dashboard';
        $jsonDelete = $action === 'delete_search' && stripos((string) $request->header('Accept'), 'application/json') !== false;
        try{
            switch($action){
                case 'checkout':
                    if(!$this->orders->paymentsAvailable()){throw new CatalogValidationException(\BidSquare\Services\PaymentAvailability::UNAVAILABLE_MESSAGE);}
                    $selection=$this->checkoutSelection($request);
                    $quantities=$form['quantities']??array();
                    if(!is_array($quantities)||!$quantities){throw new CatalogValidationException('Select products before checking out.');}
                    $this->cart->quote($quantities,$uid); // Validate canonical IDs/quantities; totals are never accepted from the browser.
                    $submittedIds=array_keys($quantities); $selectedIds=array_keys($selection['quantities']);
                    sort($submittedIds,SORT_NUMERIC); sort($selectedIds,SORT_NUMERIC);
                    if($submittedIds!==$selectedIds){throw new CatalogValidationException('Your selection changed. Review the basket before checking out.');}
                    $id=$this->orders->checkout($uid,$form);
                    if($selection['source']==='cart'){$this->cart->removeCheckedOut($quantities);}
                    $destination='/order?id='.$id; break;
                case 'address': $this->orders->confirmAuctionAddress($uid,$id,$form); $destination='/order?id='.$id; break;
                case 'payment': $this->orders->pay($uid,$id,self::value($form,'key'),self::value($form,'outcome')); $destination='/order?id='.$id; break;
                case 'attempt': $this->orders->newAttempt($uid,$id); $destination='/order?id='.$id; break;
                case 'ship': $this->orders->ship($uid,$id,$form); $destination='/order?id='.$id; break;
                case 'complete': $this->orders->complete($uid,$id); $destination='/order?id='.$id; break;
                case 'profile': $this->community->saveProfile($uid,$form); $destination='/account/profile'; break;
                case 'watch': $this->community->watch($uid,$id,self::value($form,'operation')==='remove'); $destination='/watchlist'; break;
                case 'search':
                    $this->community->saveSearch($uid,$form);
                    $this->sessions->flash('library_message', 'Search saved.');
                    $destination='/watchlist'; break;
                case 'delete_search':
                    $this->community->deleteSearch($uid,$id);
                    if ($jsonDelete) {
                        return Response::json(['deleted'=>true,'id'=>$id,'message'=>'Saved search deleted.'])
                            ->withHeader('Cache-Control','no-store');
                    }
                    $this->sessions->flash('library_message', 'Saved search deleted.');
                    $destination='/watchlist'; break;
                case 'read': $this->community->markRead($uid,$id); $destination='/notifications'; break;
                case 'review': $this->community->review($uid,$id,$form); $destination='/order?id='.$id.'#review'; break;
                case 'case_open': $id=$this->disputes->open($uid,$id,$form); $destination='/dispute?id='.$id; break;
                case 'case_message': $replyPage=$this->disputes->message($uid,$id,$form); $destination='/dispute?id='.$id.'&page='.$replyPage; break;
                case 'case_claim': $this->disputes->claim($uid,$id); $destination='/dispute?id='.$id; break;
                case 'case_status': $this->disputes->transition($uid,$id,$form); $destination='/dispute?id='.$id; break;
                case 'account_status':
                    $this->dashboard->accountStatus($uid,$id,self::value($form,'status'));
                    $this->sessions->flash('admin_message','Account #' . $id . ' status updated.');
                    $destination='/admin/manage?section=users'; break;
                case 'region': $this->dashboard->region($uid,$form); $destination='/admin/manage?section=regions'; break;
                case 'review_moderation': $this->dashboard->moderateReview($uid,$id,self::value($form,'status')); $destination='/admin/manage?section=reviews'; break;
                default: throw new CatalogValidationException('Action was not found.');
            }
            return self::redirect($destination);
        }catch(CatalogValidationException $e){
            if ($jsonDelete) {return Response::json(['error'=>$e->getMessage()],422)->withHeader('Cache-Control','no-store');}
            if($action==='checkout'){return $this->checkoutPage($request,$user,$e->getMessage(),$form);}
            if($action==='profile'){return $this->profilePage($user,$e->getMessage(),$form);}
            if(in_array($action,array('address','ship','review','case_open'),true)&&$id>0){
                try{return $this->orderPage($user,$id,$e->getMessage(),$form,$action);}
                catch(AuthorizationException|CatalogValidationException $ignored){}
            }
            if(in_array($action,array('case_message','case_status'),true)&&$id>0){
                try{return $this->disputePage($user,$id,1,$e->getMessage(),$form,$action);}
                catch(AuthorizationException|CatalogValidationException $ignored){}
            }
            if($action==='search'){return $this->libraryPage($user,$e->getMessage(),$form);}
            if(in_array($action,array('region','review_moderation'),true)){
                return $this->adminPage($request,$user,$action==='region'?'regions':'reviews',1,$e->getMessage(),$form);
            }
            return $this->error($e->getMessage(),422,array('authUser'=>$user,'csrfToken'=>$this->sessions->csrfToken()));
        }
        catch(AuthorizationException $e){return $this->error('You do not have permission for this action.',403,array('authUser'=>$user,'csrfToken'=>$this->sessions->csrfToken()));}
    }

    public function notificationFeed(Request $request): Response
    {
        $user=$request->attribute('auth_user');
        if(!is_array($user)||!isset($user['id'])){return Response::json(array('error'=>'Authentication required.'),401)->withHeader('Cache-Control','no-store');}
        return Response::json(array('notifications'=>$this->community->notifications((int)$user['id'],true)))->withHeader('Cache-Control','no-store');
    }

    public function seller(Request $request): Response
    {
        $data=array('authUser'=>$request->attribute('auth_user'),
            'csrfToken'=>$this->sessions->isStarted()?$this->sessions->csrfToken():null);
        $pageNumber=self::id($request->query(),'page',1);
        $seller=$this->community->sellerProfile(self::id($request->query(),'id'),$pageNumber);
        if($seller===null){return $this->render('errors/404',array_merge($data,array('title'=>'Seller not found')),404);}
        return $this->render('marketplace/seller',array_merge($data,array('title'=>$seller['display_name'],'seller'=>$seller,'pageNumber'=>$pageNumber)));
    }

    private function orderPage(array $user,int $id,?string $error=null,array $old=array(),string $oldAction=''): Response
    {
        $uid=(int)$user['id'];
        $profile=$this->community->profile($uid);
        if($oldAction==='address'){
            foreach(array('recipient_name'=>'display_name','phone'=>'phone','address'=>'address','region_id'=>'region_id') as $field=>$profileField){
                if(isset($old[$field])&&is_string($old[$field])){$profile[$profileField]=$old[$field];}
            }
        }
        return $this->render('marketplace/order',array(
            'authUser'=>$user,'csrfToken'=>$this->sessions->csrfToken(),'title'=>'Order #'.$id,
            'order'=>$this->orders->detail($uid,$id),'regions'=>$this->orders->regions(),
            'profile'=>$profile,'error'=>$error,'old'=>$old,'oldAction'=>$oldAction,
        ),$error===null?200:422);
    }

    private function libraryPage(array $user,?string $error=null,array $oldSearch=array()): Response
    {
        return $this->render('marketplace/library',array(
            'authUser'=>$user,'csrfToken'=>$this->sessions->csrfToken(),'title'=>'Watchlist and saved searches',
            'library'=>$this->community->library((int)$user['id']),
            'notice'=>$this->sessions->flash('library_message'),'error'=>$error,'oldSearch'=>$oldSearch,
        ),$error===null?200:422);
    }

    private function disputePage(array $user,int $id,int $pageNumber=1,?string $error=null,array $old=array(),string $oldAction=''): Response
    {
        return $this->render('marketplace/dispute',array(
            'authUser'=>$user,'csrfToken'=>$this->sessions->csrfToken(),'pageNumber'=>$pageNumber,
            'title'=>'Case #'.$id,'case'=>$this->disputes->detail((int)$user['id'],$id,$pageNumber),
            'error'=>$error,'old'=>$old,'oldAction'=>$oldAction,
        ),$error===null?200:422);
    }

    private function adminPage(Request $request,array $user,string $section,int $pageNumber=1,?string $error=null,array $old=array()): Response
    {
        $search=trim(self::value($request->query(),'q'));
        $rows=$this->dashboard->adminRecords((int)$user['id'],$section,$pageNumber,true,$search);
        return $this->render('marketplace/admin',array(
            'authUser'=>$user,'csrfToken'=>$this->sessions->csrfToken(),'pageNumber'=>$pageNumber,
            'search'=>$search,'notice'=>$this->sessions->flash('admin_message'),
            'hasNextPage'=>count($rows)>50,'records'=>array_slice($rows,0,50),
            'section'=>$section,'title'=>'Administration: '.ucfirst($section),
            'error'=>$error,'old'=>$old,
        ),$error===null?200:422);
    }

    private function profilePage(array $user,?string $error=null,array $old=array()): Response
    {
        $profile=$this->community->profile((int)$user['id']);
        foreach(array('display_name','phone','address','region_id') as $field){
            if(isset($old[$field])&&is_string($old[$field])){$profile[$field]=$old[$field];}
        }
        return $this->render('marketplace/profile',array(
            'authUser'=>$user,'csrfToken'=>$this->sessions->csrfToken(),'title'=>'Profile and address',
            'profile'=>$profile,'regions'=>$this->orders->regions(),'error'=>$error,
        ),$error===null?200:422);
    }

    private function checkoutPage(Request $request,array $user,?string $error=null,array $old=array()): Response
    {
        $data=array('authUser'=>$user,'csrfToken'=>$this->sessions->csrfToken(),'title'=>'Checkout');
        if(!$this->orders->paymentsAvailable()){
            return $this->render('marketplace/checkout',$data,503);
        }
        try{
            $selection=$this->checkoutSelection($request);
            if(!$selection['quantities']){throw new CatalogValidationException('Your basket is empty. Add a product before checking out.');}
            $this->orders->expireForProducts(array_keys($selection['quantities']));
            $quantities=$selection['quantities'];
            if(isset($old['quantities'])&&is_array($old['quantities'])){
                $submittedIds=array_keys($old['quantities']); $selectedIds=array_keys($quantities);
                sort($submittedIds,SORT_NUMERIC); sort($selectedIds,SORT_NUMERIC);
                if($submittedIds===$selectedIds){
                    try{$this->cart->quote($old['quantities'],(int)$user['id']); $quantities=$old['quantities'];}
                    catch(CatalogValidationException $ignored){/* Keep invalid text only in form controls, never in the quote. */}
                }
            }
            $profile=$this->community->profile((int)$user['id']);
            foreach(array('recipient_name'=>'display_name','phone'=>'phone','address'=>'address','region_id'=>'region_id') as $field=>$profileField){
                if(isset($old[$field])&&is_string($old[$field])){$profile[$profileField]=$old[$field];}
            }
            return $this->render('marketplace/checkout',array_merge($data,array(
                'cart'=>$this->cart->quote($quantities,(int)$user['id']),
                'profile'=>$profile,'regions'=>$this->orders->regions(),'old'=>$old,'error'=>$error,
                'checkoutSource'=>$selection['source'],'checkoutProductId'=>$selection['product_id'],
            )),$error===null?200:422);
        }catch(CatalogValidationException $failure){return $this->error($error??$failure->getMessage(),422,$data);}
    }

    /** A posted basket may change quantities, but cannot inject products outside the reviewed selection. */
    private function checkoutSelection(Request $request): array
    {
        $posted=$request->method()==='POST';
        $input=$posted?$request->form():$request->query();
        $source=$posted?self::value($input,'source'):(($input['cart']??null)==='1'?'cart':'direct');
        if($source==='cart'){
            return array('source'=>'cart','product_id'=>0,'quantities'=>$this->cart->quantities());
        }
        if($source!==''&&$source!=='direct'){throw new CatalogValidationException('Choose a valid checkout selection.');}
        $productId=self::id($input,$posted?'product_id':'id');
        // Older direct-buy forms contain only one quantities entry.
        if($posted&&$source===''&&$productId===0&&isset($input['quantities'])&&is_array($input['quantities'])&&count($input['quantities'])===1){
            $key=(string)array_key_first($input['quantities']);
            if(preg_match('/\A[1-9][0-9]{0,17}\z/',$key)){$productId=(int)$key;}
        }
        if($productId===0){throw new CatalogValidationException('Choose an available fixed-price listing or open your basket.');}
        return array('source'=>'direct','product_id'=>$productId,'quantities'=>array($productId=>'1'));
    }

    private function error(string $message,int $status,array $data): Response
    {
        return $this->render('marketplace/error',array_merge($data,array('title'=>'Unable to complete request','message'=>$message)),$status);
    }

    private static function value(array $input,string $key,string $default=''): string
    {return isset($input[$key])&&is_string($input[$key])?$input[$key]:$default;}

    private static function id(array $input,string $key,int $default=0): int
    {
        $value=self::value($input,$key);
        return preg_match('/\A[1-9][0-9]{0,17}\z/',$value)?(int)$value:$default;
    }

    private static function redirect(string $path): Response
    {return new Response('',303,array('Location'=>$path,'Cache-Control'=>'no-store'));}
}
