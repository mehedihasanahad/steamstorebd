<?php

/**
 * Who is allowed to tell us the client's IP address.
 *
 * Every throttle in this application keys on `$request->ip()`. While the
 * trust list was `*`, that value was whatever the caller put in an
 * X-Forwarded-For header -- so `throttle:6,1` on the password-reset form was
 * not a limit at all, it reset on every request. It also meant the IP stored
 * against an order or a reseller application was the sender's choice.
 *
 * Now only Cloudflare's edge is believed. These tests state both halves of
 * that: the header is honoured when it comes from Cloudflare, and ignored
 * when it does not.
 */

use App\Support\CloudflareIps;
use Illuminate\Http\Request;

/** The client IP Laravel would resolve, given where the request came from. */
function resolvedIp(string $remoteAddr, ?string $forwardedFor): string
{
    $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $remoteAddr]);

    if ($forwardedFor !== null) {
        $request->headers->set('X-Forwarded-For', $forwardedFor);
    }

    // What Illuminate\Http\Middleware\TrustProxies does with a CIDR list.
    $request->setTrustedProxies(
        CloudflareIps::all(),
        Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_PREFIX,
    );

    return $request->ip();
}

describe('a request through Cloudflare', function () {
    it('is attributed to the visitor, not to the edge', function (string $edge) {
        expect(resolvedIp($edge, '203.0.113.9'))->toBe('203.0.113.9');
    })->with([
        'v4 172.64/13'   => '172.68.1.5',
        'v4 104.16/13'   => '104.16.20.30',
        'v4 162.158/15'  => '162.158.0.1',
        'v4 103.21.244'  => '103.21.244.7',
        'v6 2606:4700'   => '2606:4700::1',
        'v6 2400:cb00'   => '2400:cb00::1',
        'v6 2a06:98c0'   => '2a06:98c0::1',
    ]);

    it('takes the client from a chain of forwards', function () {
        expect(resolvedIp('172.68.1.5', '203.0.113.9, 172.68.1.5'))->toBe('203.0.113.9');
    });
});

describe('a request that did not come through Cloudflare', function () {
    /*
     * Somebody who found the origin address and went straight at it. This is
     * the case the old `*` setting got wrong, and the reason a throttle could
     * be reset by editing a header.
     */
    it('cannot name its own IP address', function () {
        expect(resolvedIp('45.9.9.9', '1.2.3.4'))->toBe('45.9.9.9');
    });

    it('cannot hide behind a chain it invented', function () {
        expect(resolvedIp('45.9.9.9', '1.2.3.4, 5.6.7.8, 172.68.1.5'))->toBe('45.9.9.9');
    });

    it('is seen as itself when it sends no header at all', function () {
        expect(resolvedIp('45.9.9.9', null))->toBe('45.9.9.9');
    });

    it('gets a different throttle bucket per source, which is the point', function () {
        expect(resolvedIp('45.9.9.9', '1.2.3.4'))
            ->not->toBe(resolvedIp('45.9.9.10', '1.2.3.4'));
    });
});

describe('the trust list itself', function () {
    it('is not a wildcard', function () {
        expect(CloudflareIps::all())->not->toContain('*')->not->toContain('**');
    });

    it('carries both address families', function () {
        // Cloudflare reaches an origin over IPv6 wherever it can. Leaving
        // those ranges out would put every visitor arriving that way into one
        // shared throttle bucket per edge address.
        expect(CloudflareIps::V4)->not->toBeEmpty();
        expect(CloudflareIps::V6)->not->toBeEmpty();
    });

    it('is every entry a CIDR range', function () {
        foreach (CloudflareIps::all() as $range) {
            expect($range)->toContain('/');
        }
    });

    it('is what bootstrap actually hands to trustProxies', function () {
        expect(file_get_contents(base_path('bootstrap/app.php')))
            ->toContain('trustProxies(at: CloudflareIps::all())')
            ->not->toContain("trustProxies(at: '*')");
    });
});
