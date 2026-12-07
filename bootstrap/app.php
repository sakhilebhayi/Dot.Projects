<?php

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\SecurityHeaders;
use App\Services\Guardian\ErrorCounter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Baseline browser protections (enforced headers and a nonce-based CSP) on every response.
        $middleware->append(SecurityHeaders::class);

        // R-50: the signed-in area works only while the current company holds this platform in InfoDot. In the web
        // group so it also covers Livewire's endpoints; it leaves signed-out and exempt routes alone.
        // R-81: before it, a signed-in person's companies follow InfoDot during the session (off unless
        // DOTCONNECT_ENABLED; it does nothing for a guest), so the company check asks about a workspace they still have.
        $middleware->web(append: [FollowBusinessContext::class, EnsureCompanyEntitled::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // Feeds the guardian's hourly error counter (ErrorRateCheck). The
        // counter swallows its own failures, so this cannot break reporting.
        $exceptions->report(function (Throwable $e): void {
            app(ErrorCounter::class)->record($e);
        });
    })->create();
