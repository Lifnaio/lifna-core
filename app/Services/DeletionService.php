<?php

namespace App\Services;

use App\Jobs\ProcessDeletionJob;
use App\Models\DeletionRequest;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

class DeletionService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly SiteStorageCleaner $storage,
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

            // Delete all environments
            foreach ($site->environments()->withTrashed()->get() as $env) {
                $env->update(['status' => 'deleting']);
                $this->provisioner->deleteEnvironment($env);
                $env->delete();
                $log .= "Deleted environment: {$env->name}\n";
            }

            // Delete site infrastructure
            $this->provisioner->deleteSite($site);
            $log .= "Deleted site infrastructure\n";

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
                'processed_at' => now(),
                'processing_log' => $log,
            ]);
        } catch (\Throwable $e) {
            $request->update([
                'status' => 'failed',
                'processing_log' => 'Error: ' . $e->getMessage(),
            ]);
            Log::error('Site deletion failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }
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
            foreach ($user->sites()->withTrashed()->get() as $site) {
                $siteDeletion = $this->requestSiteDeletion($user, $site, 'Account deletion');
                $this->processSiteDeletion($siteDeletion);
                // Deleting the user would take the site's records along, and with them the way to find its files.
                if ($siteDeletion->status !== 'completed') {
                    throw new \RuntimeException("Site {$site->slug} could not be deleted. {$siteDeletion->processing_log}");
                }
                $log .= "Deleted site: {$site->slug}\n";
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
                'processed_at' => now(),
                'processing_log' => $log,
            ]);
        } catch (\Throwable $e) {
            $request->update([
                'status' => 'failed',
                'processing_log' => 'Error: ' . $e->getMessage(),
            ]);
            Log::error('Account deletion failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }
    }
}
