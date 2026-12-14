<?php
declare(strict_types=1);

namespace BidSquare\Config;

use InvalidArgumentException;

final class AppConfig
{
    private $environment;
    private $debug;
    private $databaseHost;
    private $databasePort;
    private $databaseName;
    private $databaseUser;
    private $databasePassword;
    private $maxRequestBodyBytes;
    private $maxUploadRequestBytes;
    private $logRetentionDays;
    private $appKey;
    private $appUrl;
    private $loginMaxAttempts;
    private $loginWindowSeconds;
    private $loginBlockSeconds;

    public function __construct(
        string $environment,
        bool $debug,
        string $databaseHost,
        int $databasePort,
        string $databaseName,
        string $databaseUser,
        string $databasePassword,
        int $maxRequestBodyBytes = 1048576,
        int $logRetentionDays = 30,
        string $appKey = '',
        string $appUrl = 'http://localhost:8080',
        int $loginMaxAttempts = 5,
        int $loginWindowSeconds = 900,
        int $loginBlockSeconds = 900,
        int $maxUploadRequestBytes = 6291456
    ) {
        if (!in_array($environment, array('local', 'production', 'test'), true)) {
            throw new InvalidArgumentException('APP_ENV must be local, production, or test.');
        }
        if ($databasePort < 1 || $databasePort > 65535) {
            throw new InvalidArgumentException('DB_PORT is outside the valid range.');
        }
        if ($databaseHost === '' || preg_match('/[\x00-\x20;]/', $databaseHost)) {
            throw new InvalidArgumentException('DB_HOST is invalid.');
        }
        if (!preg_match('/\A[A-Za-z0-9_]+\z/', $databaseName)) {
            throw new InvalidArgumentException('DB_NAME is invalid.');
        }
        if ($databaseUser === '') {
            throw new InvalidArgumentException('DB_USER must not be empty.');
        }
        if ($maxRequestBodyBytes < 1 || $maxRequestBodyBytes > 16777216) {
            throw new InvalidArgumentException('MAX_REQUEST_BODY_BYTES must be between 1 and 16777216.');
        }
        if ($maxUploadRequestBytes < 5000000 || $maxUploadRequestBytes > 16777216) {
            throw new InvalidArgumentException('MAX_UPLOAD_REQUEST_BYTES must be between 5000000 and 16777216.');
        }
        if ($logRetentionDays < 1 || $logRetentionDays > 3650) {
            throw new InvalidArgumentException('LOG_RETENTION_DAYS must be between 1 and 3650.');
        }
        if ($appKey !== '' && (strlen($appKey) !== 64 || !ctype_xdigit($appKey))) {
            throw new InvalidArgumentException('APP_KEY must be 64 hexadecimal characters.');
        }
        if ($environment === 'production' && $appKey === '') {
            throw new InvalidArgumentException('APP_KEY is required in production.');
        }
        $url = parse_url($appUrl);
        if (!is_array($url) || !isset($url['scheme'], $url['host'])
            || !in_array(strtolower($url['scheme']), array('http', 'https'), true)
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || (isset($url['path']) && $url['path'] !== '' && $url['path'] !== '/')
            || preg_match('/[\r\n]/', $appUrl)) {
            throw new InvalidArgumentException('APP_URL must be an http(s) origin without credentials or a path.');
        }
        if ($loginMaxAttempts < 1 || $loginMaxAttempts > 20
            || $loginWindowSeconds < 60 || $loginWindowSeconds > 86400
            || $loginBlockSeconds < 60 || $loginBlockSeconds > 86400) {
            throw new InvalidArgumentException('Authentication rate-limit settings are outside allowed bounds.');
        }

        $this->environment = $environment;
        $this->debug = $debug && $environment === 'local';
        $this->databaseHost = $databaseHost;
        $this->databasePort = $databasePort;
        $this->databaseName = $databaseName;
        $this->databaseUser = $databaseUser;
        $this->databasePassword = $databasePassword;
        $this->maxRequestBodyBytes = $maxRequestBodyBytes;
        $this->maxUploadRequestBytes = $maxUploadRequestBytes;
        $this->logRetentionDays = $logRetentionDays;
        $this->appKey = $appKey;
        $this->appUrl = rtrim($appUrl, '/');
        $this->loginMaxAttempts = $loginMaxAttempts;
        $this->loginWindowSeconds = $loginWindowSeconds;
        $this->loginBlockSeconds = $loginBlockSeconds;
    }

    public static function fromEnvironment(): self
    {
        $portValue = self::env('DB_PORT', '3306');
        if (!ctype_digit($portValue)) {
            throw new InvalidArgumentException('DB_PORT must be an integer.');
        }

        $debugValue = self::env('APP_DEBUG', 'false');
        if (!in_array(strtolower($debugValue), array('true', 'false', '1', '0'), true)) {
            throw new InvalidArgumentException('APP_DEBUG must be true or false.');
        }
        $maxBodyValue = self::positiveInteger(self::env('MAX_REQUEST_BODY_BYTES', '1048576'), 'MAX_REQUEST_BODY_BYTES');
        $maxUploadBodyValue = self::positiveInteger(self::env('MAX_UPLOAD_REQUEST_BYTES', '6291456'), 'MAX_UPLOAD_REQUEST_BYTES');
        $retentionValue = self::positiveInteger(self::env('LOG_RETENTION_DAYS', '30'), 'LOG_RETENTION_DAYS');
        $attemptValue = self::positiveInteger(self::env('AUTH_LOGIN_MAX_ATTEMPTS', '5'), 'AUTH_LOGIN_MAX_ATTEMPTS');
        $windowValue = self::positiveInteger(self::env('AUTH_LOGIN_WINDOW_SECONDS', '900'), 'AUTH_LOGIN_WINDOW_SECONDS');
        $blockValue = self::positiveInteger(self::env('AUTH_LOGIN_BLOCK_SECONDS', '900'), 'AUTH_LOGIN_BLOCK_SECONDS');

        return new self(
            self::env('APP_ENV', 'local'),
            in_array(strtolower($debugValue), array('true', '1'), true),
            self::env('DB_HOST', '127.0.0.1'),
            (int) $portValue,
            self::env('DB_NAME', 'bidsquare'),
            self::env('DB_USER', 'root'),
            self::env('DB_PASSWORD', ''),
            $maxBodyValue,
            $retentionValue,
            self::env('APP_KEY', ''),
            self::env('APP_URL', 'http://localhost:8080'),
            $attemptValue,
            $windowValue,
            $blockValue,
            $maxUploadBodyValue
        );
    }

    private static function positiveInteger(string $value, string $name): int
    {
        if (!ctype_digit($value) || (float) $value > 2147483647) {
            throw new InvalidArgumentException($name . ' must be a positive integer.');
        }
        return (int) $value;
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);
        return $value === false ? $default : $value;
    }

    public function environment(): string { return $this->environment; }
    public function debug(): bool { return $this->debug; }
    public function databaseHost(): string { return $this->databaseHost; }
    public function databasePort(): int { return $this->databasePort; }
    public function databaseName(): string { return $this->databaseName; }
    public function databaseUser(): string { return $this->databaseUser; }
    public function databasePassword(): string { return $this->databasePassword; }
    public function maxRequestBodyBytes(): int { return $this->maxRequestBodyBytes; }
    public function maxUploadRequestBytes(): int { return $this->maxUploadRequestBytes; }
    public function logRetentionDays(): int { return $this->logRetentionDays; }
    public function appKey(): string { return $this->appKey; }
    public function appUrl(): string { return $this->appUrl; }
    public function loginMaxAttempts(): int { return $this->loginMaxAttempts; }
    public function loginWindowSeconds(): int { return $this->loginWindowSeconds; }
    public function loginBlockSeconds(): int { return $this->loginBlockSeconds; }
}
