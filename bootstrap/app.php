<?php

if (! defined('STDERR')) {
    // Define STDERR for non-CLI SAPIs (e.g., built-in PHP server under Dusk)
    define('STDERR', fopen('php://stderr', 'w'));
}

fwrite(STDERR, "BOOTSTRAP: start\n");

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Console\Commands\InspectStoragePermissions;
use App\Http\Middleware\SetUserLanguage;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleBotTraffic;
use App\Http\Middleware\LogSignedUrlDiagnostics;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ApiAuthentication;
use App\Http\Middleware\EnsureAbility;
use Sentry\Laravel\Integration;

fwrite(STDERR, "BOOTSTRAP: about to configure application\n");
return Application::configure(basePath: dirname(__DIR__))
    ->withCommands([
        InspectStoragePermissions::class,
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'api.auth' => ApiAuthentication::class,
            'ability' => EnsureAbility::class,
            'active' => EnsureUserIsActive::class,
            'signed.debug' => LogSignedUrlDiagnostics::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'stripe/webhook',
            'invoiceninja/webhook/*',
            'mobile/callback/apple',
            'auth/apple/callback',
        ]);
        
        $middleware->append(SecurityHeaders::class);
        
        $middleware->web(append: [
            SetUserLanguage::class,
            EnsureEmailIsVerified::class,
            HandleBotTraffic::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        Integration::handles($exceptions);
    })->create();
