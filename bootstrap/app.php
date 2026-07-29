<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: '*',
            headers: Illuminate\Http\Request::HEADER_X_FORWARDED_TRAEFIK,
        );

        $middleware->web(append: [
            App\Http\Middleware\SecureResponseHeaders::class,
        ]);

        $middleware->alias([
            'role' => Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'admin' => App\Http\Middleware\AdminMiddleware::class,
            'agency' => App\Http\Middleware\AgencyMiddleware::class,
            'not_blocked' => App\Http\Middleware\EnsureUserIsNotBlocked::class,
            'password.safe' => App\Http\Middleware\EnsureCompromisedPasswordIsChanged::class,
            'github.webhook' => App\Http\Middleware\VerifyGitHubWebhookSignature::class,
            'shell.webhook' => App\Http\Middleware\VerifyShellWebhookSignature::class,
        ]);
        // The shell-broker webhook posts JSON from outside the browser session, so
        // CSRF is wrong for it — HMAC takes its place.
        $middleware->validateCsrfTokens(except: [
            'webhooks/shell/event',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
