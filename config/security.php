<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Content Security Policy
    |--------------------------------------------------------------------------
    |
    | The sources a page may load code, styles, fonts and images from. Anything
    | not listed here is refused by the browser, which is what turns a script
    | that gets injected into the page into a script that cannot phone home.
    |
    | Set CSP_REPORT_ONLY=true to have the browser log violations to the
    | console without blocking anything. That is the setting to deploy under
    | for a day if you want to see what the policy would have stopped before
    | you let it stop anything.
    |
    */

    'csp' => [
        'enabled' => env('CSP_ENABLED', true),

        'report_only' => env('CSP_REPORT_ONLY', false),

        /*
        | 'unsafe-inline' and 'unsafe-eval' are here because Alpine evaluates
        | every x-data and :class expression with new Function(), and the
        | storefront carries inline gtag and JSON-LD blocks. Removing them
        | means Alpine's CSP build and a nonce on every inline block -- worth
        | doing, but not something to change in the same deploy as everything
        | else.
        |
        | What the policy still buys with them in place is the host list: an
        | injected <script src> pointing anywhere but these origins does not
        | load, form-action stops a planted form posting credentials offsite,
        | base-uri stops a <base> tag redirecting every relative URL on the
        | page, and object-src closes the plugin vector entirely.
        */
        'directives' => [
            'default-src' => ["'self'"],

            'script-src' => [
                "'self'",
                "'unsafe-inline'",
                "'unsafe-eval'",
                'https://cdn.jsdelivr.net',
                'https://www.googletagmanager.com',
                'https://www.google-analytics.com',
                'https://challenges.cloudflare.com',

                // Cloudflare Web Analytics. Nothing in this repository asks
                // for this script: the proxy injects it into the HTML on its
                // way out, so it is not findable by reading the views, and it
                // reappears on every page until it is switched off in the
                // Cloudflare dashboard. Listed here because the alternative
                // is a console error on every page view in production.
                'https://static.cloudflareinsights.com',
            ],

            'style-src' => [
                "'self'",
                "'unsafe-inline'",
                'https://fonts.googleapis.com',
                'https://fonts.bunny.net',
            ],

            'font-src' => [
                "'self'",
                'data:',
                'https://fonts.gstatic.com',
                'https://fonts.bunny.net',
            ],

            // Product art, banners and Google avatars. blob: is Filament's
            // upload preview before the file has been stored.
            'img-src' => ["'self'", 'data:', 'blob:', 'https:'],

            'connect-src' => [
                "'self'",
                'https://www.google-analytics.com',
                'https://www.googletagmanager.com',
                'https://challenges.cloudflare.com',

                // Where the beacon above posts what it measures.
                'https://cloudflareinsights.com',
                'https://static.cloudflareinsights.com',
            ],

            // The Turnstile widget renders in an iframe of its own.
            'frame-src' => ["'self'", 'https://challenges.cloudflare.com'],

            'media-src' => ["'self'", 'data:', 'blob:'],

            'worker-src' => ["'self'", 'blob:'],

            'object-src' => ["'none'"],

            'base-uri' => ["'self'"],

            // Every form on this site posts back to this site. The payment
            // handoff and the Google sign-in are both 302 redirects, which
            // form-action does not govern.
            'form-action' => ["'self'"],

            'frame-ancestors' => ["'none'"],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP Strict Transport Security
    |--------------------------------------------------------------------------
    |
    | Sent on HTTPS responses only, so switching it on cannot strand anyone
    | still being served over http. Off by default: a max-age is a promise to
    | the browser that cannot be taken back before it expires, so it is an
    | explicit decision rather than something that arrives with a deploy.
    |
    */

    'hsts' => [
        'enabled' => env('HSTS_ENABLED', false),
        'max_age' => env('HSTS_MAX_AGE', 31536000),
        'include_subdomains' => env('HSTS_INCLUDE_SUBDOMAINS', false),
        'preload' => env('HSTS_PRELOAD', false),
    ],

];
