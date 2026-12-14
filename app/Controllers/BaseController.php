<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Response;
use BidSquare\Views\View;

abstract class BaseController
{
    protected $views;

    public function __construct(View $views)
    {
        $this->views = $views;
    }

    protected function render(string $template, array $data = array(), int $status = 200): Response
    {
        return Response::html($this->views->render($template, $data), $status)
            ->withHeader('Cache-Control', 'no-store');
    }
}
