<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureMailEnabled;
use App\Http\Middleware\EnsureSingleDeviceSession;
use App\Http\Middleware\RecordStaffActivity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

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
            'mail.enabled' => EnsureMailEnabled::class,
        ]);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('intern', 'intern/*') ? route('intern.login') : route('login'));
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
