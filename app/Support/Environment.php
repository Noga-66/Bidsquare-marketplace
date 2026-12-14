<?php
declare(strict_types=1);

namespace BidSquare\Support;

use RuntimeException;

final class Environment
{
    /** Load simple KEY=value lines without overriding the process environment. */
    public static function load(string $file): void
    {
        if (!is_file($file) || !is_readable($file)) {
            return;
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException('Unable to read environment configuration.');
        }

        foreach ($lines as $lineNumber => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (!preg_match('/\A([A-Z][A-Z0-9_]*)\s*=\s*(.*)\z/', $line, $matches)) {
                throw new RuntimeException('Invalid environment entry on line ' . ($lineNumber + 1) . '.');
            }

            $name = $matches[1];
            $value = trim($matches[2]);
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = substr($value, -1);
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            if (getenv($name) === false) {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
            }
        }
    }
}
