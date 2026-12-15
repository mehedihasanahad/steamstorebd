<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * The response headers that decide what a browser will do with this page.
 *
 * Escaping is what stops a payload reaching the page. These headers are what
 * limits the damage when something gets through anyway -- an injected script
 * that cannot load from an attacker's host, cannot be framed into a
 * clickjack, and cannot post the form it plants to anywhere but us.
 *
 * Applied to the storefront and the admin panel alike. Everything is read
 * from config/security.php, so the policy is one file to read and one file to
 * widen when a new third-party script is added.
 *
 * Skipped for downloads and other non-HTML responses: a CSP on an image is
 * bytes on the wire that no browser consults.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Cheap and relevant whatever the body is: stop content-type
        // sniffing, keep our URLs out of other sites' referrer logs, and turn
        // off device APIs this store has never asked for.
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        // interest-cohort is deliberately absent: FLoC was abandoned, and
        // Chrome now logs "Unrecognized feature" for it on every response.
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');

        // frame-ancestors supersedes this in any browser from the last
        // several years; it is here for the ones that only know the old
        // header.
        $response->headers->set('X-Frame-Options', 'DENY');

        if ($this->isHtml($response)) {
            $this->applyCsp($response);
        }

        $this->applyHsts($request, $response);

        return $response;
    }

    private function applyCsp(Response $response): void
    {
        if (! config('security.csp.enabled', true)) {
            return;
        }

        $header = config('security.csp.report_only')
            ? 'Content-Security-Policy-Report-Only'
            : 'Content-Security-Policy';

        // Never overwrite a policy something upstream has already decided on.
        if ($response->headers->has($header)) {
            return;
        }

        $directives = (array) config('security.csp.directives', []);

        $vite = $this->viteDevSources();

        // A dev server on an address the policy cannot name (see below) would
        // otherwise produce a policy the browser keeps but cannot satisfy,
        // which blocks every asset and looks like the CSP itself is broken.
        // Sending none at all is the honest outcome, and it is local-only.
        if ($vite === null) {
            return;
        }

        foreach ($vite as $directive => $sources) {
            if (isset($directives[$directive])) {
                $directives[$directive] = array_merge($directives[$directive], $sources);
            }
        }

        $policy = collect($directives)
            ->filter(fn ($sources) => ! empty($sources))
            ->map(fn (array $sources, string $directive) => $directive . ' ' . implode(' ', $sources))
            ->values()
            ->implode('; ');

        if ($policy !== '') {
            $response->headers->set($header, $policy);
        }
    }

    /**
     * The Vite dev server, while one is running.
     *
     * `npm run dev` serves the scripts and stylesheets from its own origin
     * (http://[::1]:5173) and opens a websocket back to it for hot reload.
     * None of that exists in production, where `npm run build` writes the
     * assets into public/build and they load from 'self' -- so this adds
     * nothing to a deployed response, and the policy there is unchanged.
     *
     * Keyed off the hot file rather than the environment name, because that
     * file is what Vite itself writes when the dev server starts and deletes
     * when it stops. Vite::hotFile() is used rather than the literal path so
     * the override in AppServiceProvider, which points the browser test suite
     * at built assets, keeps working.
     *
     * Returns null when a dev server is running on an address CSP has no
     * grammar for -- a bracketed IPv6 literal such as http://[::1]:5173, which
     * is what Node produces when it resolves localhost to the v6 loopback.
     * There is no way to allow that host in a policy, so the caller sends no
     * policy at all rather than one that silently blocks the whole page.
     * vite.config.js pins the dev server to 127.0.0.1 so this should not
     * arise; it is here for a machine configured some other way.
     *
     * @return array<string, list<string>>|null
     */
    private function viteDevSources(): ?array
    {
        if (app()->environment('production') || ! Vite::isRunningHot()) {
            return [];
        }

        $origin = rtrim(trim((string) @file_get_contents(Vite::hotFile())), '/');

        if ($origin === '') {
            return [];
        }

        if (str_contains($origin, '[')) {
            return null;
        }

        $socket = str_replace(['https://', 'http://'], ['wss://', 'ws://'], $origin);

        return [
            'script-src'  => [$origin],
            'style-src'   => [$origin],
            'font-src'    => [$origin],
            'img-src'     => [$origin],
            'connect-src' => [$origin, $socket],
        ];
    }

    private function applyHsts(Request $request, Response $response): void
    {
        if (! config('security.hsts.enabled', false) || ! $request->secure()) {
            return;
        }

        $value = 'max-age=' . (int) config('security.hsts.max_age', 31536000);

        if (config('security.hsts.include_subdomains')) {
            $value .= '; includeSubDomains';
        }

        if (config('security.hsts.preload')) {
            $value .= '; preload';
        }

        $response->headers->set('Strict-Transport-Security', $value);
    }

    /**
     * A streamed file download and a JSON payload have no CSP to apply. The
     * header is only meaningful on something the browser will render.
     */
    private function isHtml(Response $response): bool
    {
        $contentType = (string) $response->headers->get('Content-Type', '');

        return $contentType === '' || str_contains($contentType, 'text/html');
    }
}
