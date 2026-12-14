<?php
declare(strict_types=1);

namespace BidSquare\Middleware;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\SessionManager;
use BidSquare\Views\View;

final class CsrfMiddleware implements MiddlewareInterface
{
    private $sessions;
    private $views;

    public function __construct(SessionManager $sessions, View $views)
    {
        $this->sessions = $sessions;
        $this->views = $views;
    }

    public function process(Request $request, callable $next): Response
    {
        if (in_array($request->method(), array('GET', 'HEAD', 'OPTIONS'), true)) {
            return $next($request);
        }
        if (!$this->sessions->isStarted()) {
            return $this->denied();
        }
        $provided = $request->header('X-CSRF-Token');
        if ($provided === null) {
            $form = $request->form();
            $provided = isset($form['_csrf']) && is_string($form['_csrf']) ? $form['_csrf'] : null;
        }
        $expected = $this->sessions->csrfToken();
        if ($provided === null || !hash_equals($expected, $provided)) {
            return $this->denied();
        }
        return $next($request);
    }

    private function denied(): Response
    {
        return Response::html($this->views->render('errors/403', array(
            'title' => 'Request could not be verified',
            'message' => 'Refresh the page and try again.',
        )), 403)->withHeader('Cache-Control', 'no-store');
    }
}
