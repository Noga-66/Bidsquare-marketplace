<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Database\Database;
use BidSquare\Http\Request;
use BidSquare\Http\Response;

final class HealthController
{
    private $database;

    public function __construct(Database $database)
    {
        $this->database = $database;
    }

    public function show(Request $request): Response
    {
        if (!$this->database->isAvailable()) {
            return Response::json(array('status' => 'degraded', 'database' => 'unavailable'), 503)
                ->withHeader('Cache-Control', 'no-store');
        }

        return Response::json(array('status' => 'ok', 'database' => 'ok'))
            ->withHeader('Cache-Control', 'no-store');
    }
}
