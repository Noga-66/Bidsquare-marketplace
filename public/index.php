<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'autoload.php';

// PHP's development server invokes the router script for every URI. Let it
// serve only existing files inside public/ directly; all other paths use the
// application front controller. Apache's rewrite rules provide the equivalent
// behavior in the supported deployment.
if (PHP_SAPI === 'cli-server') {
    $uriPath = parse_url(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
    $publicRoot = realpath(__DIR__);
    $candidate = is_string($uriPath) ? realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $uriPath), DIRECTORY_SEPARATOR)) : false;
    if ($publicRoot !== false && $candidate !== false && is_file($candidate)
        && strpos($candidate, $publicRoot . DIRECTORY_SEPARATOR) === 0
        && basename($candidate) !== 'index.php') {
        return false;
    }
}

$startupLogger = new \BidSquare\Support\Logger(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs');
$requestId = bin2hex(random_bytes(12));
$startupLogger->setRequestId($requestId);

try {
    $application = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';
    $application->handleGlobals($requestId)->send();
} catch (Throwable $exception) {
    $startupLogger->error('Application startup failed.', array(
        'exception_class' => get_class($exception),
        'source_file' => basename($exception->getFile()),
        'source_line' => $exception->getLine(),
    ));
    http_response_code(500);
    header('X-Request-Id: ' . $requestId);
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Content-Security-Policy: default-src \'self\'; base-uri \'self\'; form-action \'self\'; frame-ancestors \'none\'; object-src \'none\'');
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'HEAD') {
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Error</title><h1>Something went wrong.</h1><p>Reference: ' . htmlspecialchars($requestId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p></html>';
    }
}
