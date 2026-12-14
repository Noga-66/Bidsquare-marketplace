<?php
declare(strict_types=1);

namespace BidSquare\Services;

use Throwable;

/** Invalidate the session before attempting non-authoritative audit persistence. */
final class LogoutCoordinator
{
    public function execute(callable $invalidateSession, callable $recordAudit, callable $logAuditFailure): string
    {
        $expiredCookie = $invalidateSession();
        try {
            $recordAudit();
        } catch (Throwable $exception) {
            try {
                $logAuditFailure($exception);
            } catch (Throwable $loggingException) {
                // Preserve the already-invalidated session and expired-cookie response.
            }
        }
        return $expiredCookie;
    }
}
