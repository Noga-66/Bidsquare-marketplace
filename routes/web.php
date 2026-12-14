<?php
declare(strict_types=1);

use BidSquare\Controllers\HealthController;
use BidSquare\Controllers\HomeController;
use BidSquare\Controllers\AuthController;
use BidSquare\Controllers\AccountController;
use BidSquare\Controllers\RoleController;
use BidSquare\Controllers\CatalogController;
use BidSquare\Controllers\AuctionController;
use BidSquare\Database\Database;
use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Middleware\RequireRoleMiddleware;
use BidSquare\Repositories\UserRepository;
use BidSquare\Routing\Router;
use BidSquare\Services\AuthenticationService;
use BidSquare\Services\PasswordResetService;
use BidSquare\Services\RoleAssignmentService;
use BidSquare\Services\CategoryService;
use BidSquare\Services\ProductImageService;
use BidSquare\Services\ProductListingService;
use BidSquare\Services\AuctionService;
use BidSquare\Services\SessionManager;
use BidSquare\Views\View;
use BidSquare\Support\Logger;

return function (
    Router $router,
    View $views,
    Database $database,
    AuthenticationService $authentication,
    PasswordResetService $passwordResets,
    SessionManager $sessions,
    UserRepository $users,
    RoleAssignmentService $roleAssignments,
    Logger $logger
): void {
    $home = new HomeController($views, new ProductListingService($database), new CategoryService($database), $sessions,
        new \BidSquare\Services\CommunityService($database));
    $health = new HealthController($database);
    $auth = new AuthController($views, $authentication, $passwordResets, $sessions, $logger);
    $account = new AccountController($views, $sessions);
    $roleController = new RoleController($roleAssignments, $sessions, $views);
    $adminUsers = new \BidSquare\Controllers\AdminUserController($views, new \BidSquare\Services\AdminUserService($database), $sessions);
    $adminOnly = new RequireRoleMiddleware(array('admin'), $views);
    $sellerOnly = new RequireRoleMiddleware(array('seller'), $views);
    $buyerOrSeller = new RequireRoleMiddleware(array('buyer', 'seller'), $views);
    $productListings = new ProductListingService($database);
    $catalog = new CatalogController(
        $views,
        new CategoryService($database),
        $productListings,
        new ProductImageService($database, BIDSQUARE_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'products', $logger, getenv('UPLOAD_STORAGE_VERIFIED') === 'true'),
        $sessions
    );
    $auctionController = new AuctionController($views, new AuctionService($database), $productListings, $sessions);
    $cartService = new \BidSquare\Services\CartService($productListings, $sessions);
    $orderService = new \BidSquare\Services\OrderService($database);
    $cartController = new \BidSquare\Controllers\CartController($views, $cartService, $sessions, $orderService);
    $router->get('/cart', array($cartController, 'show'));
    foreach (array('add', 'update', 'remove') as $cartAction) {
        $router->post('/cart/' . $cartAction, function (Request $request) use ($cartController, $cartAction): Response {
            return $cartController->mutate($request, $cartAction);
        });
    }
    $marketplace = new \BidSquare\Controllers\MarketplaceController($views,
        $orderService, new \BidSquare\Services\CommunityService($database),
        new \BidSquare\Services\DisputeService($database), new \BidSquare\Services\DashboardService($database),
        $productListings, new AuctionService($database), $sessions, $cartService);
    $memberOnly = new RequireRoleMiddleware(array('buyer','seller','support','admin'), $views);
    $staffOnly = new RequireRoleMiddleware(array('support','admin'), $views);
    $pages = array('/dashboard'=>'dashboard','/account/profile'=>'profile','/checkout'=>'checkout',
        '/orders'=>'orders','/order'=>'order','/watchlist'=>'library','/notifications'=>'notifications',
        '/disputes'=>'disputes','/dispute'=>'dispute','/admin/manage'=>'admin');
    foreach ($pages as $path=>$page) {
        $guard=$page==='admin'?$adminOnly:(in_array($page,array('checkout','library'),true)?$buyerOrSeller:$memberOnly);
        $router->get($path,function(Request $request) use($guard,$marketplace,$page): Response {
            return $guard->process($request,function(Request $authorized) use($marketplace,$page): Response {
                return $marketplace->page($authorized,$page);
            });
        });
    }
    $actions=array('/checkout'=>'checkout','/order/address'=>'address','/order/pay'=>'payment',
        '/order/attempt'=>'attempt','/order/ship'=>'ship','/order/complete'=>'complete','/account/profile'=>'profile',
        '/watchlist'=>'watch','/searches'=>'search','/searches/delete'=>'delete_search','/notifications/read'=>'read',
        '/order/review'=>'review','/dispute/open'=>'case_open','/dispute/message'=>'case_message',
        '/dispute/claim'=>'case_claim','/dispute/status'=>'case_status','/admin/account-status'=>'account_status',
        '/admin/regions'=>'region','/admin/reviews'=>'review_moderation');
    foreach($actions as $path=>$action){
        $guard=strpos($path,'/admin/')===0?$adminOnly:($action==='ship'?$sellerOnly:
            (in_array($action,array('case_claim','case_status'),true)?$staffOnly:$memberOnly));
        $router->post($path,function(Request $request) use($guard,$marketplace,$action): Response {
            return $guard->process($request,function(Request $authorized) use($marketplace,$action): Response {
                return $marketplace->mutate($authorized,$action);
            });
        });
    }
    $router->get('/notifications/feed',function(Request $request) use($memberOnly,$marketplace): Response {
        return $memberOnly->process($request,array($marketplace,'notificationFeed'));
    });
    $router->get('/seller-profile',array($marketplace,'seller'));

    $router->get('/', array($home, 'index'));
    $router->get('/help', array($home, 'help'));
    $router->get('/health', array($health, 'show'));
    $router->get('/register', array($auth, 'registerForm'));
    $router->post('/register', array($auth, 'register'));
    $router->get('/login', array($auth, 'loginForm'));
    $router->post('/login', array($auth, 'login'));
    $router->post('/logout', array($auth, 'logout'));
    $router->get('/forgot-password', array($auth, 'forgotForm'));
    $router->post('/forgot-password', array($auth, 'forgot'));
    $router->get('/reset-password', array($auth, 'resetForm'));
    $router->post('/reset-password', array($auth, 'reset'));
    $router->get('/account', array($account, 'show'));
    $router->get('/account/suspended', array($account, 'suspended'));
    $router->get('/access-denied', function (Request $request) use ($views): Response {
        return Response::html($views->render('errors/403', array(
            'title' => 'Access denied',
            'message' => 'You do not have permission to access this page.',
        )), 403);
    });
    $router->get('/admin/users/create', function (Request $request) use ($adminOnly, $adminUsers): Response {
        return $adminOnly->process($request, [$adminUsers, 'create']);
    });
    $router->post('/admin/users/create', function (Request $request) use ($adminOnly, $adminUsers): Response {
        return $adminOnly->process($request, [$adminUsers, 'create']);
    });
    $router->get('/admin/users/edit', function (Request $request) use ($adminOnly, $adminUsers): Response {
        return $adminOnly->process($request, [$adminUsers, 'edit']);
    });
    $router->post('/admin/users/update', function (Request $request) use ($adminOnly, $adminUsers): Response {
        return $adminOnly->process($request, [$adminUsers, 'edit']);
    });
    $router->post('/admin/roles', function (Request $request) use ($adminOnly, $roleController): Response {
        return $adminOnly->process($request, function (Request $authorized) use ($roleController): Response {
            return $roleController->assign($authorized);
        });
    });

    $router->get('/products', array($catalog, 'index'));
    $router->get('/products/ajax-search', array($catalog, 'ajaxSearch'));
    $router->get('/feed', array($catalog, 'feed'));
    $router->get('/category', array($catalog, 'category'));
    $router->get('/category/jewelry-watches', array($catalog, 'jewelryWatches'));
    $router->get('/compare', array($catalog, 'compare'));
    $router->get('/product', array($catalog, 'show'));
    $router->get('/product-image', array($catalog, 'image'));
    $router->get('/product-image-preview', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, array($catalog, 'imagePreview'));
    });
    $router->get('/products/create', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, function (Request $authorized) use ($catalog): Response {
            return $catalog->createForm($authorized);
        });
    });
    $router->post('/products/create', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, array($catalog, 'create'));
    });
    $router->get('/products/edit', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, array($catalog, 'editForm'));
    });
    $router->post('/products/update', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, array($catalog, 'update'));
    });
    $router->post('/products/submit', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, array($catalog, 'submit'));
    });
    $router->get('/auctions/setup', function (Request $request) use ($sellerOnly, $auctionController): Response {
        return $sellerOnly->process($request, array($auctionController, 'setupForm'));
    });
    $router->post('/auctions/setup', function (Request $request) use ($sellerOnly, $auctionController): Response {
        return $sellerOnly->process($request, array($auctionController, 'create'));
    });
    $router->post('/auctions/reschedule', function (Request $request) use ($sellerOnly, $auctionController): Response {
        return $sellerOnly->process($request, array($auctionController, 'update'));
    });
    $router->get('/auction', array($auctionController, 'show'));
    $router->get('/auction/state', array($auctionController, 'state'));
    $router->post('/auction/bid', function (Request $request) use ($buyerOrSeller, $auctionController): Response {
        return $buyerOrSeller->process($request, array($auctionController, 'bid'));
    });
    $router->post('/products/archive', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, array($catalog, 'archive'));
    });
    $router->post('/products/images/add', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, array($catalog, 'uploadImage'));
    });
    $router->post('/products/images/remove', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, array($catalog, 'removeImage'));
    });
    $router->get('/seller/products', function (Request $request) use ($sellerOnly, $catalog): Response {
        return $sellerOnly->process($request, array($catalog, 'sellerIndex'));
    });
    $router->get('/admin/products', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'moderation'));
    });
    $router->get('/admin/products/image-preview', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'moderationImage'));
    });
    $router->post('/admin/products/review', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'review'));
    });
    $router->get('/admin/products/images/preview', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, [$catalog, 'adminImage']);
    });
    $router->post('/admin/products/images/add', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, [$catalog, 'adminUploadImage']);
    });
    $router->post('/admin/products/images/remove', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, [$catalog, 'adminRemoveImage']);
    });
    $router->get('/admin/products/create', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, [$catalog, 'adminCreateForm']);
    });
    $router->post('/admin/products/create', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, [$catalog, 'adminCreate']);
    });
    $router->get('/admin/products/edit', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'adminEditForm'));
    });
    $router->post('/admin/products/update', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'adminUpdate'));
    });
    $router->post('/admin/products/archive', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'adminArchive'));
    });
    $router->get('/admin/categories', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'categories'));
    });
    $router->post('/admin/categories/create', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'createCategory'));
    });
    $router->post('/admin/categories/update', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'updateCategory'));
    });
    $router->post('/admin/categories/toggle', function (Request $request) use ($adminOnly, $catalog): Response {
        return $adminOnly->process($request, array($catalog, 'toggleCategory'));
    });
};
