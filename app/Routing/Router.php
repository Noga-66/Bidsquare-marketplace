<?php
declare(strict_types=1);

namespace BidSquare\Routing;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Views\View;
use InvalidArgumentException;

final class Router
{
    private const METHODS = array('GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS');

    private $routes = array();
    private $views;

    public function __construct(View $views)
    {
        $this->views = $views;
    }

    public function add(string $method, string $path, callable $handler): void
    {
        $method = strtoupper($method);
        if (!in_array($method, self::METHODS, true)) {
            throw new InvalidArgumentException('Unsupported route method.');
        }
        if ($path === '' || $path[0] !== '/' || $path !== Request::normalizePath($path) || strpos($path, '?') !== false) {
            throw new InvalidArgumentException('Route paths must be normalized absolute paths.');
        }
        if (isset($this->routes[$path][$method])) {
            throw new InvalidArgumentException('A route is already registered for this method and path.');
        }
        $this->routes[$path][$method] = $handler;
    }

    public function get(string $path, callable $handler): void { $this->add('GET', $path, $handler); }
    public function head(string $path, callable $handler): void { $this->add('HEAD', $path, $handler); }
    public function post(string $path, callable $handler): void { $this->add('POST', $path, $handler); }
    public function put(string $path, callable $handler): void { $this->add('PUT', $path, $handler); }
    public function patch(string $path, callable $handler): void { $this->add('PATCH', $path, $handler); }
    public function delete(string $path, callable $handler): void { $this->add('DELETE', $path, $handler); }
    public function options(string $path, callable $handler): void { $this->add('OPTIONS', $path, $handler); }

    public function dispatch(Request $request): Response
    {
        $response = $this->dispatchRoute($request);
        return $request->method() === 'HEAD'
            ? new Response('', $response->status(), $response->headers()) : $response;
    }

    private function dispatchRoute(Request $request): Response
    {
        $path = $request->path();
        if (!isset($this->routes[$path])) {
            return Response::html($this->views->render('errors/404', array('title' => 'Page not found')), 404);
        }

        $available = array_keys($this->routes[$path]);
        if (in_array('GET', $available, true) && !in_array('HEAD', $available, true)) {
            $available[] = 'HEAD';
        }
        $method = $request->method();
        $handlerMethod = $method === 'HEAD' && !isset($this->routes[$path]['HEAD']) ? 'GET' : $method;
        if (!isset($this->routes[$path][$handlerMethod])) {
            return Response::html($this->views->render('errors/405', array('title' => 'Method not allowed')), 405)
                ->withHeader('Allow', implode(', ', $available));
        }

        $response = call_user_func($this->routes[$path][$handlerMethod], $request);
        if (!$response instanceof Response) {
            throw new \UnexpectedValueException('Route handlers must return a Response.');
        }
        return $response;
    }
}
