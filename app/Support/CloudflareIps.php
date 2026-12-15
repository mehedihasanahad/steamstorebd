<?php

namespace App\Support;

/**
 * The networks Cloudflare's edge connects to us from.
 *
 * Only a request arriving from one of these is allowed to tell us, through
 * X-Forwarded-For, who the real client is. That matters because every
 * throttle in this application keys on `$request->ip()`: while the trust list
 * was `*`, any client could name its own IP and reset its own rate limit by
 * changing a header, which is what made the password-reset flood and the
 * order-number enumeration cheap. It also means the IPs recorded on orders
 * and reseller applications were whatever the sender typed.
 *
 * A request that does NOT come from one of these ranges -- somebody who found
 * the origin address and went straight at it -- has its X-Forwarded-For
 * ignored, and we see the connection's real source instead. That is the
 * behaviour we want in both directions.
 *
 * Held as a plain class rather than in config/, because the trust list is
 * read inside the withMiddleware() closure in bootstrap/app.php, which runs
 * before the config repository exists -- calling config() there throws.
 *
 * Refresh from https://www.cloudflare.com/ips-v4 and .../ips-v6. Cloudflare
 * changes these rarely, and announces it; this copy was taken 15 Dec 2026.
 */
final class CloudflareIps
{
    /** @var list<string> */
    public const V4 = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
    ];

    /** @var list<string> */
    public const V6 = [
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /**
     * Both families together.
     *
     * The v6 half is not optional. Cloudflare reaches an origin over IPv6
     * wherever it can, and leaving those ranges out would mean every visitor
     * arriving that way looked like the handful of edge addresses -- one
     * shared throttle bucket for all of them, so a single busy visitor would
     * lock out everybody else on the same edge.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [...self::V4, ...self::V6];
    }
}
