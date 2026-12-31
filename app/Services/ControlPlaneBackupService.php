<?php

namespace App\Services;

use App\Models\PlatformBackup;
use App\Models\User;
use App\Notifications\PlatformBackupFailedNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;

class ControlPlaneBackupService
{
    public function __construct(private readonly DatabaseDumper $dumper) {}

    /**
     * Without local Docker, Lifna backs its database up once encrypted backups and somewhere to keep
     * them are set up. Until then the only copies are the database host's own.
     */
    public function takesOwnBackups(): bool
    {
        if (LocalDocker::enabled()) {
            return true;
        }

        return config('lifna.backup.enabled') && filled(config('lifna.backup_offsite.disk'));
    }

    public function createBackup(): PlatformBackup
    {
        $backup = PlatformBackup::create([
            'status' => 'running',
            'retention_tier' => $tier = $this->retentionTier(),
            'expires_at' => match ($tier) {
                'monthly' => now()->addMonths(config()->integer('lifna.backup.retention.monthly', 3)),
                'weekly' => now()->addWeeks(config()->integer('lifna.backup.retention.weekly', 4)),
                default => now()->addDays(config()->integer('lifna.backup.retention.daily', 7)),
            },
        ]);

        $path = null;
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
            // Without local Docker the disk is small and wiped on every deploy, so storage has the only copy.
            if (! LocalDocker::enabled()) {
                @unlink($encrypted);
                $backup->update(['local_path' => null]);
            }
        } catch (\Throwable $e) {
            if ($path !== null) {
                // Unencrypted if this stopped before encrypting, so it can't stay.
                @unlink($path);
                if (! LocalDocker::enabled()) {
                    @unlink($path . '.enc');
                }
            }
            $backup->update(['status' => 'failed', 'notes' => $e->getMessage()]);
            Log::error('Control-plane backup failed', ['backup_id' => $backup->id, 'error' => $e->getMessage()]);
            Notification::send(User::administrators(), new PlatformBackupFailedNotification($backup));
        }

        return $backup->refresh();
    }

    public function prune(): int
    {
        if (! config('lifna.backup.pruning_enabled') || ! PlatformBackup::whereNotNull('restore_tested_at')->exists()) {
            return 0;
        }
        $backups = PlatformBackup::where('status', 'complete')->whereNotNull('verified_at')->latest('created_at')->get();
        $keep = $backups->take(1)->pluck('id');
        foreach ([
            'daily' => fn (PlatformBackup $item): string => (string) $item->created_at?->toDateString(),
            'weekly' => fn (PlatformBackup $item): string => (string) $item->created_at?->format('o-W'),
            'monthly' => fn (PlatformBackup $item): string => (string) $item->created_at?->format('Y-m'),
        ] as $period => $bucket) {
            $keep = $keep->merge($backups->unique($bucket)->take(config()->integer("lifna.backup.retention.{$period}"))->pluck('id'));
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

    private function dumpBinary(): string
    {
        return config()->string('lifna.backup.control_plane_dump_binary', 'mariadb-dump');
    }

    private function dumpToolInstalled(): bool
    {
        return is_executable($this->dumpBinary()) || (new ExecutableFinder)->find($this->dumpBinary()) !== null;
    }

    private function dumpDatabase(PlatformBackup $backup): string
    {
        $directory = config()->string('lifna.backups_path') . '/control-plane';
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create protected control-plane backup directory.');
        }
        $path = $directory . '/lifna_' . now()->format('YmdHis') . '_' . $backup->id . '.sql.gz';
        $output = gzopen($path, 'wb9');
        if ($output === false) {
            throw new RuntimeException('Could not create control-plane backup archive.');
        }

        $connectionName = config('lifna.backup.control_plane_connection');
        $connection = config('database.connections.' . (is_string($connectionName) && $connectionName !== '' ? $connectionName : config()->string('database.default')));
        $connection = is_array($connection) ? $connection : [];
        try {
            // A Docker host is expected to have the tool, so there a missing one is a fault to report.
            if ($this->dumpToolInstalled() || LocalDocker::enabled()) {
                $this->dumpWithTool($connection, $output);
            } else {
                $this->dumper->dump($connection, fn (string $sql) => $this->append($output, $sql));
            }
        } catch (\Throwable $e) {
            gzclose($output);
            @unlink($path);
            throw $e;
        }
        if (! gzclose($output)) {
            @unlink($path);
            throw new RuntimeException('Could not finish writing the control-plane backup archive.');
        }

        return $path;
    }

    /** @param  resource  $output */
    private function append($output, string $data): void
    {
        if (gzwrite($output, $data) !== strlen($data)) {
            throw new RuntimeException('Could not write the control-plane backup archive. The disk may be full.');
        }
    }

    /**
     * @param  array<mixed>  $connection
     * @param  resource  $output
     */
    private function dumpWithTool(array $connection, $output): void
    {
        $database = $connection['database'] ?? null;
        $password = $connection['password'] ?? null;
        $host = $connection['host'] ?? '127.0.0.1';
        $port = $connection['port'] ?? 3306;
        $username = $connection['username'] ?? '';
        if (! is_string($database) || $database === '' || ! is_string($password)
            || ! is_string($host) || ! is_scalar($port) || ! is_string($username)) {
            throw new RuntimeException('Control-plane database credentials are incomplete.');
        }

        $binary = $this->dumpBinary();
        if (! $this->dumpToolInstalled()) {
            throw new RuntimeException("The database dump tool {$binary} is not installed on this server.");
        }

        $command = [
            $binary,
            '--single-transaction', '--quick', '--routines', '--events', '--triggers', '--add-drop-table', '--databases',
            '--no-tablespaces', '--hex-blob',
            '--host=' . $host,
            '--port=' . $port,
            '--user=' . $username,
            $database,
        ];
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [...getenv(), 'MYSQL_PWD' => $password], ['bypass_shell' => true]);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start control-plane database dump.');
        }

        try {
            stream_set_blocking($pipes[1], false);
            // Drain stderr as we go: a full stderr pipe would block the dump forever.
            stream_set_blocking($pipes[2], false);
            $stderr = '';
            $deadline = microtime(true) + config()->integer('lifna.backup.control_plane_timeout_seconds', 1800);
            while (true) {
                $chunk = fread($pipes[1], 1024 * 1024);
                if ($chunk !== false && $chunk !== '') {
                    $this->append($output, $chunk);
                }
                $stderr = substr($stderr . (fread($pipes[2], 65536) ?: ''), -4096);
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
            stream_set_blocking($pipes[1], true);
            while (($chunk = fread($pipes[1], 1024 * 1024)) !== false && $chunk !== '') {
                $this->append($output, $chunk);
            }
            $stderr .= stream_get_contents($pipes[2]) ?: '';
            $exit = proc_close($process);
            if ($exit !== 0) {
                throw new RuntimeException('Control-plane database dump failed: ' . substr(trim($stderr), -500));
            }
        } catch (\Throwable $e) {
            @proc_terminate($process);
            @fclose($pipes[1]);
            @fclose($pipes[2]);
            throw $e;
        }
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
        if (! is_string($disk) || $disk === '') {
            throw new RuntimeException('Offsite backup disk is not configured.');
        }
        $remote = trim(config()->string('lifna.backup_offsite.prefix', 'lifna-backups'), '/') . '/control-plane/' . $backup->id . '/' . basename($path);
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Could not read encrypted control-plane backup for upload.');
        }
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
