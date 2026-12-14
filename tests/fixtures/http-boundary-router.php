<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', array('127.0.0.1', '::1'), true)) {
    http_response_code(404); exit;
}
require dirname(__DIR__, 2) . '/autoload.php';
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

$logger = new Logger((string) getenv('BIDSQUARE_BOUNDARY_LOGS'));
$views = new View(dirname(__DIR__, 2) . '/app/Views');
$errors = new ErrorHandler($logger, $views);
$router = new Router($views);
$router->get('/ready', static function (Request $request): Response { return Response::html('ready'); });
$router->get('/error', static function (Request $request): Response { throw new RuntimeException('Private boundary fixture detail'); });
$echo = static function (Request $request): Response { return Response::json(array('accepted' => true)); };
$router->post('/echo', $echo);
$router->post('/products/images/add', $echo);
$router->post('/admin/products/images/add', $echo);
(new Application($router, new MiddlewarePipeline(array(new RequestIdMiddleware($logger),new SecurityHeadersMiddleware())), $errors, 128, 5000000))->handleGlobals()->send();
