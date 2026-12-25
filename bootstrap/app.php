<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\EnsureOzSystemsSession;
use App\Http\Middleware\SilentSignIn;
use App\Http\Middleware\TrackPageView;
use App\Services\ErrorReporter;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            EnsureOzSystemsSession::class,
            SilentSignIn::class,
        ]);
        $middleware->alias([
            'track.pageview' => TrackPageView::class,
        ]);
        // Set client-side via plain `document.cookie` (layouts/messages.blade.php's dismiss
        // handler) so it can be written instantly with no server round-trip - Laravel's
        // encrypted cookies can only be set/read through a response, so this one has to be
        // excluded from encryption or request()->cookie() would never see it as present.
        $middleware->encryptCookies(except: [
            'ozbays_vatpac_trial_notification',
        ]);
        $middleware->redirectGuestsTo(fn () => route('auth.sso.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Laravel still writes them to laravel.log as well
        $exceptions->report(function (Throwable $e) {
            app(ErrorReporter::class)->exception($e);
        });
    })
    ->create();
