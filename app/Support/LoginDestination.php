<?php
declare(strict_types=1);

namespace BidSquare\Support;

use BidSquare\Http\Request;

/** Only known marketplace pages may be used as a post-login destination. */
final class LoginDestination
{
    public static function normalize(string $destination): string
    {
        if (in_array($destination, array('/watchlist', '/dashboard', '/orders', '/notifications', '/disputes', '/cart', '/checkout?cart=1'), true)
            || preg_match('~\A/(?:checkout|auction|order)\?id=[1-9][0-9]{0,17}\z~', $destination)) {
            return $destination;
        }
        return '';
    }

    public static function forRequest(Request $request): string
    {
        if (!in_array($request->method(), array('GET', 'HEAD'), true)) { return ''; }
        $destination = self::normalize($request->path());
        if ($destination !== '') { return $destination; }
        $query = $request->query();
        if ($request->path() === '/checkout' && ($query['cart'] ?? null) === '1' && count($query) === 1) {
            return '/checkout?cart=1';
        }
        return isset($query['id']) && is_string($query['id'])
            ? self::normalize($request->path() . '?id=' . $query['id']) : '';
    }
}
