<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Notifications\PushDeviceService;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Lifnaio\LifnaUi\LifnaUiServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // One per process, so the digests a rollout freezes are the ones every environment gets.
        $this->app->singleton(\App\Services\RunnerImageResolver::class);
        $this->app->bind(
            \App\Services\SiteProvisioningService::class,
            function (): \App\Services\SiteProvisioningService {
                // A demo install has no Docker, Pods or servers behind it: every operation is simulated.
                if (\App\Services\Demo\DemoMode::enabled()) {
                    return new \App\Services\MockSiteProvisioningService;
                }

                $driver = config('lifna.provisioning_driver', 'mock');
                $local = $driver === 'real'
                    ? new \App\Services\RealSiteProvisioningService
                    : new \App\Services\MockSiteProvisioningService;

                return \App\Services\RoutingSiteProvisioningService::wrap($local);
            },
        );

        $this->app->bind(\App\Services\Infrastructure\SshRunner::class, \App\Services\Infrastructure\PhpseclibSshRunner::class);

        // Override Cashier's webhook controller so we can react to invoice events.
        $this->app->bind(
            \Laravel\Cashier\Http\Controllers\WebhookController::class,
            \App\Http\Controllers\Webhooks\StripeWebhookController::class,
        );
    }

    public function boot(): void
    {
        if (\App\Services\Demo\DemoMode::enabled()) {
            \App\Services\Demo\DemoIsolation::apply();
        }

        Gate::define('admin', fn (User $user): bool => $user->hasRole('admin'));

        // Shared components also answer to their bare names (<x-button>), so the
        // pages written before lifna-ui existed keep working unchanged.
        foreach (LifnaUiServiceProvider::componentPaths() as $path) {
            Blade::anonymousComponentPath($path);
        }

        // A device gets notifications only while its owner is signed in on it. Trouble here never stops a sign-in or sign-out.
        Event::listen(Logout::class, fn (Logout $event) => $event->user instanceof User ? rescue(fn () => app(PushDeviceService::class)->pause(request(), $event->user)) : null);
        Event::listen(Login::class, fn (Login $event) => $event->user instanceof User ? rescue(fn () => app(PushDeviceService::class)->resume(request(), $event->user)) : null);

        // Register model policies
        Gate::policy(\App\Models\Site::class, \App\Policies\SitePolicy::class);
        Gate::policy(\App\Models\SupportTicket::class, \App\Policies\SupportTicketPolicy::class);
    }
}
