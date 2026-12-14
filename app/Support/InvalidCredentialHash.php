<?php
declare(strict_types=1);

namespace BidSquare\Support;

/** Public timing sentinels, never credentials for an account. */
final class InvalidCredentialHash
{
    public static function value(): string
    {
        // PASSWORD_DEFAULT is bcrypt: PHP 8.4 raised its default cost from 10 to 12.
        // Generating this hash during each request would make unknown accounts slower.
        return PHP_VERSION_ID >= 80400
            ? '$2y$12$PvnaLmPfjBExCvWSqU/gP.ixd6OMboti2PjdjXZxDlFh.EIPFYtDy'
            : '$2y$10$4ziFmZQ3gf/IjtSAGm07yOa0jyhQDSchcnSjnu5kvD/fejffrHT5m';
    }
}
