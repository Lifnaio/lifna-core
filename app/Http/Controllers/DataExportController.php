<?php

namespace App\Http\Controllers;

use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Services\DataExportService;
use App\Services\DataTransferService;
use App\Services\PodBackupService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class DataExportController extends Controller
{
    public function __construct(private readonly DataExportService $exportService) {}

    public function create(Request $request, string $slug): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $requestedEnvironment = $request->query('environment');
        $selectedEnvironment = null;

        if ($requestedEnvironment) {
            $selectedEnvironment = $site->environments()
                ->where('status', 'active')
                ->where(function ($query) use ($requestedEnvironment): void {
                    $query->where('slug', $requestedEnvironment);

                    if (ctype_digit((string) $requestedEnvironment)) {
                        $query->orWhere('id', (int) $requestedEnvironment);
                    }
                })
                ->first();
        }

        $selectedEnvironment ??= $site->environments()->where('status', 'active')->first();

        $exports = DataExportRequest::where('site_id', $site->id)
            ->where('user_id', auth()->id())
            ->with(['user', 'environment'])
            ->latest()->paginate(15);

        return view('sites.export', [
            'site' => $site,
            'selectedEnvironment' => $selectedEnvironment,
            'exports' => $exports,
            'accessTokens' => LocalAccessToken::where('site_id', $site->id)
                ->whereNull('revoked_at')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->with(['user', 'environment'])
                ->latest()->get(),
            'liveEnvironment' => Environment::where('site_id', $site->id)->where('type', 'production')->get()->first(fn (Environment $env): bool => app(DataTransferService::class)->handles($env)),
            'codeExportsUnavailable' => $selectedEnvironment instanceof Environment && app(PodBackupService::class)->handles($selectedEnvironment),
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
        if ($env instanceof Environment && $validated['type'] !== 'site_db' && $validated['type'] !== 'site_files' && app(PodBackupService::class)->handles($env)) {
            return back()->withErrors(['type' => 'Environments on Pods can export the database or uploaded files for now. Code exports are coming later.'])->withInput();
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
        $export->delete();

        return redirect()->route('exports.create', $site->slug)->with('success', 'Export deleted.');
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

    private function authorizeExport(DataExportRequest $export): void
    {
        $site = $export->site()->first();
        abort_unless($site && ($export->user_id === auth()->id() || auth()->user()->isAdmin()), 403);
        $this->authorize('update', $site);
    }
}
