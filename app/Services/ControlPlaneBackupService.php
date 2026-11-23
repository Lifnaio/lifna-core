<?php

namespace App\Services;

use App\Models\PlatformBackup;
use App\Models\User;
use App\Notifications\PlatformBackupFailedNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ControlPlaneBackupService
{
    public function createBackup(): PlatformBackup
    {
        $backup = PlatformBackup::create([
            'status' => 'running',
            'retention_tier' => $tier = $this->retentionTier(),
            'expires_at' => match ($tier) {
                'monthly' => now()->addMonths((int) config('lifna.backup.retention.monthly', 3)),
                'weekly' => now()->addWeeks((int) config('lifna.backup.retention.weekly', 4)),
                default => now()->addDays((int) config('lifna.backup.retention.daily', 7)),
            },
        ]);

        try {
            $path = $this->dumpDatabase($backup);
            $encrypted = app(BackupArchiveCryptor::class)->encrypt($path);
            $this->verifyArchive($encrypted);
            $remote = $this->upload($backup, $encrypted);
            $backup->update([
                'status' => 'complete',
                'storage_disk' => config('lifna.backup_offsite.disk'),
                'local_path' => $encrypted,
                'offsite_path' => $remote,
                'encryption_algorithm' => 'secretstream-xchacha20poly1305',
                'size_bytes' => filesize($encrypted),
                'checksum' => hash_file('sha256', $encrypted),
                'integrity_checksum' => hash_file('sha256', $encrypted),
                'verified_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $backup->update(['status' => 'failed', 'notes' => $e->getMessage()]);
            Log::error('Control-plane backup failed', ['backup_id' => $backup->id, 'error' => $e->getMessage()]);
            $recipients = \Spatie\Permission\Models\Role::where('name', 'admin')->exists()
                ? User::role('admin')->get()
                : collect();
            $recipients->each->notify(new PlatformBackupFailedNotification($backup));
        }

        return $backup->fresh();
    }

    public function prune(): int
    {
        if (! config('lifna.backup.pruning_enabled') || ! PlatformBackup::whereNotNull('restore_tested_at')->exists()) {
            return 0;
        }
        $backups = PlatformBackup::where('status', 'complete')->whereNotNull('verified_at')->latest('created_at')->get();
        $keep = $backups->take(1)->pluck('id');
        foreach ([
            'daily' => fn (PlatformBackup $item): string => $item->created_at->toDateString(),
            'weekly' => fn (PlatformBackup $item): string => $item->created_at->format('o-W'),
            'monthly' => fn (PlatformBackup $item): string => $item->created_at->format('Y-m'),
        ] as $period => $bucket) {
            $keep = $keep->merge($backups->unique($bucket)->take((int) config("lifna.backup.retention.{$period}"))->pluck('id'));
        }
        $removed = 0;
        foreach ($backups->whereNotIn('id', $keep) as $backup) {
            if ($backup->offsite_path && $backup->storage_disk) {
                Storage::disk($backup->storage_disk)->delete($backup->offsite_path);
            }
            if ($backup->local_path) {
                @unlink($backup->local_path);
            }
            $backup->delete();
            $removed++;
        }

        return $removed;
    }

    private function dumpDatabase(PlatformBackup $backup): string
    {
        $directory = config('lifna.backups_path') . '/control-plane';
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create protected control-plane backup directory.');
        }
        $path = $directory . '/lifna_' . now()->format('YmdHis') . '_' . $backup->id . '.sql.gz';
        $output = gzopen($path, 'wb9');
        if ($output === false) {
            throw new RuntimeException('Could not create control-plane backup archive.');
        }

        $connection = config('database.connections.' . config('lifna.backup.control_plane_connection', config('database.default')));
        $database = $connection['database'] ?? null;
        $password = $connection['password'] ?? null;
        if (! is_string($database) || $database === '' || ! is_string($password)) {
            gzclose($output);
            @unlink($path);
            throw new RuntimeException('Control-plane database credentials are incomplete.');
        }

        $command = [
            config('lifna.backup.control_plane_dump_binary', 'mariadb-dump'),
            '--single-transaction', '--quick', '--routines', '--events', '--triggers', '--add-drop-table', '--databases',
            '--no-tablespaces', '--hex-blob',
            '--host=' . ($connection['host'] ?? '127.0.0.1'),
            '--port=' . ($connection['port'] ?? 3306),
            '--user=' . ($connection['username'] ?? ''),
            $database,
        ];
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['MYSQL_PWD' => $password], ['bypass_shell' => true]);
        if (! is_resource($process)) {
            gzclose($output);
            @unlink($path);
            throw new RuntimeException('Could not start control-plane database dump.');
        }

        try {
            stream_set_blocking($pipes[1], false);
            $deadline = microtime(true) + (int) config('lifna.backup.control_plane_timeout_seconds', 1800);
            while (true) {
                $chunk = fread($pipes[1], 1024 * 1024);
                if ($chunk !== false && $chunk !== '') {
                    gzwrite($output, $chunk);
                }
                $status = proc_get_status($process);
                if (! $status['running']) {
                    break;
                }
                if (microtime(true) > $deadline) {
                    proc_terminate($process);
                    throw new RuntimeException('Control-plane database dump timed out.');
                }
                usleep(10000);
            }
            stream_copy_to_stream($pipes[1], $output);
            $stderr = stream_get_contents($pipes[2]) ?: '';
            $exit = proc_close($process);
            if ($exit !== 0) {
                throw new RuntimeException('Control-plane database dump failed: ' . substr(trim($stderr), -500));
            }
        } catch (\Throwable $e) {
            @proc_terminate($process);
            @fclose($pipes[1]);
            @fclose($pipes[2]);
            gzclose($output);
            @unlink($path);
            throw $e;
        }
        gzclose($output);

        return $path;
    }

    private function verifyArchive(string $encrypted): void
    {
        $plain = app(BackupArchiveCryptor::class)->decryptToTemporaryFile($encrypted);
        try {
            $handle = gzopen($plain, 'rb');
            if ($handle === false) {
                throw new RuntimeException('Control-plane backup gzip validation failed.');
            }
            $hasDatabaseStatement = false;
            while (! gzeof($handle)) {
                $chunk = gzread($handle, 1024 * 1024);
                if ($chunk === false) {
                    throw new RuntimeException('Control-plane backup gzip validation failed.');
                }
                $hasDatabaseStatement = $hasDatabaseStatement || str_contains($chunk, 'CREATE DATABASE');
            }
            gzclose($handle);
            if (! $hasDatabaseStatement) {
                throw new RuntimeException('Control-plane dump does not contain database creation metadata.');
            }
        } finally {
            @unlink($plain);
        }
    }

    private function upload(PlatformBackup $backup, string $path): string
    {
        $disk = config('lifna.backup_offsite.disk');
        if (! $disk) {
            throw new RuntimeException('Offsite backup disk is not configured.');
        }
        $remote = trim((string) config('lifna.backup_offsite.prefix', 'lifna-backups'), '/') . '/control-plane/' . $backup->id . '/' . basename($path);
        $stream = fopen($path, 'rb');
        try {
            Storage::disk($disk)->put($remote, $stream);
            if (Storage::disk($disk)->size($remote) !== filesize($path)) {
                throw new RuntimeException('Uploaded control-plane backup size does not match.');
            }
        } finally {
            fclose($stream);
        }

        return $remote;
    }

    private function retentionTier(): string
    {
        $today = now();

        return $today->isSameDay($today->copy()->startOfMonth()) ? 'monthly' : ($today->isMonday() ? 'weekly' : 'daily');
    }
}
