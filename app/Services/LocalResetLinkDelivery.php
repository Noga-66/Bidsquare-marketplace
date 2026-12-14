<?php
declare(strict_types=1);

namespace BidSquare\Services;

use RuntimeException;

/** Interactive CLI-only reset link display; this adapter never writes tokens to storage or logs. */
final class LocalResetLinkDelivery
{
    private $baseUrl;

    public function __construct(string $baseUrl, string $environment)
    {
        if ($environment !== 'local') {
            throw new RuntimeException('Local reset delivery is disabled outside local development.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function deliver(string $email, string $token): void
    {
        if (PHP_SAPI !== 'cli' || !function_exists('stream_isatty')
            || !stream_isatty(STDIN) || !stream_isatty(STDOUT)
            || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            throw new RuntimeException('Local reset delivery requires an interactive terminal.');
        }

        $link = $this->baseUrl . '/reset-password#' . $token;
        if (fwrite(STDOUT, "Local password reset link (do not redirect or record this terminal):\n" . $link . "\n") === false) {
            throw new RuntimeException('Local reset delivery failed.');
        }
    }
}
