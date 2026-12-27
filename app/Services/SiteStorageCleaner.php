<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Backup;
use App\Models\DataExportRequest;
use App\Models\DataTransfer;
use App\Models\Release;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Removes what a site or an account keeps in storage. The database rows that say where those files are
 * go with the site or user record, so this must finish first. It throws when storage refuses, which
 * keeps the record and lets the deletion be tried again.
 */
class SiteStorageCleaner
{
    public function __construct(
        private readonly BackupService $backups,
        private readonly DataExportService $exports,
        private readonly DataTransferService $transfers,
        private readonly ReleaseArtifactService $releases,
    ) {}

    /** @return array{backups: int, exports: int, transfers: int, releases: int} */
    public function cleanSite(Site $site): array
    {
        $removed = ['backups' => 0, 'exports' => 0, 'transfers' => 0, 'releases' => 0];

        foreach (Backup::withTrashed()->where('site_id', $site->id)->whereNull('deleted_at_storage')->get() as $backup) {
            $this->backups->discardBackup($backup);
            $removed['backups']++;
        }
        foreach (DataTransfer::where('site_id', $site->id)->whereNull('archives_deleted_at')->get() as $transfer) {
            $this->transfers->deleteArchives($transfer);
            $removed['transfers']++;
        }
        foreach (Release::where('site_id', $site->id)->whereNotNull('artifact_path')->where('status', '!=', 'expired')->get() as $release) {
            $this->releases->deleteArtifact($release);
            $release->update(['status' => 'expired', 'expired_at' => now()]);
            $removed['releases']++;
        }
        $removed['exports'] = $this->cleanExports(DataExportRequest::where('site_id', $site->id), 'The site was deleted.');

        return $removed;
    }

    /** Exports this person made of anyone's sites. */
    public function cleanUserExports(User $user): int
    {
        return $this->cleanExports(DataExportRequest::where('user_id', $user->id), 'The account was deleted.');
    }

    /** @param  Builder<DataExportRequest>  $query */
    private function cleanExports(Builder $query, string $reason): int
    {
        $count = 0;
        foreach ($query->where('status', '!=', 'expired')->get() as $export) {
            if (! $this->exports->deleteFile($export)) {
                throw new RuntimeException("Export #{$export->id} could not be deleted from storage.");
            }
            $this->exports->cleanupIncomplete($export);
            $export->update($export->status === 'ready'
                ? ['status' => 'expired', 'stage' => 'expired', 'encrypted_key' => null]
                : ['status' => 'failed', 'stage' => 'failed', 'encrypted_key' => null, 'failure_reason' => $export->failure_reason ?? $reason]);
            $count++;
        }

        return $count;
    }
}
