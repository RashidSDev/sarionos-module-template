<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

use App\Http\Middleware\LoadWorkspaceContextFromCore;
use App\Http\Middleware\ResolveVisibleContextFromCore;
use App\Http\Middleware\SyncWorkspaceFromCore;
use App\Http\Middleware\VerifyTokenFromCore;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {

        $middleware->web([
            \App\Http\Middleware\TrustProxies::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,           
        ]);

        $middleware->alias([
            'verify.token' => \Sarionos\Ui\Http\Middleware\VerifyTokenFromCore::class,
            'verify.internal.service' => \Sarionos\Ui\Http\Middleware\VerifyInternalServiceToken::class,
            'verify.api.bearer' => \Sarionos\Ui\Http\Middleware\VerifyApiBearerFromCore::class,
            'resolve.visible.context' => ResolveVisibleContextFromCore::class,
            'sync.workspace.from.core' => SyncWorkspaceFromCore::class,
            'load.workspace.context' => LoadWorkspaceContextFromCore::class,
            'ensure.module.enabled' => \App\Http\Middleware\EnsureModuleEnabled::class,
            'access' => \App\Http\Middleware\RequireAccessKey::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->create();
