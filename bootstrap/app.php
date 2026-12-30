<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureAddOn;
use App\Http\Middleware\EnsureFeatureOn;
use App\Http\Middleware\EnsureMailEnabled;
use App\Http\Middleware\EnsureSingleDeviceSession;
use App\Http\Middleware\RecordStaffActivity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            EnsureSingleDeviceSession::class,
            RecordStaffActivity::class,
        ]);
        $middleware->alias([
            'add-on' => EnsureAddOn::class,
            'feature' => EnsureFeatureOn::class,
            'mail.enabled' => EnsureMailEnabled::class,
        ]);
        $middleware->redirectGuestsTo(fn (Request $request) => match (true) {
            $request->is('intern', 'intern/*') => route('intern.login'),
            $request->is('practice-tests', 'practice-tests/*') => route('prep.login'),
            default => route('login'),
        });
        $middleware->redirectUsersTo(fn (Request $request) => route(Route::has('dashboard') ? 'dashboard' : 'home'));

        // The trusted proxies come from config/trustedproxy.php (TRUSTED_PROXIES)
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
