<?php

namespace App\Http\Controllers;

use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupService;
use App\Services\BackupStorageProvider;
use App\Services\Demo\DemoMode;
use App\Services\LocalDocker;
use App\Services\PodBackupService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class BackupController extends Controller
{
    public function __construct(private readonly BackupService $backupService) {}

    public function index(string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        return redirect()->route('sites.backups', [$site->slug, 'env' => $env->slug]);
    }

    /** Backups as a section of the site: one page, with the environment chosen on it. Production is the default. */
    public function site(Request $request, string $slug): View
    {
        $site = $this->getSiteForUser($slug);
        $environments = $site->selectableEnvironments();
        $env = $environments->firstWhere('slug', $request->query('env')) ?? $environments->first();

        if (! $env instanceof Environment) {
            return view('backups.site', ['site' => $site, 'environments' => $environments, 'env' => null, 'backups' => null, 'summary' => null]);
        }

        $restorePoints = $env->backups()->where('status', 'complete');
        $last = (clone $restorePoints)->first();

        return view('backups.site', [
            'site' => $site,
            'environments' => $environments,
            'env' => $env,
            'backups' => $env->backups()->with(['createdBy'])->paginate(20)->withQueryString(),
            'summary' => [
                'last' => $last,
                'count' => (clone $restorePoints)->count(),
                'oldest' => (clone $restorePoints)->reorder()->oldest()->first(),
                'latest' => $env->backups()->reorder()->latest('created_at')->first(),
                'next' => $this->nextNightlyBackup($env),
                'timezone' => config()->string('app.timezone'),
                'storage' => app(BackupStorageProvider::class)->describe(),
                'retention' => (array) config('lifna.backup.retention'),
            ],
        ]);
    }

    /**
     * The nightly run (routes/console.php, 02:00 app time) only covers production, and only
     * runs where there is something to back up: local Docker or Pods. Demo mode simulates it.
     */
    private function nextNightlyBackup(Environment $env): ?Carbon
    {
        $scheduled = LocalDocker::enabled() || (bool) config('lifna.pod.enabled') || DemoMode::enabled();
        if (! $env->isProduction() || ! $scheduled || app(PodBackupService::class)->blockerFor($env) !== null) {
            return null;
        }

        $tonight = now()->setTime(2, 0);

        return now()->lt($tonight) ? $tonight : $tonight->addDay();
    }

    public function store(Request $request, string $slug, string $envSlug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);

        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        $user = $request->user();
        abort_unless($env instanceof Environment && $user instanceof User, 403);
        if (($blocker = app(PodBackupService::class)->blockerFor($env)) !== null) {
            return back()->with('error', $blocker);
        }

        $backup = $this->backupService->queueManualBackup($site, $env, $user);

        return back()->with('success', "Backup queued (ID: {$backup->id}).");
    }

    public function download(string $slug, Backup $backup, string $kind)
    {
        $site = $this->getSiteForUser($slug);
        // A backup holds the whole database, so read-only access to the site is not enough.
        $this->authorize('update', $site);
        abort_unless($backup->site_id === $site->id, 404);
        abort_unless(in_array($kind, ['db', 'files'], true), 404);

        $path = $kind === 'db' ? $backup->db_path : $backup->files_path;
        $archive = null;
        if ($backup->isPodArchive() && $backup->status === 'complete') {
            // Pod backups only exist offsite, sealed: hand over a decrypted copy and drop it after.
            $archive = $this->backupService->materializeForRestore($backup, $kind);
            $path = $archive['path'];
        }
        abort_unless($path && file_exists($path), 404);

        $extension = $kind === 'db' ? 'sql.gz' : 'tar.gz';
        $filename = "{$site->slug}-{$backup->environment->slug}-{$backup->id}-{$kind}.{$extension}";

        // Audit — every backup download is recorded for the user's GDPR trail
        app(\App\Services\ActionRecorder::class)
            ->start('audit', $site, $backup->environment, request()->user(), "Downloaded {$kind} from backup #{$backup->id}")
            ->succeed('Done.');

        $response = response()->download($path, $filename);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        if ($archive !== null) {
            $response->deleteFileAfterSend();
            foreach (array_diff($archive['temporary_paths'], [$archive['path']]) as $temporary) {
                @unlink($temporary);
            }
        }

        return $response;
    }

    public function restore(Request $request, string $slug, Backup $backup)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('deploy', $site);
        abort_unless($backup->site_id === $site->id, 404);

        $validated = $request->validate([
            'target_environment_id' => ['required', 'exists:environments,id'],
            'confirmed' => ['accepted'],
        ]);

        $targetEnv = $site->environments()->findOrFail($validated['target_environment_id']);
        $this->backupService->restoreBackup($backup, $targetEnv, $request->user());

        return back()->with('success', "Backup restore queued for '{$targetEnv->name}'. See Activity for progress.");
    }

    private function getSiteForUser(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return $site;
    }
}
