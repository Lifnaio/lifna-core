<?php

namespace App\Http\Controllers;

use App\Models\DataExportRequest;
use App\Models\Site;
use App\Services\DataExportService;
use Illuminate\Http\Request;

class DataExportController extends Controller
{
    public function __construct(private readonly DataExportService $exportService) {}

    public function create(Request $request, string $slug)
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

        return view('sites.export', ['site' => $site, 'selectedEnvironment' => $selectedEnvironment]);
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

        $env = $site->environments()->findOrFail($validated['environment_id']);
        $export = $this->exportService->createExport($request->user(), $site, $env, $validated['type']);

        return redirect()->route('exports.show', $export->id)
            ->with('success', 'Export is being prepared.');
    }

    public function show(DataExportRequest $export)
    {
        if ($export->user_id !== auth()->id() && ! auth()->user()->isAdmin()) {
            abort(403);
        }

        return view('sites.export-show', ['export' => $export]);
    }

    public function download(string $token)
    {
        $export = DataExportRequest::where('download_token', $token)->firstOrFail();

        if ($export->user_id !== auth()->id() && ! auth()->user()->isAdmin()) {
            abort(403);
        }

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
}
