<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            \App\Services\SiteProvisioningService::class,
            function () {
                $driver = config('lifna.provisioning_driver', 'mock');
                if ($driver === 'real') {
                    return new \App\Services\RealSiteProvisioningService;
                }

                return new \App\Services\MockSiteProvisioningService;
            },
        );
    }

    public function boot(): void
    {
        Gate::define('admin', fn (User $user) => $user->hasRole('admin'));

        // Register model policies
        Gate::policy(\App\Models\Site::class, \App\Policies\SitePolicy::class);
        Gate::policy(\App\Models\SupportTicket::class, \App\Policies\SupportTicketPolicy::class);
    }
}
