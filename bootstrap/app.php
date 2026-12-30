<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::post(config()->string('cashier.path') . '/webhook', [WebhookController::class, 'handleWebhook'])->name('cashier.webhook');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: '*',
            // Without the prefix header: Lifna is never served under a path, and it would end up in every link.
            headers: Request::HEADER_X_FORWARDED_TRAEFIK & ~Request::HEADER_X_FORWARDED_PREFIX,
        );

        // Signs other browsers out when the password changes.
        $middleware->authenticateSessions();

        $middleware->web(append: [
            App\Http\Middleware\SecureResponseHeaders::class,
            App\Http\Middleware\GuardDemoInstall::class,
        ]);

        $middleware->alias([
            'throttle' => App\Http\Middleware\ThrottleRequests::class,
            'role' => Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'admin' => App\Http\Middleware\AdminMiddleware::class,
            'agency' => App\Http\Middleware\AgencyMiddleware::class,
            'feature' => App\Http\Middleware\EnsureFeatureEnabled::class,
            'not_blocked' => App\Http\Middleware\EnsureUserIsNotBlocked::class,
            'password.safe' => App\Http\Middleware\EnsureCompromisedPasswordIsChanged::class,
            'two_factor' => App\Http\Middleware\EnsureTwoFactorIsEnabled::class,
            'environment' => App\Http\Middleware\ResolveSelectedEnvironment::class,
            'terms' => App\Http\Middleware\EnsureTermsAreAccepted::class,
            'github.webhook' => App\Http\Middleware\VerifyGitHubWebhookSignature::class,
            'shell.webhook' => App\Http\Middleware\VerifyShellWebhookSignature::class,
            'cli.token' => App\Http\Middleware\AuthenticateCliToken::class,
            'mcp.grant' => App\Http\Middleware\AuthenticateMcpGrant::class,
            'pod.enabled' => App\Http\Middleware\EnsurePodProtocolEnabled::class,
            'pod.signed' => App\Http\Middleware\AuthenticatePodRequest::class,
        ]);
        // The shell-broker webhook posts JSON from outside the browser session, so
        // CSRF is wrong for it — HMAC takes its place.
        $middleware->preventRequestForgery(except: [
            'webhooks/shell/event',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A form posted after the session timed out fails CSRF before auth runs, so
        // send the now-guest user to the login screen instead of "Page Expired".
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() !== 419 || $request->expectsJson() || auth()->check()) {
                return null;
            }

            return redirect()->route('login');
        });
    })->create();
