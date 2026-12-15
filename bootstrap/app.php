<?php

use App\Http\Middleware\EnsureUserIsNotBlocked;
use App\Http\Middleware\RedirectToCanonicalUrl;
use App\Http\Middleware\SecurityHeaders;
use App\Support\CloudflareIps;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only Cloudflare's edge may tell us who the client is. See
        // App\Support\CloudflareIps for why this is not `*` and not config().
        $middleware->trustProxies(at: CloudflareIps::all());
        $middleware->web(prepend: [RedirectToCanonicalUrl::class]);

        // Appended, not prepended: the session has to be started and the user
        // resolved before there is anything to check.
        $middleware->web(append: [EnsureUserIsNotBlocked::class]);

        // Appended globally rather than to the web group: the Filament panel
        // builds its own middleware stack and never passes through `web`, and
        // the admin is the last place that should be missing these.
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
