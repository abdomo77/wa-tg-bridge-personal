<?php

use App\Http\Middleware\SetLocale;
use App\Http\Middleware\VerifyMetaSignature;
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
        then: function () {
            \Illuminate\Support\Facades\Route::middleware('throttle:webhooks')->prefix('webhooks')
                ->group(base_path('routes/webhooks.php'));
        },
    )
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth']])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi(); // Sanctum SPA cookie auth with CSRF protection
        $middleware->alias([
            'meta.signature' => VerifyMetaSignature::class,
            'baileys.signature' => \App\Http\Middleware\VerifyBaileysSignature::class,
        ]);
        $middleware->appendToGroup('api', SetLocale::class);
        $middleware->appendToGroup('web', SetLocale::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('webhooks/*') || $request->expectsJson(),
        );
        // Never log secrets or message bodies from request input.
        $exceptions->dontFlash(['password', 'password_confirmation', 'token', 'current_password', 'user_token', 'signing_secret']);
    })->create();
