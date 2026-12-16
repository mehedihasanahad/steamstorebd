<?php

/**
 * The three places a page on this site prints something other than escaped
 * text, and the headers that limit the damage if one of them ever gets past.
 *
 * Blade escapes by default and nearly every value on the storefront goes out
 * that way. These tests cover the exceptions: the JSON-LD blocks, the
 * admin-authored rich text, and the campaign bodies. Each one is a deliberate
 * raw echo, so each one needs a test that says what it refuses.
 */

use App\Models\Review;
use App\Support\EmailRichText;
use App\Support\SafeHtml;
use Illuminate\Support\Facades\Vite;

const BREAKOUT = '</script><script>alert(document.cookie)</script>';

/** A published review, built here so this file does not lean on another's helper. */
function publishedReview(array $overrides = []): Review
{
    return Review::create(array_merge([
        'reviewer_name' => 'Rafi',
        'rating'        => 5,
        'comment'       => 'Code arrived in under a minute.',
        'platform'      => 'website',
        'status'        => 'approved',
    ], $overrides));
}

describe('structured data', function () {
    /*
     * The review wall is the only JSON-LD block on the site carrying text a
     * customer wrote. A review body ending the script element it sits in is
     * stored XSS on a page every visitor sees.
     */
    it('cannot be ended early by a review body', function () {
        publishedReview(['comment' => 'Great service. ' . BREAKOUT]);

        $response = $this->get('/reviews')->assertSuccessful();

        // The payload must not survive as markup, and the review itself must
        // still be on the page -- escaping it away entirely would pass this
        // test by breaking the feature.
        expect($response->getContent())
            ->not->toContain(BREAKOUT)
            ->toContain('Great service.');
    });

    it('cannot be ended early by a reviewer name', function () {
        publishedReview(['reviewer_name' => BREAKOUT]);

        expect($this->get('/reviews')->getContent())->not->toContain(BREAKOUT);
    });

    it('still writes slashes and Bengali unescaped, which is why the flag was there', function () {
        $encoded = json_ld(['url' => 'https://steamstorebd.com/cards/steam', 'price' => '১০০ টাকা']);

        expect($encoded)
            ->toContain('https://steamstorebd.com/cards/steam')
            ->toContain('১০০ টাকা');
    });

    it('escapes the tag characters a browser would read as markup, losing nothing', function () {
        $payload = '<img src=x onerror=alert(1)>';

        $encoded = json_ld(['x' => $payload]);

        // No < or > survives into the HTML, and a parser still reads back the
        // exact string we encoded -- which is what keeps the markup valid for
        // the crawlers it is there for.
        expect($encoded)->not->toContain('<')->not->toContain('>');
        expect(json_decode($encoded, true)['x'])->toBe($payload);
    });
});

describe('admin-authored rich text', function () {
    it('keeps the formatting a redemption guide is written in', function () {
        $html = '<h3>Steps</h3><ul><li>Open Steam</li><li>Redeem</li></ul>';

        expect(safe_html($html))->toBe($html);
    });

    it('drops a script element', function () {
        expect(safe_html('<p>Hello</p><script>alert(1)</script>'))
            ->toBe('<p>Hello</p>');
    });

    it('drops an inline event handler but keeps its element', function () {
        expect(safe_html('<p onclick="alert(1)">Hello</p>'))->toBe('<p>Hello</p>');
    });

    it('drops a javascript: link target, keeping the link text', function () {
        expect(safe_html('<a href="javascript:alert(1)">Click</a>'))
            ->not->toContain('javascript:')
            ->toContain('Click');
    });

    /*
     * The element survives and the handler does not. img is on the allowlist
     * so that turning on an editor's image button later does not silently
     * swallow the pictures; stripped of its handlers it carries nothing
     * executable.
     */
    it('drops the onerror handler from an image, keeping the image', function () {
        expect(safe_html('<img src=x onerror=alert(1)>'))
            ->not->toContain('onerror')
            ->toContain('<img');
    });

    it('drops a javascript: image source', function () {
        expect(safe_html('<img src="javascript:alert(1)">'))->not->toContain('javascript:');
    });

    it('keeps a real image intact', function () {
        expect(safe_html('<img src="https://cdn.example/card.png" alt="card">'))
            ->toContain('src="https://cdn.example/card.png"')
            ->toContain('alt="card"');
    });

    it('drops an iframe outright', function () {
        expect(safe_html('<iframe src="https://evil.example"></iframe>'))->toBe('');
    });

    it('drops an svg payload', function () {
        expect(safe_html('<svg/onload=alert(1)>'))->toBe('');
    });

    it('forces rel on a link so a new tab cannot reach back through opener', function () {
        expect(safe_html('<a href="https://x.example" target="_blank">x</a>'))
            ->toContain('rel="noopener noreferrer"');
    });

    it('leaves Bengali and the taka mark alone', function () {
        expect(safe_html('<p>৳ ১০০ টাকা</p>'))->toBe('<p>৳ ১০০ টাকা</p>');
    });

    it('refuses the storefront style attribute, which no toolbar can produce', function () {
        expect(safe_html('<p style="position:fixed">x</p>'))->toBe('<p>x</p>');
    });

    it('does not quietly truncate a long body', function () {
        $long = str_repeat('<p>' . str_repeat('a', 500) . '</p>', 200);

        expect(strlen(safe_html($long)))->toBeGreaterThan(100_000);
    });
});

describe('a product page', function () {
    it('renders the markup of a description without its script', function () {
        $brand = seoBrand();
        seoProduct($brand, [
            'long_description' => '<p>A <strong>great</strong> card.</p><script>alert(1)</script>',
        ]);

        $response = $this->get('/product/steam-wallet')->assertSuccessful();

        expect($response->getContent())
            ->toContain('A <strong>great</strong> card.')
            ->not->toContain('<script>alert(1)</script>');
    });

    it('renders redemption steps without an injected handler', function () {
        $brand = seoBrand(['how_to_redeem' => '<ol><li onclick="alert(1)">Open Steam</li></ol>']);
        seoProduct($brand);

        $response = $this->get('/product/steam-wallet')->assertSuccessful();

        expect($response->getContent())
            ->toContain('<li>Open Steam</li>')
            ->not->toContain('onclick');
    });
});

describe('a campaign body', function () {
    /*
     * The one place the EMAIL profile differs: a mail client has no
     * stylesheet, so every rule is written onto the element. Dropping `style`
     * here would mean sending unstyled mail.
     */
    it('keeps the tables and inline styles an e-mail is built from', function () {
        $html = '<table><tr><td style="color:#fff">Hi</td></tr></table>';

        expect(SafeHtml::clean($html, SafeHtml::EMAIL))
            ->toContain('<table>')
            ->toContain('style="color:#fff"');
    });

    it('still drops a script element', function () {
        expect(SafeHtml::clean('<p>Hi</p><script>fetch("//evil")</script>', SafeHtml::EMAIL))
            ->not->toContain('<script');
    });

    it('is sanitised on the way into the message, not left to the caller', function () {
        expect(EmailRichText::inline('<p>Hello</p><script>alert(1)</script>'))
            ->not->toContain('<script')
            ->toContain('Hello');
    });
});

describe('response headers', function () {
    /*
     * Pinned rather than left to the environment. CSP_ENABLED is a switch a
     * developer may legitimately flip while chasing something else, and a
     * test that reads it is testing the machine it runs on rather than the
     * middleware. The two tests that cover the switch itself set it
     * explicitly, which is the only place it should be read from.
     */
    beforeEach(function () {
        config([
            'security.csp.enabled'     => true,
            'security.csp.report_only' => false,
        ]);
    });

    it('sends a content security policy on a storefront page', function () {
        $response = $this->get('/')->assertSuccessful();

        $csp = $response->headers->get('Content-Security-Policy');

        expect($csp)
            ->toContain("object-src 'none'")
            ->toContain("base-uri 'self'")
            ->toContain("frame-ancestors 'none'")
            ->toContain("form-action 'self'");
    });

    it('allows the origins the storefront actually loads code from', function () {
        $csp = $this->get('/')->headers->get('Content-Security-Policy');

        expect($csp)
            ->toContain('https://cdn.jsdelivr.net')
            ->toContain('https://challenges.cloudflare.com')
            ->toContain('https://www.googletagmanager.com');
    });

    /*
     * The proxy injects this one; no view in this repository asks for it. It
     * is in the policy for the same reason it is in this test: without it,
     * production logs a blocked script on every single page view, and a
     * console full of noise is a console nobody reads the real errors out of.
     */
    it('allows the analytics beacon Cloudflare injects at the edge', function () {
        $csp = $this->get('/')->headers->get('Content-Security-Policy');

        expect($csp)
            ->toContain('https://static.cloudflareinsights.com')
            ->toContain('https://cloudflareinsights.com');
    });

    it('sends the rest of the header set', function () {
        $response = $this->get('/')->assertSuccessful();

        expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
        expect($response->headers->get('X-Frame-Options'))->toBe('DENY');
        expect($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin');
        expect($response->headers->get('Permissions-Policy'))->toContain('geolocation=()');
    });

    it('covers the admin panel, which does not pass through the web group', function () {
        $csp = $this->get('/admin/login')->headers->get('Content-Security-Policy');

        expect($csp)->toContain("frame-ancestors 'none'");
    });

    it('can be put in report-only mode without changing the policy', function () {
        config(['security.csp.report_only' => true]);

        $response = $this->get('/')->assertSuccessful();

        expect($response->headers->get('Content-Security-Policy'))->toBeNull();
        expect($response->headers->get('Content-Security-Policy-Report-Only'))
            ->toContain("object-src 'none'");
    });

    it('can be switched off entirely, leaving the other headers in place', function () {
        config(['security.csp.enabled' => false]);

        $response = $this->get('/')->assertSuccessful();

        expect($response->headers->get('Content-Security-Policy'))->toBeNull();
        expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    });

    it('leaves HSTS off until it is asked for', function () {
        expect($this->get('/')->headers->get('Strict-Transport-Security'))->toBeNull();
    });

    it('does not advertise interest-cohort, which browsers now warn about', function () {
        expect($this->get('/')->headers->get('Permissions-Policy'))
            ->not->toContain('interest-cohort');
    });
});

/*
 * `npm run dev` serves the scripts and styles from Vite's own origin, which
 * the policy has to admit or the local site loads unstyled with everything
 * blocked. A deployed site has no dev server and must not carry those
 * sources, so the two cases are tested separately.
 */
describe('the vite dev server', function () {
    beforeEach(function () {
        config(['security.csp.enabled' => true, 'security.csp.report_only' => false]);
    });

    /** Stand in for a running dev server by writing the file Vite writes. */
    function withViteHotFile(string $origin = 'http://127.0.0.1:5173'): void
    {
        $path = storage_path('framework/testing-vite-hot');
        file_put_contents($path, $origin);
        Vite::useHotFile($path);
    }

    afterEach(function () {
        @unlink(storage_path('framework/testing-vite-hot'));
    });

    it('is admitted to the policy while it is running', function () {
        withViteHotFile();

        $csp = $this->get('/')->headers->get('Content-Security-Policy');

        expect($csp)
            ->toContain('script-src')
            ->toContain('http://127.0.0.1:5173')
            ->toContain('ws://127.0.0.1:5173');
    });

    /*
     * CSP's host-source grammar cannot express a bracketed IPv6 literal, and
     * a browser discards the whole source as invalid -- leaving a policy that
     * keeps blocking while looking like it allows the dev server. vite.config
     * pins the server to 127.0.0.1 so this should not happen, but a machine
     * configured otherwise must get a working page, not a silently dead one.
     */
    it('sends no policy at all rather than one naming an IPv6 dev server', function () {
        withViteHotFile('http://[::1]:5173');

        $response = $this->get('/')->assertSuccessful();

        expect($response->headers->get('Content-Security-Policy'))->toBeNull();
        // The headers that do not depend on the dev server still go out.
        expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    });

    it('pins the dev server to an address the policy can name', function () {
        expect(file_get_contents(base_path('vite.config.js')))
            ->toContain("host: '127.0.0.1'");
    });

    it('is absent from the policy when no dev server is running', function () {
        // Pointed at a path that does not exist rather than left to the
        // default: whoever runs this may well have `npm run dev` up, and a
        // test that passes or fails on that is worse than no test.
        Vite::useHotFile(storage_path('framework/testing-vite-not-running'));

        $csp = $this->get('/')->headers->get('Content-Security-Policy');

        expect($csp)->not->toContain('5173')->not->toContain('ws://');
    });

    /* The one that protects production: a stray hot file must change nothing. */
    it('is never admitted in production, hot file or not', function () {
        app()->detectEnvironment(fn () => 'production');
        withViteHotFile();   // a dev server IS running, and must still be ignored

        $csp = $this->get('/')->headers->get('Content-Security-Policy');

        expect($csp)->not->toContain('5173')->not->toContain('ws://');
    });

    it('leaves the rest of the policy exactly as it was', function () {
        withViteHotFile();

        $csp = $this->get('/')->headers->get('Content-Security-Policy');

        expect($csp)
            ->toContain("object-src 'none'")
            ->toContain("frame-ancestors 'none'")
            ->toContain("form-action 'self'");
    });
});
