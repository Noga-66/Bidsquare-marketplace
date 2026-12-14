<?php
declare(strict_types=1);

namespace BidSquare\Support;

/** A useful initial countdown without JavaScript; stored auction dates are UTC. */
final class AuctionTimeLeft
{
    public static function label(?string $endsAt, ?string $startsAt = null): string
    {
        if ($endsAt === null || $endsAt === '') { return 'Time unavailable'; }
        $end = strtotime($endsAt . ' UTC');
        if ($end === false) { return 'Time unavailable'; }
        $now = time();
        $start = $startsAt === null || $startsAt === '' ? false : strtotime($startsAt . ' UTC');
        $beforeStart = $start !== false && $now < $start;
        $seconds = ($beforeStart ? $start : $end) - $now;
        if ($seconds <= 0) { return 'Ended'; }
        $prefix = $beforeStart ? 'Starts in ' : 'Ends in ';
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        if ($days > 0) { return $prefix . $days . 'd ' . $hours . 'h'; }
        if ($hours > 0) { return $prefix . $hours . 'h ' . $minutes . 'm'; }
        return $prefix . $minutes . 'm ' . ($seconds % 60) . 's';
    }
}
