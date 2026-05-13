<?php

namespace App\Services;

use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class DataExportService
{
    public function __construct(private readonly SiteProvisioningService $provisioner) {}

    public function createExport(User $user, Site $site, Environment $env, string $type): DataExportRequest
    {
        $request = DataExportRequest::create([
            'user_id' => $user->id,
            'site_id' => $site->id,
            'environment_id' => $env->id,
            'type' => $type,
            'status' => 'processing',
            'expires_at' => now()->addHours(config('lifna.export_expiry_hours', 24)),
            'gdpr_warning_shown' => 'Acknowledged on ' . now()->toDateTimeString() . ' by user ' . $user->id,
        ]);

        try {
            $this->processExport($request, $site, $env);
        } catch (\Throwable $e) {
            $request->update(['status' => 'failed']);
            Log::error('Export failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }

        return $request->fresh();
    }

    private function processExport(DataExportRequest $request, Site $site, Environment $env): void
    {
        $basePath = config('lifna.exports_path') . '/' . $site->slug;
        @mkdir($basePath, 0750, true);

        $timestamp = now()->format('YmdHis');
        $extByType = ['site_db' => 'sql.gz', 'site_files' => 'tar.gz', 'site_code' => 'tar.gz', 'full_site' => 'tar.gz'];
        $ext = $extByType[$request->type] ?? 'tar.gz';
        $filePath = $basePath . '/export_' . $timestamp . '_' . $request->type . '.' . $ext;

        $result = match ($request->type) {
            'site_db' => $this->provisioner->dumpDatabase($env, $filePath),
            'site_files' => $this->provisioner->dumpFiles($env, $filePath),
            'site_code' => $this->provisioner->dumpCodebase($env, $filePath),
            'full_site' => $this->dumpFullSite($env, $filePath),
            default => ['success' => false, 'output' => 'Unknown export type'],
        };

        if (! $result['success']) {
            throw new \RuntimeException($result['output'] ?? 'Export failed');
        }

        if (file_exists($filePath)) {
            @chmod($filePath, 0600);
        }

        $request->update([
            'status' => 'ready',
            'file_path' => $filePath,
            'file_size' => file_exists($filePath) ? filesize($filePath) : 0,
            'download_token' => bin2hex(random_bytes(32)),
        ]);
    }

    /** Bundle DB + files + code into a single tarball with subfolders. */
    private function dumpFullSite(Environment $env, string $filePath): array
    {
        $tmp = sys_get_temp_dir() . '/lifna-export-' . uniqid();
        @mkdir($tmp, 0700, true);

        $db = $this->provisioner->dumpDatabase($env, $tmp . '/db.sql.gz');
        if (! $db['success']) {
            return $db;
        }
        $files = $this->provisioner->dumpFiles($env, $tmp . '/files.tar.gz');
        if (! $files['success']) {
            return $files;
        }
        $code = $this->provisioner->dumpCodebase($env, $tmp . '/code.tar.gz');
        if (! $code['success']) {
            return $code;
        }

        $tar = new \Symfony\Component\Process\Process(['tar', '-czf', $filePath, '-C', $tmp, '.']);
        $tar->setTimeout(600);
        $tar->run();

        @unlink($tmp . '/db.sql.gz');
        @unlink($tmp . '/files.tar.gz');
        @unlink($tmp . '/code.tar.gz');
        @rmdir($tmp);

        return [
            'success' => $tar->isSuccessful(),
            'output' => $tar->getErrorOutput(),
            'exit_code' => $tar->getExitCode() ?? 1,
        ];
    }

    public function getDownloadResponse(DataExportRequest $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        if (! $request->isReady()) {
            throw new \RuntimeException('Export not ready or expired.');
        }

        $request->update(['downloaded_at' => now()]);

        // Log download for GDPR audit trail — do not log file contents
        Log::info('Data export downloaded', [
            'export_id' => $request->id,
            'user_id' => $request->user_id,
            'site_id' => $request->site_id,
            'type' => $request->type,
        ]);

        $response = response()->download($request->file_path);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    public function expireOldExports(): int
    {
        $count = 0;
        DataExportRequest::where('expires_at', '<', now())
            ->where('status', 'ready')
            ->each(function ($req) use (&$count) {
                if ($req->file_path && file_exists($req->file_path)) {
                    @unlink($req->file_path);
                }
                $req->update(['status' => 'expired']);
                $count++;
            });

        return $count;
    }
}
