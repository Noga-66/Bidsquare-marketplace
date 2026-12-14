<?php
declare(strict_types=1);

use BidSquare\Application;
use BidSquare\Database\Database;
use BidSquare\Middleware\MiddlewarePipeline;
use BidSquare\Middleware\AuthenticationMiddleware;
use BidSquare\Middleware\CsrfMiddleware;
use BidSquare\Middleware\RequestIdMiddleware;
use BidSquare\Middleware\RequireRoleMiddleware;
use BidSquare\Middleware\SecurityHeadersMiddleware;
use BidSquare\Middleware\SessionMiddleware;
use BidSquare\Routing\Router;
use BidSquare\Repositories\UserRepository;
use BidSquare\Services\AuthenticationService;
use BidSquare\Services\LoginRateLimiter;
use BidSquare\Services\LocalResetLinkDelivery;
use BidSquare\Services\PasswordResetService;
use BidSquare\Services\RoleAssignmentService;
use BidSquare\Services\SessionManager;
use BidSquare\Support\Environment;
use BidSquare\Support\ErrorHandler;
use BidSquare\Support\Logger;
use BidSquare\Views\View;

define('BIDSQUARE_ROOT', __DIR__);
require_once BIDSQUARE_ROOT . DIRECTORY_SEPARATOR . 'autoload.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

$environmentFile = BIDSQUARE_ROOT . DIRECTORY_SEPARATOR . '.env';
Environment::load($environmentFile);
$config = require BIDSQUARE_ROOT . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php';
$views = new View(BIDSQUARE_ROOT . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views', 'layouts/main',
    new \BidSquare\Services\PaymentAvailability($config));
$logger = new Logger(BIDSQUARE_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs', $config->logRetentionDays());
$errors = new ErrorHandler($logger, $views);
$errors->register();
$database = Database::getInstance($config, $logger);
$sessions = new SessionManager($database);
$users = new UserRepository($database);
$authentication = new AuthenticationService(
    $database,
    $users,
    $config->appKey(),
    $config->loginMaxAttempts(),
    $config->loginWindowSeconds(),
    $config->loginBlockSeconds(),
    $logger
);
// Web requests never receive an active reset token while storage ACLs are pending.
$localResetDelivery = null;
$passwordResets = new PasswordResetService(
    $database,
    $users,
    new LoginRateLimiter(
        $database,
        $config->appKey(),
        $config->loginMaxAttempts(),
        $config->loginWindowSeconds(),
        $config->loginBlockSeconds(),
        $logger
    ),
    $localResetDelivery,
    $config->appUrl(),
    $config->environment() === 'local'
);
$roleAssignments = new RoleAssignmentService($database);
$router = new Router($views);
$registerRoutes = require BIDSQUARE_ROOT . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'web.php';
$registerRoutes($router, $views, $database, $authentication, $passwordResets, $sessions, $users, $roleAssignments, $logger);

return new Application(
    $router,
    new MiddlewarePipeline(array(
        new RequestIdMiddleware($logger),
        new SecurityHeadersMiddleware(),
        new SessionMiddleware($sessions),
        new CsrfMiddleware($sessions, $views),
        new AuthenticationMiddleware($sessions, $users, $views),
    )),
    $errors,
    $config->maxRequestBodyBytes(),
    $config->maxUploadRequestBytes()
);
