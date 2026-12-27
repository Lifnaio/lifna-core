<?php

namespace App\Providers;

use App\Models\Server;
use App\Models\User;
use App\Services\Notifications\PushDeviceService;
use App\Services\QueueJobStopper;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Cashier\Cashier;
use Lifnaio\LifnaUi\LifnaUiServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // One per process, so the digests a rollout freezes are the ones every environment gets.
        $this->app->singleton(\App\Services\RunnerImageResolver::class);
        // One per process, so the Pod runner beats for whatever this worker is running.
        $this->app->singleton(\App\Services\OperationHeartbeat::class);
        // One per process, so it remembers when this worker last swept.
        $this->app->singleton(\App\Services\WorkerDiskCleaner::class);
        // One per process, so the Pod runner knows which queued job this worker is on.
        $this->app->singleton(QueueJobStopper::class);
        // One per process, so the figure taken before a job is still there after it.
        $this->app->singleton(\App\Services\WorkerDiskReport::class);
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

        // Cashier's own payment page follows a redirect address from its link, and Lifna never sends anyone there.
        // The webhook it would also register is in bootstrap/app.php.
        Cashier::ignoreRoutes();

        // Override Cashier's webhook controller so we can react to invoice events.
        $this->app->bind(
            \Laravel\Cashier\Http\Controllers\WebhookController::class,
            \App\Http\Controllers\Webhooks\StripeWebhookController::class,
        );
    }

    public function boot(): void
    {
        $this->app->bind(\App\Services\Billing\Workspaces\SubscriptionGateway::class, \App\Services\Billing\Workspaces\StripeSubscriptionGateway::class);

        if (\App\Services\Demo\DemoMode::enabled()) {
            \App\Services\Demo\DemoIsolation::apply();
        }

        // Plain throttle:N,1 counts every route from one address together, so Pods sharing an address, or
        // one Pod polling for jobs, used up the limit for check-ins and enrolment.
        $podId = fn (Request $request): string => ($pod = $request->attributes->get('pod_server')) instanceof Server ? (string) $pod->id : (string) $request->ip();
        RateLimiter::for('pod-enrol', fn (Request $request): Limit => Limit::perMinute(10)->by((string) $request->ip()));
        RateLimiter::for('pod-heartbeat', fn (Request $request): Limit => Limit::perMinute(30)->by($podId($request)));
        RateLimiter::for('pod-jobs', fn (Request $request): Limit => Limit::perMinute(240)->by($podId($request)));
        RateLimiter::for('feature-requests', fn (Request $request): Limit => Limit::perHour(10)->by((string) $request->user()?->id));

        // Per account as well as per address, so spreading guesses over many addresses doesn't help.
        RateLimiter::for('two-factor', function (Request $request): Limit {
            $pending = app(\App\Services\InteractiveLogin::class)->pendingUser($request);

            return Limit::perMinutes(15, 10)->by('two-factor:' . ($pending instanceof User ? 'user:' . $pending->id : (string) $request->ip()));
        });

        Gate::define('admin', fn (User $user): bool => $user->hasRole('admin'));

        // Shared components also answer to their bare names (<x-button>), so the
        // pages written before lifna-ui existed keep working unchanged.
        foreach (LifnaUiServiceProvider::componentPaths() as $path) {
            Blade::anonymousComponentPath($path);
        }

        // A device gets notifications only while its owner is signed in on it. Trouble here never stops a sign-in or sign-out.
        Event::listen(Logout::class, fn (Logout $event) => $event->user instanceof User ? rescue(fn () => app(PushDeviceService::class)->pause(request(), $event->user)) : null);
        Event::listen(Login::class, fn (Login $event) => $event->user instanceof User ? rescue(fn () => app(PushDeviceService::class)->resume(request(), $event->user)) : null);

        // Each queue worker clears its own disk: the scheduler may run on a different machine.
        Event::listen(Looping::class, fn () => $this->app->make(\App\Services\WorkerDiskCleaner::class)->sweepIfDue());

        // Lets an admin stop the job a worker is on, whichever machine that worker runs on.
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $this->app->make(QueueJobStopper::class)->started($event->job));
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => $this->app->make(QueueJobStopper::class)->finished($event->job));
        Event::listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => $this->app->make(QueueJobStopper::class)->failed($event->job, $event->exception));
        Event::listen(Looping::class, fn () => $this->app->make(\App\Services\WorkerDiskReport::class)->watch());
        // Measuring must never stop a worker from running its job.
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => rescue(fn () => $this->app->make(\App\Services\WorkerDiskReport::class)->before($event->job->resolveName())));
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => rescue(fn () => $this->app->make(\App\Services\WorkerDiskReport::class)->after($event->job->resolveName(), 'finished')));
        Event::listen(JobFailed::class, fn (JobFailed $event) => rescue(fn () => $this->app->make(\App\Services\WorkerDiskReport::class)->after($event->job->resolveName(), 'failed')));

        // Register model policies
        Gate::policy(\App\Models\Site::class, \App\Policies\SitePolicy::class);
        Gate::policy(\App\Models\SupportTicket::class, \App\Policies\SupportTicketPolicy::class);

        // The uptime monitor watches /up; without this it reports healthy while the database is unreachable.
        Event::listen(DiagnosingHealth::class, fn () => DB::select('select 1'));
    }
}
