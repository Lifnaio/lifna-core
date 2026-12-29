<?php

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Jobs\ProcessDeletionJob;
use App\Models\DeletionRequest;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

class DeletionService
{
    // A little under the hour between runs of lifna:process-deletions --waiting, so none is skipped.
    private const int RETRY_MINUTES = 50;

    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly SiteStorageCleaner $storage,
        private readonly SiteProviderCleaner $providers,
    ) {}

    /**
     * Request account deletion — GDPR Article 17 Right to Erasure.
     * Schedules deletion after retention period, does not delete immediately.
     */
    public function requestAccountDeletion(
        User $user,
        ?string $reason = null,
        ?User $requestedBy = null,
        ?CarbonInterface $scheduledFor = null,
    ): DeletionRequest {
        return DeletionRequest::create([
            'user_id' => ($requestedBy ?? $user)->id,
            'deletable_type' => User::class,
            'deletable_id' => $user->id,
            'type' => 'account',
            'status' => 'pending',
            'reason' => $reason,
            'scheduled_for' => $scheduledFor ?? now()->addDays(config('lifna.deletion_retention_days', 30)),
        ]);
    }

    public function requestSiteDeletion(
        User $user,
        Site $site,
        ?string $reason = null,
        ?CarbonInterface $scheduledFor = null,
    ): DeletionRequest {
        $site->update(['status' => 'deleting']);

        // Asking again while something is holding the deletion up tries the same request sooner.
        $waiting = $site->deletionRequests()->where('status', 'pending')->whereNotNull('waiting_reason')->latest('id')->first();
        if ($waiting instanceof DeletionRequest) {
            return $waiting;
        }

        return DeletionRequest::create([
            'user_id' => $user->id,
            'deletable_type' => Site::class,
            'deletable_id' => $site->id,
            'type' => 'site',
            'status' => 'pending',
            'reason' => $reason,
            'scheduled_for' => $scheduledFor ?? now()->addDays(config('lifna.deletion_retention_days', 30)),
        ]);
    }

    /**
     * Tearing a site down waits on its Pods, which can take minutes or be offline, so it runs on
     * the queue rather than in the request.
     */
    public function queueSiteDeletion(DeletionRequest $request): void
    {
        ProcessDeletionJob::dispatch($request)->onQueue('deletions');
    }

    /** Tries every deletion that a server or a provider held up again. */
    public function retryWaiting(): int
    {
        $due = DeletionRequest::where('status', 'pending')->whereNotNull('waiting_reason')->where('scheduled_for', '<=', now())->get();
        foreach ($due as $request) {
            $request->update(['scheduled_for' => now()->addMinutes(self::RETRY_MINUTES)]);
            $this->queueSiteDeletion($request);
        }

        return $due->count();
    }

    public function processSiteDeletion(DeletionRequest $request): void
    {
        $request->update(['status' => 'processing']);

        try {
            $site = Site::withTrashed()->find($request->deletable_id);
            if (! $site) {
                $request->update(['status' => 'completed', 'processed_at' => now()]);

                return;
            }

            $log = "Processing deletion of site: {$site->slug}\n";
            $site->update(['status' => 'deleting']);

            $waitingFor = $this->tearDown($site, $log) ?? $this->providers->cleanSite($site, $log);
            if ($waitingFor !== null) {
                $this->wait($request, $waitingFor, $log);

                return;
            }

            // Comes after the teardown, so nothing can add another backup, and before the site record goes.
            $removed = $this->storage->cleanSite($site);
            $log .= "Deleted from storage: {$removed['backups']} backup(s), {$removed['exports']} export(s), {$removed['transfers']} DDEV transfer(s), {$removed['releases']} release(s)\n";

            $owner = $site->user instanceof User ? $site->user : null;

            // Force delete site record
            $site->forceDelete();
            app(LivePlanSubscriptionService::class)->syncQuietly($owner);
            app(TraefikRouter::class)->regenerate();
            $log .= "Site record permanently deleted\n";

            $request->update([
                'status' => 'completed',
                'waiting_reason' => null,
                'processed_at' => now(),
                'processing_log' => $log,
            ]);
        } catch (\Throwable $e) {
            $request->update([
                'status' => 'failed',
                'waiting_reason' => null,
                'processing_log' => 'Error: ' . $e->getMessage(),
            ]);
            Log::error('Site deletion failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Removes the site from every server it runs on.
     *
     * @return string|null what a server is holding up, or null once nothing of the site is left
     */
    private function tearDown(Site $site, string &$log): ?string
    {
        $waiting = [];
        foreach ($site->environments()->withTrashed()->with('server')->get() as $env) {
            $server = $env->server;
            $pod = $server instanceof Server && ! $server->isLocal() ? $server : null;
            if ($pod instanceof Server && isset($waiting[$pod->id])) {
                continue;
            }
            $env->update(['status' => 'deleting']);
            if ($pod instanceof Server && $pod->isRevoked()) {
                // Lifna can never reach it again, so waiting would keep the site for good.
                $log .= "Server {$pod->name} is disconnected from Lifna, so anything of {$env->name} still on it was not removed\n";
                Log::warning('Site deleted without its disconnected server', ['environment' => $env->id, 'server' => $pod->slug]);
                $env->delete();

                continue;
            }

            try {
                $removed = $this->provisioner->deleteEnvironment($env);
            } catch (ServerExecutionUnavailableException $e) {
                if (! $pod instanceof Server) {
                    throw $e;
                }
                $removed = false;
            }
            if (! $removed) {
                $name = $pod->name ?? 'The server';
                $waiting[$pod->id ?? 0] = $pod?->fresh()?->status === 'offline'
                    ? "{$name} is offline, so the site's files and database may still be on it."
                    : "{$name} has not confirmed that it removed the site, so its files and database may still be on it.";

                continue;
            }
            $env->delete();
            $log .= "Deleted environment: {$env->name}\n";
        }
        if ($waiting !== []) {
            return implode(' ', $waiting);
        }

        if (! $this->provisioner->deleteSite($site)) {
            return 'A server has not confirmed that it removed the site\'s database, so it may still be there.';
        }
        $log .= "Deleted site infrastructure\n";

        return null;
    }

    private function wait(DeletionRequest $request, string $reason, string $log): void
    {
        $request->update([
            'status' => 'pending',
            'waiting_reason' => $reason,
            'scheduled_for' => now()->addMinutes(self::RETRY_MINUTES),
            'processing_log' => $log . "Waiting: {$reason}\n",
        ]);
        Log::warning('Deletion is waiting', ['request_id' => $request->id, 'reason' => $reason]);
    }

    public function processAccountDeletion(DeletionRequest $request): void
    {
        $request->update(['status' => 'processing']);

        try {
            $user = User::withTrashed()->find($request->deletable_id);
            if (! $user) {
                $request->update(['status' => 'completed', 'processed_at' => now()]);

                return;
            }

            $log = "Processing account deletion for user ID: {$user->id}\n";

            // Delete all sites
            $waiting = [];
            foreach ($user->sites()->withTrashed()->get() as $site) {
                $siteDeletion = $this->requestSiteDeletion($user, $site, 'Account deletion');
                $this->processSiteDeletion($siteDeletion);
                if ($siteDeletion->isWaiting()) {
                    $waiting[] = "{$site->name}: {$siteDeletion->waiting_reason}";

                    continue;
                }
                // Deleting the user would take the site's records along, and with them the way to find its files.
                if ($siteDeletion->status !== 'completed') {
                    throw new \RuntimeException("Site {$site->slug} could not be deleted. {$siteDeletion->processing_log}");
                }
                $log .= "Deleted site: {$site->slug}\n";
            }

            if ($waiting !== []) {
                $this->wait($request, implode(' ', $waiting), $log);

                return;
            }

            $exports = $this->storage->cleanUserExports($user);
            $log .= "Deleted from storage: {$exports} export(s)\n";

            // Anonymise user record (GDPR anonymisation preferred over deletion where needed for audit)
            $user->update([
                'name' => 'Deleted User',
                'email' => 'deleted_' . $user->id . '@lifna.deleted',
                'phone' => null,
                'company_name' => null,
            ]);
            $user->forceDelete();
            $log .= "User record anonymised and deleted\n";

            $request->update([
                'status' => 'completed',
                'waiting_reason' => null,
                'processed_at' => now(),
                'processing_log' => $log,
            ]);
        } catch (\Throwable $e) {
            $request->update([
                'status' => 'failed',
                'waiting_reason' => null,
                'processing_log' => 'Error: ' . $e->getMessage(),
            ]);
            Log::error('Account deletion failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }
    }
}
