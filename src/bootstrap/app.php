<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\VerifySignedRequest;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'permission' => RequirePermission::class,
            'active' => EnsureActiveUser::class,
            'signed.integration' => VerifySignedRequest::class,
            'device' => \App\Http\Middleware\AuthenticateDevice::class,
            'superuser' => \App\Http\Middleware\RequireSuperuser::class,   // 2.53
        ]);
        $middleware->prepend(\App\Http\Middleware\TailnetHttps::class);
        $middleware->trustProxies(at: ['127.0.0.1', '::1']); // IP real del teléfono detrás de Tailscale
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
