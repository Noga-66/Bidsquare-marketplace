<?php
declare(strict_types=1);

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\UserRepository;
use BidSquare\Services\LocalResetLinkDelivery;
use BidSquare\Services\LoginRateLimiter;
use BidSquare\Services\PasswordResetService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'autoload.php';

if (PHP_SAPI !== 'cli' || !function_exists('stream_isatty')
    || !stream_isatty(STDIN) || !stream_isatty(STDOUT)) {
    fwrite(STDERR, "Password reset delivery requires an interactive terminal.\n");
    exit(2);
}

Environment::load(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
$config = AppConfig::fromEnvironment();
if ($config->environment() !== 'local' || strlen($config->appKey()) !== 64) {
    fwrite(STDERR, "Local reset delivery is unavailable.\n");
    exit(2);
}

$email = '';
fwrite(STDOUT, "Account email: ");
$email = trim((string) fgets(STDIN));
if ($email === '') {
    fwrite(STDERR, "A valid account email is required.\n");
    exit(2);
}

$logger = new Logger(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs', $config->logRetentionDays());
$database = Database::getInstance($config, $logger);
$delivery = new LocalResetLinkDelivery($config->appUrl(), $config->environment());
$service = new PasswordResetService(
    $database,
    new UserRepository($database),
    new LoginRateLimiter(
        $database,
        $config->appKey(),
        $config->loginMaxAttempts(),
        $config->loginWindowSeconds(),
        $config->loginBlockSeconds(),
        $logger
    ),
    $delivery,
    $config->appUrl(),
    true
);

try {
    $service->request($email, '127.0.0.1');
    fwrite(STDOUT, "If the address is eligible, a reset link was displayed above.\n");
} catch (Throwable $exception) {
    $logger->warning('Local CLI reset request failed.', array('exception_class' => get_class($exception)));
    fwrite(STDERR, "The reset request could not be completed.\n");
    exit(1);
} finally {
    unset($email);
}
