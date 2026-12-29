<?php

namespace App\Http\Controllers;

use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DataExportService;
use App\Services\DataTransferService;
use App\Services\DdevConnections;
use App\Services\PodBackupService;
use App\Services\PodSiteProvisioningService;
use App\Services\SelectedEnvironment;
use App\Services\SiteMigration;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class DataExportController extends Controller
{
    public function __construct(private readonly DataExportService $exportService) {}

    public function create(string $slug, SelectedEnvironment $selected, SiteMigration $migration, DataTransferService $transfers, DdevConnections $connections): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $selectedEnvironment = $selected->orProduction($site);

        $exports = DataExportRequest::where('site_id', $site->id)
            ->where('user_id', auth()->id())
            ->with(['user', 'environment'])
            ->latest()->paginate(15);

        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $projects = $selectedEnvironment instanceof Environment ? $connections->for($site, $selectedEnvironment) : collect();

        return view('sites.export', [
            'site' => $site,
            'selectedEnvironment' => $selectedEnvironment,
            'environments' => $selected->choices($site),
            'exports' => $exports,
            'connections' => $connections,
            'projects' => $projects,
            'connection' => $connections->current($projects, $user),
            'runtime' => $selectedEnvironment instanceof Environment ? $this->exportService->localRuntime($site, $selectedEnvironment) : null,
            'troubleshooting' => $selectedEnvironment instanceof Environment ? $connections->troubleshooting($site, $selectedEnvironment, $connections->current($projects, $user), $user) : [],
            'scrubbed' => $selectedEnvironment instanceof Environment && $transfers->handles($selectedEnvironment) && $transfers->scrubs($selectedEnvironment),
            'liveEnvironment' => Environment::where('site_id', $site->id)->where('type', 'production')->get()->first(fn (Environment $env): bool => $transfers->handles($env)),
            'import' => $selectedEnvironment instanceof Environment ? [
                'last' => $migration->lastUpload($selectedEnvironment),
                'connected' => $connections->canPush($site, $selectedEnvironment, $user),
                'command' => $migration->pushCommand($site, $selectedEnvironment),
                'recoveryProblem' => $transfers->recoveryProblem($selectedEnvironment),
                'lastBackup' => $selectedEnvironment->backups()->where('status', 'complete')->where('type', '!=', 'export')->whereNotNull('verified_at')->latest('id')->first(),
                'servesVisitors' => $migration->servesVisitors($site, $selectedEnvironment),
            ] : null,
            'codeExportsUnavailable' => $selectedEnvironment instanceof Environment && $this->waitsForServerUpdate($selectedEnvironment),
        ]);
    }

    public function store(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $validated = $request->validate([
            'environment_id' => ['required', 'exists:environments,id'],
            'type' => ['required', 'in:site_db,site_files,site_code,full_site,local_dev_kit'],
            'gdpr_acknowledged' => ['accepted'],
        ]);

        $env = $site->environments()->where('status', 'active')->findOrFail($validated['environment_id']);
        if ($validated['type'] === 'local_dev_kit' && ! $site->usesMariadb()) {
            return back()->withErrors(['type' => 'The local development kit requires a MariaDB site.'])->withInput();
        }
        if ($env instanceof Environment && ! in_array($validated['type'], ['site_db', 'site_files'], true) && $this->waitsForServerUpdate($env)) {
            return back()->withErrors(['type' => PodSiteProvisioningService::CODE_EXPORT_NEEDS_UPDATE])->withInput();
        }
        $export = $this->exportService->createExport($request->user(), $site, $env, $validated['type']);

        return redirect()->route('exports.show', $export->id)
            ->with('success', 'Export is being prepared.');
    }

    public function show(Request $request, DataExportRequest $export)
    {
        $this->authorizeExport($export);

        if ($request->wantsJson()) {
            return response()->json([
                'status' => $export->isExpired() ? 'expired' : $export->status,
                'stage' => $export->stage,
                'failure_reason' => $export->status === 'failed' ? $export->failure_reason : null,
                'download_url' => $export->isReady() ? $export->downloadUrl() : null,
            ])->header('Cache-Control', 'private, no-store');
        }

        if ($export->environment instanceof Environment) {
            app(SelectedEnvironment::class)->use($export->environment);
        }

        return view('sites.export-show', ['export' => $export]);
    }

    public function destroy(DataExportRequest $export): \Illuminate\Http\RedirectResponse
    {
        $this->authorizeExport($export);
        abort_if(in_array($export->status, ['pending', 'processing'], true), 409);
        $site = $export->site()->firstOrFail();
        abort_unless($this->exportService->deleteFile($export), 500, 'Unable to delete export.');
        app(\App\Services\ActionRecorder::class)
            ->start('audit', $site, $export->environment()->first(), auth()->user(), 'Deleted data export')
            ->succeed('Export deleted.');
        $environment = $export->environment()->first();
        $export->delete();

        return redirect()->route('exports.create', array_filter([$site->slug, 'tab' => 'export', 'env' => $environment?->slug]))->with('success', 'Export deleted.');
    }

    public function download(string $token)
    {
        $export = DataExportRequest::where('download_token', $token)->firstOrFail();

        $this->authorizeExport($export);

        if (! $export->isReady()) {
            return back()->withErrors(['error' => 'Export not available or has expired.']);
        }

        if ($export->site && $export->user) {
            app(\App\Services\ActionRecorder::class)
                ->start('audit', $export->site, $export->environment, $export->user, "Downloaded data export ({$export->type})")
                ->succeed('Done.');
        }

        return $this->exportService->getDownloadResponse($export);
    }

    /** Code can only be exported from a Pod whose agent can copy it out. */
    private function waitsForServerUpdate(Environment $env): bool
    {
        $pods = app(PodBackupService::class);

        return $pods->handles($env) && ! $pods->canCopyParts($env);
    }

    private function authorizeExport(DataExportRequest $export): void
    {
        $site = $export->site()->first();
        abort_unless($site && ($export->user_id === auth()->id() || auth()->user()->isAdmin()), 403);
        $this->authorize('update', $site);
    }
}
