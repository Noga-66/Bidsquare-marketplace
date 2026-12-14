<?php
declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Controllers\HealthController;
use BidSquare\Controllers\BaseController;
use BidSquare\Database\Database;
use BidSquare\Database\DatabaseConnectionException;
use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Http\RequestBodyTooLargeException;
use BidSquare\Application;
use BidSquare\Middleware\MiddlewarePipeline;
use BidSquare\Middleware\RequestIdMiddleware;
use BidSquare\Middleware\SecurityHeadersMiddleware;
use BidSquare\Routing\Router;
use BidSquare\Support\Environment;
use BidSquare\Support\ErrorHandler;
use BidSquare\Support\Logger;
use BidSquare\Views\View;
use BidSquare\Services\AuthenticationService;
use BidSquare\Services\AuthValidationException;
use BidSquare\Services\DatabaseSessionHandler;
use BidSquare\Services\LocalResetLinkDelivery;
use BidSquare\Services\LogoutCoordinator;
use BidSquare\Services\LoginRateLimiter;
use BidSquare\Services\ProductImageValidator;
use BidSquare\Services\AuthorizationException;
use BidSquare\Repositories\UserRepository;
use BidSquare\Middleware\RequireRoleMiddleware;

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function runTest(string $name, callable $test, int &$passed, int &$failed): void
{
    try {
        $test();
        $passed++;
        echo "PASS: {$name}" . PHP_EOL;
    } catch (Throwable $exception) {
        $failed++;
        echo "FAIL: {$name} — " . $exception->getMessage() . PHP_EOL;
    }
}

runTest('Router dispatches a registered HTTP method', function (): void {
    $router = new Router(new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views'));
    $router->post('/method-check', function (Request $request): Response {
        return Response::html('posted');
    });
    $response = $router->dispatch(new Request('POST', '/method-check'));
    check($response->status() === 200 && $response->body() === 'posted', 'POST route did not dispatch.');
}, $passed, $failed);

runTest('Router dispatches supported HTTP verbs', function (): void {
    $router = new Router(new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views'));
    $methods = array('GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS');
    foreach ($methods as $method) {
        $router->add($method, '/verb-' . strtolower($method), function (Request $request): Response {
            return Response::html($request->method());
        });
        $response = $router->dispatch(new Request($method, '/verb-' . strtolower($method)));
        check($response->status() === 200, $method . ' route did not dispatch.');
        if ($method === 'HEAD') {
            check($response->body() === '', 'HEAD response must not include a body.');
        }
    }
}, $passed, $failed);

runTest('Router rejects a mismatched HTTP method with Allow', function (): void {
    $router = new Router(new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views'));
    $router->post('/method-check', function (Request $request): Response { return Response::html('posted'); });
    $response = $router->dispatch(new Request('GET', '/method-check'));
    check($response->status() === 405, 'Expected HTTP 405.');
    check(isset($response->headers()['Allow']) && $response->headers()['Allow'] === 'POST', 'Allow header is missing.');
}, $passed, $failed);

runTest('Router renders a 404 for an unknown path', function (): void {
    $router = new Router(new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views'));
    $response = $router->dispatch(new Request('GET', '/missing'));
    check($response->status() === 404, 'Expected HTTP 404.');
    check(strpos($response->body(), 'Page not found') !== false, '404 page was not rendered.');
}, $passed, $failed);

runTest('Request body reader accepts normal bodies and enforces configured bounds', function (): void {
    $requestId = str_repeat('a', 24);
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, 'hello');
    rewind($stream);
    check(Request::readBoundedBody($stream, '5', 5, $requestId) === 'hello', 'Valid bounded body was rejected.');
    fclose($stream);

    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, 'hello!');
    rewind($stream);
    $rejected = false;
    try { Request::readBoundedBody($stream, '6', 5, $requestId); } catch (RequestBodyTooLargeException $exception) {
        $rejected = $exception->requestId() === $requestId;
    }
    check($rejected, 'Declared oversized body was not rejected.');
    check(ftell($stream) === 0, 'Body was read before rejecting oversized Content-Length.');
    fclose($stream);
}, $passed, $failed);

runTest('Request body reader bounds missing and misleading Content-Length', function (): void {
    foreach (array(null, '1') as $length) {
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, '123456');
        rewind($stream);
        $rejected = false;
        try { Request::readBoundedBody($stream, $length, 5, str_repeat('b', 24)); } catch (RequestBodyTooLargeException $exception) {
            $rejected = true;
        }
        check($rejected, 'Oversized stream was accepted for Content-Length ' . (string) $length . '.');
        check(ftell($stream) <= 6, 'Reader consumed more than limit plus one byte.');
        fclose($stream);
    }
}, $passed, $failed);

runTest('Malformed request paths do not normalize to the homepage', function (): void {
    $router = new Router(new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views'));
    $response = $router->dispatch(new Request('GET', '/bad path'));
    check($response->status() === 404, 'Malformed path unexpectedly matched a route.');
}, $passed, $failed);

runTest('View renders layout and escapes dynamic HTML', function (): void {
    $view = new View(dirname(__FILE__) . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'views');
    $html = $view->render('escape-test', array('title' => '<title>', 'message' => '<script>alert(1)</script>'));
    check(strpos($html, '&lt;title&gt;') !== false, 'Title was not escaped.');
    check(strpos($html, '&lt;script&gt;') !== false, 'View content was not escaped.');
    check(strpos($html, '<script>') === false, 'Unescaped script markup was rendered.');
}, $passed, $failed);

runTest('Environment loader reads values without overwriting process values', function (): void {
    $key = 'BIDSQUARE_TEST_' . strtoupper(bin2hex(random_bytes(4)));
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-env-' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($path, $key . "=\"safe value\"\n");
    try {
        Environment::load($path);
        check(getenv($key) === 'safe value', 'Environment value was not loaded.');
        putenv($key . '=inherited');
        Environment::load($path);
        check(getenv($key) === 'inherited', 'Existing process environment was overwritten.');
    } finally {
        putenv($key);
        unset($_ENV[$key]);
        if (is_file($path)) {
            unlink($path);
        }
    }
}, $passed, $failed);

runTest('Configuration validates environment and connection values', function (): void {
    $config = new AppConfig('test', true, '127.0.0.1', 3306, 'bidsquare_test', 'test-user', 'test-password');
    check($config->debug() === false, 'Debug mode must be disabled outside local environment.');
    $thrown = false;
    try {
        new AppConfig('test', false, '127.0.0.1', 3306, 'bad-name;', 'user', '');
    } catch (InvalidArgumentException $exception) {
        $thrown = true;
    }
    check($thrown, 'Unsafe database name was accepted.');
}, $passed, $failed);

runTest('Database connection errors are generic and health degrades safely', function (): void {
    $logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-log-' . bin2hex(random_bytes(4));
    $logger = new Logger($logDir);
    $config = new AppConfig('test', false, '127.0.0.1', 1, 'bidsquare_test', 'private-user', 'private-password');
    $database = Database::getInstance($config, $logger);
    $genericError = false;
    try {
        $database->connect();
    } catch (DatabaseConnectionException $exception) {
        $genericError = $exception->getMessage() === 'Database connection is unavailable.'
            && strpos($exception->getMessage(), 'private-password') === false;
    }
    check($genericError, 'Connection error was not safely generalized.');
    check($database->isAvailable() === false, 'Unavailable database was reported healthy.');

    $health = new HealthController($database);
    $response = $health->show(new Request('GET', '/health'));
    check($response->status() === 503, 'Health endpoint did not return 503 for a failed database.');
    check(strpos($response->body(), 'unavailable') !== false, 'Health response lacks generic database status.');
    check(strpos($response->body(), 'private-user') === false, 'Health response exposed a database username.');

    foreach (glob($logDir . DIRECTORY_SEPARATOR . '*') ?: array() as $file) {
        unlink($file);
    }
    if (is_dir($logDir)) {
        rmdir($logDir);
    }
}, $passed, $failed);

runTest('Middleware adds request IDs and security headers', function (): void {
    $logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-mw-' . bin2hex(random_bytes(4));
    $logger = new Logger($logDir);
    $pipeline = new MiddlewarePipeline(array(new RequestIdMiddleware($logger), new SecurityHeadersMiddleware()));
    $response = $pipeline->handle(new Request('GET', '/'), function (Request $request): Response {
        check((bool) preg_match('/\A[a-f0-9]{24}\z/', (string) $request->attribute('request_id')), 'Request ID was not attached.');
        return Response::html('ok');
    });
    check(isset($response->headers()['X-Request-Id']), 'Response request ID header is missing.');
    check(isset($response->headers()['Content-Security-Policy']), 'Security policy header is missing.');
    foreach (glob($logDir . DIRECTORY_SEPARATOR . '*') ?: array() as $file) { unlink($file); }
    if (is_dir($logDir)) { rmdir($logDir); }
}, $passed, $failed);

runTest('Central error handling returns a safe 500 page', function (): void {
    $logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-error-' . bin2hex(random_bytes(4));
    $logger = new Logger($logDir);
    $views = new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views');
    $response = (new ErrorHandler($logger, $views))->response(new RuntimeException('private database password'));
    check($response->status() === 500, 'Expected HTTP 500.');
    check(strpos($response->body(), 'private database password') === false, 'Exception message leaked to visitor.');
    check(isset($response->headers()['Content-Security-Policy']), '500 response is missing security headers.');
    foreach (glob($logDir . DIRECTORY_SEPARATOR . '*') ?: array() as $file) { unlink($file); }
    if (is_dir($logDir)) { rmdir($logDir); }
}, $passed, $failed);

runTest('Service authorization failures render a generic 403 page', function (): void {
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-authz-' . bin2hex(random_bytes(4));
    $handler = new ErrorHandler(new Logger($directory), new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views'));
    $response = $handler->response(new AuthorizationException('private internal authorization detail'));
    check($response->status() === 403, 'Authorization failure did not produce HTTP 403.');
    check(strpos($response->body(), 'permission') !== false, 'Generic access-denied text is missing.');
    check(strpos($response->body(), 'private internal authorization detail') === false, 'Private exception text leaked to the visitor.');
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*.log') ?: array() as $file) { if (is_file($file)) { unlink($file); } }
    $marker = $directory . DIRECTORY_SEPARATOR . 'retention-cleanup-date';
    if (is_file($marker) && !is_link($marker)) { unlink($marker); }
    if (is_dir($directory)) { rmdir($directory); }
}, $passed, $failed);

runTest('Central error responses echo the request ID in header and body', function (): void {
    $logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-error-id-' . bin2hex(random_bytes(4));
    $requestId = str_repeat('c', 24);
    $logger = new Logger($logDir);
    $views = new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views');
    $response = (new ErrorHandler($logger, $views))->response(new RuntimeException('private'), $requestId);
    check($response->status() === 500, 'Expected generic HTTP 500.');
    check($response->headers()['X-Request-Id'] === $requestId, '500 request ID header differs.');
    check(strpos($response->body(), $requestId) !== false, '500 body lacks request ID.');
    check(strpos($response->body(), 'private') === false, '500 body exposed exception details.');
    foreach (glob($logDir . DIRECTORY_SEPARATOR . '*') ?: array() as $file) { unlink($file); }
    if (is_dir($logDir)) { rmdir($logDir); }
}, $passed, $failed);

runTest('Oversized request gets a safe 413 with matching request ID', function (): void {
    $logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-413-' . bin2hex(random_bytes(4));
    $requestId = str_repeat('d', 24);
    $logger = new Logger($logDir);
    $views = new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views');
    $response = (new ErrorHandler($logger, $views))->response(new RequestBodyTooLargeException($requestId), $requestId);
    check($response->status() === 413, 'Oversized body did not map to 413.');
    check($response->headers()['X-Request-Id'] === $requestId, '413 request ID header differs.');
    check(strpos($response->body(), $requestId) !== false, '413 body lacks request ID.');
    check(strpos($response->body(), 'Request body exceeds') === false, '413 body exposed internal error details.');
    foreach (glob($logDir . DIRECTORY_SEPARATOR . '*') ?: array() as $file) { unlink($file); }
    if (is_dir($logDir)) { rmdir($logDir); }
}, $passed, $failed);

runTest('Global oversized request is rejected before middleware with its request ID', function (): void {
    $logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-pre-middleware-' . bin2hex(random_bytes(4));
    $views = new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views');
    $logger = new Logger($logDir);
    $router = new Router($views);
    $application = new Application(
        $router,
        new MiddlewarePipeline(array(new RequestIdMiddleware($logger))),
        new ErrorHandler($logger, $views),
        5
    );
    $saved = array();
    foreach (array('REQUEST_METHOD', 'REQUEST_URI', 'CONTENT_LENGTH') as $key) {
        $saved[$key] = isset($_SERVER[$key]) ? $_SERVER[$key] : null;
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['CONTENT_LENGTH'] = '6';
    $requestId = str_repeat('e', 24);
    try {
        $response = $application->handleGlobals($requestId);
        check($response->status() === 413, 'Global body limit did not return 413.');
        check($response->headers()['X-Request-Id'] === $requestId, 'Pre-middleware 413 header ID differs.');
        check(strpos($response->body(), $requestId) !== false, 'Pre-middleware 413 body lacks ID.');
    } finally {
        foreach ($saved as $key => $value) {
            if ($value === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $value; }
        }
        foreach (glob($logDir . DIRECTORY_SEPARATOR . '*') ?: array() as $file) { unlink($file); }
        if (is_dir($logDir)) { rmdir($logDir); }
    }
}, $passed, $failed);

runTest('Logger retention deletes only expired dated logs and preserves current/outside files', function (): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-retention-' . bin2hex(random_bytes(4));
    $logDir = $root . DIRECTORY_SEPARATOR . 'logs';
    mkdir($logDir, 0770, true);
    $oldLog = $logDir . DIRECTORY_SEPARATOR . 'bidsquare-2000-01-01.log';
    $currentLog = $logDir . DIRECTORY_SEPARATOR . 'bidsquare-' . gmdate('Y-m-d') . '.log';
    $outside = $root . DIRECTORY_SEPARATOR . 'bidsquare-2000-01-01.log';
    file_put_contents($oldLog, 'old');
    file_put_contents($currentLog, 'current');
    file_put_contents($outside, 'outside');
    $logger = new Logger($logDir, 30);
    $logger->warning('retention probe');
    check(!file_exists($oldLog), 'Expired dated log was retained.');
    check(file_exists($currentLog), 'Current log was deleted.');
    check(file_exists($outside), 'File outside the log directory was deleted.');
    $lateOldLog = $logDir . DIRECTORY_SEPARATOR . 'bidsquare-2001-01-01.log';
    file_put_contents($lateOldLog, 'late old log');
    (new Logger($logDir, 30))->warning('same-day cleanup throttle probe');
    check(file_exists($lateOldLog), 'Retention cleanup ran more than once on the same day.');
    foreach (glob($logDir . DIRECTORY_SEPARATOR . '*') ?: array() as $file) { unlink($file); }
    rmdir($logDir);
    unlink($outside);
    rmdir($root);
}, $passed, $failed);

runTest('Password validation and password API prevent plaintext storage', function (): void {
    AuthenticationService::validatePassword('correct horse battery');
    $hash = password_hash('correct horse battery', PASSWORD_DEFAULT);
    check(is_string($hash) && $hash !== 'correct horse battery', 'Password was not hashed.');
    check(password_verify('correct horse battery', $hash), 'Password verification rejected the correct value.');
    check(!password_verify('incorrect password', $hash), 'Password verification accepted an incorrect value.');
    $rejected = false;
    try { AuthenticationService::validatePassword('short'); } catch (AuthValidationException $exception) { $rejected = true; }
    check($rejected, 'Short password was accepted.');
}, $passed, $failed);

runTest('Local reset delivery refuses noninteractive output and writes no token file', function (): void {
    check(AuthenticationService::normalizeEmail('  Buyer@Example.test ') === 'buyer@example.test', 'Email was not normalized.');
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bidsquare-reset-disabled-' . bin2hex(random_bytes(4));
    mkdir($directory);
    $delivery = new LocalResetLinkDelivery('http://localhost:8080', 'local');
    $token = bin2hex(random_bytes(32));
    $code = 'require ' . var_export(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'autoload.php', true) . '; '
        . '$d = new \\BidSquare\\Services\\LocalResetLinkDelivery("http://localhost:8080", "local"); '
        . 'try { $d->deliver("buyer@example.test", ' . var_export($token, true) . '); exit(3); } '
        . 'catch (\\RuntimeException $e) { exit(0); }';
    $pipes = array();
    $process = proc_open(array(PHP_BINARY, '-r', $code), array(
        0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $pipes, $directory);
    check(is_resource($process), 'Could not start isolated noninteractive PHP check.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    check($exitCode === 0, 'Noninteractive reset delivery did not fail closed: ' . $stderr);
    check(strpos($stdout, $token) === false, 'Reset token escaped to noninteractive output.');
    check(count(scandir($directory)) === 2, 'Disabled reset delivery wrote a file.');
    $denied = false;
    try { new LocalResetLinkDelivery('https://example.test', 'production'); } catch (RuntimeException $exception) { $denied = true; }
    check($denied, 'Local reset-link delivery was enabled for production.');
    rmdir($directory);
}, $passed, $failed);

runTest('Rate-limit policy uses stable per-email keys, IP-first gating, fixed blocks, and bounded cleanup', function (): void {
    $key = str_repeat('a', 64);
    $one = LoginRateLimiter::bucketHash($key, 'login', 'email:one@example.test');
    $two = LoginRateLimiter::bucketHash($key, 'login', 'email:two@example.test');
    check($one !== $two, 'Different emails shared a rate-limit bucket.');
    check(LoginRateLimiter::bucketHash($key, 'login', 'email:one@example.test') === $one, 'Bucket key is not stable across sessions.');
    check(!LoginRateLimiter::shouldCreateEmailBucket(false), 'Blocked IP was allowed to create email buckets.');
    check(LoginRateLimiter::shouldAuditBlocked(null, 1000), 'First blocked event was not eligible for audit.');
    check(!LoginRateLimiter::shouldAuditBlocked(999, 1000), 'Repeated blocked event was not throttled.');
    check(LoginRateLimiter::shouldAuditBlocked(100, 1000), 'Blocked audit did not recover after its interval.');
    check(LoginRateLimiter::bucketDecision(5, true, false, false, 5) === 'deny_active', 'Active block was not denied.');
    check(LoginRateLimiter::bucketDecision(5, false, false, false, 5) === 'start_block', 'Threshold did not start a block.');
    check(LoginRateLimiter::bucketDecision(5, false, true, false, 5) === 'reset_allow', 'First request after block expiry did not recover.');
    $now = time();
    check(LoginRateLimiter::isCleanupCandidate($now - 172800, null, $now), 'Expired bucket at retention boundary was not eligible.');
    check(!LoginRateLimiter::isCleanupCandidate($now - 172799, null, $now), 'Recent bucket was eligible for cleanup.');
    check(!LoginRateLimiter::isCleanupCandidate($now - 200000, $now + 10, $now), 'Active blocked bucket was eligible for cleanup.');
}, $passed, $failed);

runTest('Stale credential hashes and auth versions are rejected under the user lock', function (): void {
    check(!UserRepository::verifiedCredentialStateMatches('new-hash', 2, 'old-hash', 1), 'Password-reset race state was accepted.');
    check(UserRepository::verifiedCredentialStateMatches('same-hash', 1, 'same-hash', 1), 'Unchanged credentials were rejected.');
    check(!UserRepository::authVersionMatches(1, 2), 'Stale authenticated session version was accepted.');
    check(UserRepository::authVersionMatches(2, 2), 'Current authenticated session version was rejected.');
}, $passed, $failed);

runTest('Role grant and revoke paths invalidate the changed target version', function (): void {
    $source = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'RoleAssignmentService.php');
    check(is_string($source) && strpos($source, 'public function assign(') !== false, 'Role grant path is missing.');
    check(strpos($source, 'public function revoke(') !== false, 'Role revoke path is missing.');
    check(substr_count($source, '$this->invalidateUserSessions($pdo, $targetUserId);') >= 2, 'Both grant and revoke paths must invalidate target sessions.');
    check(strpos($source, 'auth_version = auth_version + 1') !== false, 'Role changes do not bump auth_version.');
    check(UserRepository::authVersionMatches(4, 5) === false, 'A session predating a role change remains valid.');
}, $passed, $failed);

runTest('Administrator role mutations serialize before taking user locks', function (): void {
    $source = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'RoleAssignmentService.php');
    check(is_string($source), 'Role assignment source could not be read.');
    foreach (array('assign', 'revoke') as $operation) {
        $start = strpos($source, 'public function ' . $operation . '(');
        check($start !== false, 'Missing ' . $operation . ' operation.');
        $end = strpos($source, '\n    public function ', $start + 1);
        $method = substr($source, $start, $end === false ? null : $end - $start);
        $mutex = strpos($method, '$this->lockAdminRoleForMutation($pdo);');
        $actorLock = strpos($method, "SELECT status FROM users WHERE id = :id FOR UPDATE");
        check($mutex !== false && $actorLock !== false && $mutex < $actorLock,
            'Admin ' . $operation . ' must acquire the admin-role mutex before user locks.');
        check(strpos($method, 'if ($roleName === \'admin\')') !== false,
            'Admin ' . $operation . ' must scope the mutex to admin-role changes.');
    }
}, $passed, $failed);

runTest('Logout invalidates the session before audit and tolerates audit failure', function (): void {
    $events = array();
    $logged = null;
    $cookie = (new LogoutCoordinator())->execute(
        function () use (&$events): string { $events[] = 'invalidate'; return 'expired-cookie'; },
        function () use (&$events): void { $events[] = 'audit'; throw new RuntimeException('private database detail'); },
        function (Throwable $exception) use (&$events, &$logged): void { $events[] = 'log'; $logged = get_class($exception); }
    );
    check($events === array('invalidate', 'audit', 'log'), 'Audit failure interfered with session invalidation order.');
    check($cookie === 'expired-cookie', 'Logout did not preserve the expired-cookie response.');
    check($logged === RuntimeException::class, 'Audit failure was not safely summarized for logs.');
    $cookieAfterLogFailure = (new LogoutCoordinator())->execute(
        function (): string { return 'expired'; },
        function (): void { throw new RuntimeException('audit failure'); },
        function (): void { throw new RuntimeException('logger failure'); }
    );
    check($cookieAfterLogFailure === 'expired', 'Logging failure suppressed the expired-cookie response.');
}, $passed, $failed);

runTest('Authentication migration has a ledger and refuses silent table adoption', function (): void {
    $sql = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '001_phase3_authentication.sql');
    check(is_string($sql) && strpos($sql, 'CREATE TABLE schema_migrations') !== false, 'Migration version ledger was not defined.');
    check(strpos($sql, "VALUES ('001_phase3_authentication', UTC_TIMESTAMP())") !== false, 'Migration is not recorded last.');
    check(strpos($sql, 'CREATE TABLE IF NOT EXISTS') === false, 'Migration silently accepts preexisting tables.');
    check(strpos($sql, 'last_blocked_audit_at DATETIME NULL') !== false, 'Blocked-audit throttle state is missing.');
    $bootstrap = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php');
    check(is_string($bootstrap) && strpos($bootstrap, '$localResetDelivery = null;') !== false, 'Web bootstrap enables reset-token delivery.');
    $deliverySource = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'LocalResetLinkDelivery.php');
    check(is_string($deliverySource) && strpos($deliverySource, 'file_put_contents') === false, 'Local reset adapter writes to files.');
}, $passed, $failed);

runTest('Role middleware denies unauthenticated and wrong-role users', function (): void {
    $views = new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views');
    $middleware = new RequireRoleMiddleware(array('admin'), $views);
    $next = function (Request $request): Response { return Response::html('authorized'); };
    $anonymous = $middleware->process(new Request('POST', '/admin/roles'), $next);
    check($anonymous->status() === 302, 'Unauthenticated role assignment was not redirected.');
    $buyer = new Request('POST', '/admin/roles', array(), array(), array(), '', array(
        'auth_user' => array('id' => 12, 'status' => 'active', 'roles' => array('buyer')),
    ));
    $denied = $middleware->process($buyer, $next);
    check($denied->status() === 403, 'Buyer was allowed through administrator middleware.');
    $admin = $buyer->withAttribute('auth_user', array('id' => 1, 'status' => 'active', 'roles' => array('admin')));
    check($middleware->process($admin, $next)->body() === 'authorized', 'Administrator role was not accepted.');
}, $passed, $failed);

runTest('Database singleton is shared and cannot be cloned, serialized or reconfigured', function (): void {
    $database = Database::getInstance();
    check(Database::getInstance() === $database && (new ReflectionClass($database))->getConstructor()->isPrivate(),
        'The database constructor must be private and the instance shared.');
    foreach (array(
        static fn() => clone $database,
        static fn() => serialize($database),
        static fn() => Database::getInstance(new AppConfig('test', false, 'localhost', 1, 'different_test', 'test-user', ''), new Logger(sys_get_temp_dir())),
    ) as $operation) {
        $refused = false;
        try { $operation(); } catch (LogicException | Error $error) { $refused = true; }
        check($refused, 'The singleton allowed a copy or configuration switch.');
    }
}, $passed, $failed);

runTest('Database session handler issues cryptographically random identifiers', function (): void {
    $handler = new DatabaseSessionHandler(Database::getInstance());
    $id = $handler->create_sid();
    check((bool) preg_match('/\A[a-f0-9]{64}\z/', $id), 'Session ID does not contain 256 random bits in hex form.');
}, $passed, $failed);

runTest('Rendered controller pages are not cached with CSRF tokens', function (): void {
    $controller = new class(new View(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Views')) extends BaseController {
        public function page(): Response { return $this->render('auth/login', array(
            'title' => 'Sign in', 'csrfToken' => 'secret-token', 'email' => '', 'error' => null, 'message' => null,
        )); }
    };
    $response = $controller->page();
    check(isset($response->headers()['Cache-Control']) && $response->headers()['Cache-Control'] === 'no-store', 'Rendered token-bearing page can be cached.');
}, $passed, $failed);

runTest('Product image inspection accepts raster content and rejects disallowed or oversized files', function (): void {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p1sAAAAASUVORK5CYII=', true);
    check(is_string($png), 'PNG test fixture could not be decoded.');
    $path = tempnam(sys_get_temp_dir(), 'bidsquare-image-');
    check(is_string($path), 'Could not create an isolated image fixture.');
    try {
        file_put_contents($path, $png);
        $metadata = ProductImageValidator::inspect($path);
        check($metadata['mime_type'] === 'image/png' && $metadata['width'] === 1 && $metadata['height'] === 1,
            'Valid PNG content was not inspected correctly.');
        $widePng = $png;
        $widePng = substr_replace($widePng, pack('N', 4001), 16, 4);
        $widePng = substr_replace($widePng, pack('N', crc32(substr($widePng, 12, 17))), 29, 4);
        file_put_contents($path, $widePng);
        $rejected = false;
        try { ProductImageValidator::inspect($path); } catch (\BidSquare\Services\CatalogValidationException $exception) { $rejected = true; }
        check($rejected, 'An image wider than 4000 pixels was accepted.');
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $rejected = false;
        try { ProductImageValidator::inspect($path); } catch (\BidSquare\Services\CatalogValidationException $exception) { $rejected = true; }
        check($rejected, 'SVG content was accepted as a product image.');
        $handle = fopen($path, 'wb');
        check(is_resource($handle), 'Could not create the oversized fixture.');
        ftruncate($handle, 5000001);
        fclose($handle);
        $rejected = false;
        try { ProductImageValidator::inspect($path); } catch (\BidSquare\Services\CatalogValidationException $exception) { $rejected = true; }
        check($rejected, 'An image larger than 5,000,000 bytes was accepted.');
    } finally {
        if (is_file($path) && !is_link($path)) { unlink($path); }
    }
}, $passed, $failed);

runTest('Marketplace routes include CSRF-protected soft archiving and keep uploads private', function (): void {
    $routes = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'web.php');
    $service = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'ProductListingService.php');
    $config = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'web.php');
    check(is_string($routes) && strpos($routes, "'/products/archive'") !== false && strpos($routes, "array(\$catalog, 'archive')") !== false,
        'Seller archive route is missing.');
    check(is_string($service) && strpos($service, "'catalog.product_archived'") !== false && strpos($service, 'reserved_quantity') !== false,
        'Archive service does not preserve history and check reserved stock.');
    check(is_string($config) && strpos($config, "storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'products") !== false,
        'Product uploads are not rooted in private storage.');
}, $passed, $failed);

runTest('Administrator listing edits have role-protected routes and audited service support', function (): void {
    $routes = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'web.php');
    $service = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'ProductListingService.php');
    check(is_string($routes) && strpos($routes, "'/admin/products/edit'") !== false
        && strpos($routes, "'/admin/products/update'") !== false
        && strpos($routes, "'/admin/products/archive'") !== false,
        'Administrator listing management routes are missing.');
    check(is_string($service) && strpos($service, 'function adminUpdate(') !== false
        && strpos($service, "'catalog.product_admin_updated'") !== false
        && strpos($service, 'reserved stock cannot be edited') !== false
        && strpos($service, 'function adminArchive(') !== false
        && strpos($service, "'catalog.product_admin_archived'") !== false,
        'Administrator listing updates/archive are not audited or guarded against reserved stock.');
}, $passed, $failed);

require __DIR__ . '/marketplace-unit.php';
require __DIR__ . '/web-regressions.php';
require __DIR__ . '/home-carousel.php';
require __DIR__ . '/catalog-regressions.php';
require __DIR__ . '/auth-regressions.php';
require __DIR__ . '/list-pagination.php';

echo PHP_EOL . 'Results: ' . $passed . ' passed; ' . $failed . ' failed.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
