<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Lifnaio\LifnaUi\LifnaUiServiceProvider;
use ReflectionClass;

class AppServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        $this->app->bind(
            \App\Services\SiteProvisioningService::class,
            function (): \App\Services\RealSiteProvisioningService|\App\Services\MockSiteProvisioningService {
                $driver = config('lifna.provisioning_driver', 'mock');
                if ($driver === 'real') {
                    return new \App\Services\RealSiteProvisioningService;
                }

                return new \App\Services\MockSiteProvisioningService;
            },
        );

        // Override Cashier's webhook controller so we can react to invoice events.
        $this->app->bind(
            \Laravel\Cashier\Http\Controllers\WebhookController::class,
            \App\Http\Controllers\Webhooks\StripeWebhookController::class,
        );
    }

    public function boot(): void
    {
        Gate::define('admin', fn (User $user): bool => $user->hasRole('admin'));

        // Shared components also answer to their bare names (<x-button>), so the
        // pages written before lifna-ui existed keep working unchanged.
        $lifnaUi = dirname((new ReflectionClass(LifnaUiServiceProvider::class))->getFileName());
        Blade::anonymousComponentPath($lifnaUi . '/../resources/views/components');

        // Register model policies
        Gate::policy(\App\Models\Site::class, \App\Policies\SitePolicy::class);
        Gate::policy(\App\Models\SupportTicket::class, \App\Policies\SupportTicketPolicy::class);
    }
}
