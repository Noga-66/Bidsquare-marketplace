<?php
declare(strict_types=1);

namespace BidSquare\Support;

final class Logger
{
    private $directory;
    private $retentionDays;
    private $lastCleanupDay;
    private $requestId = 'startup';

    public function __construct(string $directory, int $retentionDays = 30)
    {
        if ($retentionDays < 1 || $retentionDays > 3650) {
            throw new \InvalidArgumentException('Log retention must be between 1 and 3650 days.');
        }
        $this->directory = $directory;
        $this->retentionDays = $retentionDays;
        $this->lastCleanupDay = null;
    }

    public function setRequestId(string $requestId): void
    {
        $this->requestId = preg_replace('/[^a-f0-9-]/i', '', $requestId) ?: 'unknown';
    }

    public function error(string $message, array $context = array()): void
    {
        $this->write('error', $message, $context);
    }

    public function warning(string $message, array $context = array()): void
    {
        $this->write('warning', $message, $context);
    }

    private function write(string $level, string $message, array $context): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
            error_log('[BidSquare] Logging directory is unavailable.');
            return;
        }

        $record = array(
            'time' => gmdate('c'),
            'level' => $level,
            'request_id' => $this->requestId,
            'message' => preg_replace('/[\r\n\x00-\x1f]/', ' ', $message),
            'context' => $context,
        );
        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            $json = '{"level":"error","message":"Log serialization failed"}';
        }

        $today = gmdate('Y-m-d');
        $this->cleanupOldLogs($today);
        $path = $this->directory . DIRECTORY_SEPARATOR . 'bidsquare-' . $today . '.log';
        if (@file_put_contents($path, $json . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            error_log('[BidSquare] Unable to write application log.');
        }
    }

    private function cleanupOldLogs(string $today): void
    {
        if ($this->lastCleanupDay === $today) {
            return;
        }
        $this->lastCleanupDay = $today;
        $directory = realpath($this->directory);
        if ($directory === false) {
            return;
        }
        $markerPath = $directory . DIRECTORY_SEPARATOR . 'retention-cleanup-date';
        $marker = @fopen($markerPath, 'c+');
        if ($marker === false || !flock($marker, LOCK_EX)) {
            if (is_resource($marker)) { fclose($marker); }
            return;
        }
        rewind($marker);
        $lastCleanup = trim((string) stream_get_contents($marker));
        if ($lastCleanup === $today) {
            flock($marker, LOCK_UN);
            fclose($marker);
            return;
        }

        $cutoff = gmdate('Y-m-d', time() - ($this->retentionDays * 86400));
        foreach (glob($directory . DIRECTORY_SEPARATOR . 'bidsquare-????-??-??.log') ?: array() as $path) {
            $name = basename($path);
            if (!preg_match('/\Abidsquare-(\d{4}-\d{2}-\d{2})\.log\z/', $name, $matches)) {
                continue;
            }
            if ($name === 'bidsquare-' . $today . '.log' || $matches[1] >= $cutoff || is_link($path) || !is_file($path)) {
                continue;
            }
            $resolved = realpath($path);
            if ($resolved !== false && dirname($resolved) === $directory) {
                @unlink($resolved);
            }
        }
        rewind($marker);
        ftruncate($marker, 0);
        fwrite($marker, $today . PHP_EOL);
        fflush($marker);
        flock($marker, LOCK_UN);
        fclose($marker);
    }
}
