<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'autoload.php';

use BidSquare\Application;
use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Middleware\MiddlewarePipeline;
use BidSquare\Middleware\RequestIdMiddleware;
use BidSquare\Middleware\SecurityHeadersMiddleware;
use BidSquare\Routing\Router;
use BidSquare\Support\ErrorHandler;
use BidSquare\Support\Logger;
use BidSquare\Views\View;

$root = dirname(__DIR__, 2);
$logDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-http-error-' . getmypid();
$logger = new Logger($logDirectory);
$views = new View($root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views');
$errors = new ErrorHandler($logger, $views);
$router = new Router($views);
$router->get('/__error', function (Request $request): Response {
    throw new RuntimeException('private smoke-test detail');
});
$application = new Application(
    $router,
    new MiddlewarePipeline(array(new RequestIdMiddleware($logger), new SecurityHeadersMiddleware())),
    $errors
);
$application->handleGlobals()->send();
