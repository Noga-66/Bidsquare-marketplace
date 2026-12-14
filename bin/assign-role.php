<?php
declare(strict_types=1);

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Services\RoleAssignmentService;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'autoload.php';
Environment::load(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
$config = AppConfig::fromEnvironment();
$logger = new Logger(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs', $config->logRetentionDays());
$service = new RoleAssignmentService(Database::getInstance($config, $logger));

function usage(): void
{
    fwrite(STDERR, "Usage:\n  php bin/assign-role.php --bootstrap-admin USER_ID\n  php bin/assign-role.php --actor ADMIN_ID --target USER_ID --role buyer|seller|support|admin\n");
}

if (PHP_SAPI !== 'cli' || !function_exists('stream_isatty') || !stream_isatty(STDIN)) {
    fwrite(STDERR, "This command requires an interactive local terminal.\n");
    exit(2);
}

$args = $argv;
array_shift($args);
$options = array();
for ($i = 0; $i < count($args); $i += 2) {
    if (!isset($args[$i + 1]) || strpos($args[$i], '--') !== 0) {
        usage();
        exit(2);
    }
    $options[substr($args[$i], 2)] = $args[$i + 1];
}

try {
    if (isset($options['bootstrap-admin']) && count($options) === 1 && ctype_digit($options['bootstrap-admin'])) {
        $targetId = (int) $options['bootstrap-admin'];
        fwrite(STDOUT, "Type FIRST ADMIN {$targetId} to confirm: ");
        $confirmation = trim((string) fgets(STDIN));
        if ($confirmation !== 'FIRST ADMIN ' . $targetId) {
            throw new RuntimeException('Confirmation did not match.');
        }
        $service->bootstrapFirstAdministrator($targetId);
        fwrite(STDOUT, "Administrator role assigned to user {$targetId}.\n");
        exit(0);
    }

    if (!isset($options['actor'], $options['target'], $options['role']) || count($options) !== 3
        || !ctype_digit($options['actor']) || !ctype_digit($options['target'])) {
        usage();
        exit(2);
    }
    $actorId = (int) $options['actor'];
    $targetId = (int) $options['target'];
    $roleName = $options['role'];
    fwrite(STDOUT, "Type GRANT {$roleName} TO {$targetId} to confirm: ");
    $confirmation = trim((string) fgets(STDIN));
    if ($confirmation !== 'GRANT ' . $roleName . ' TO ' . $targetId) {
        throw new RuntimeException('Confirmation did not match.');
    }
    $service->assign($actorId, $targetId, $roleName);
    fwrite(STDOUT, "Role assigned.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "Role assignment failed. Verify database state and authorization.\n");
    exit(1);
}
