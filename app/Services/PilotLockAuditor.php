<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

class PilotLockAuditor
{
    /** @return list<array{package: string, advisory_id: string, title: string|null, affected_versions: string|null, cve: string|null, severity: string|null, advisory_url: string|null, installed_version: string}> */
    public function audit(string $lock): array
    {
        $data = json_decode($lock, true);
        if (! is_array($data) || ! is_array($data['packages'] ?? null) || ! is_array($data['packages-dev'] ?? null)) {
            throw new RuntimeException('Invalid Composer lock file; security update reconciliation stopped.');
        }
        $directory = storage_path('app/private/pilot-audit-' . Str::uuid());
        File::ensureDirectoryExists($directory, 0700);
        try {
            File::put($directory . '/composer.json', '{"name":"lifna/pilot-audit","repositories":[{"type":"composer","url":"https://packages.drupal.org/8"}],"config":{"allow-plugins":false}}');
            File::put($directory . '/composer.lock', $lock);
            // Never install dependencies or execute repository scripts during reconciliation.
            $result = Process::path($directory)->timeout(120)->env(['COMPOSER_HOME' => $directory, 'COMPOSER' => 'composer.json'])->run([
                'composer', 'audit', '--locked', '--format=json', '--no-interaction', '--no-plugins', '--no-scripts',
            ]);
            $audit = json_decode($result->output(), true);
            if (! in_array($result->exitCode(), [0, 1, 2, 3], true) || ! is_array($audit) || ! is_array($audit['advisories'] ?? null)) {
                throw new RuntimeException('Composer audit failed; security update pull requests were left open.');
            }
            foreach ($audit['advisories'] as $advisories) {
                if (! is_array($advisories)) {
                    throw new RuntimeException('Composer returned malformed advisories.');
                }
                foreach ($advisories as $advisory) {
                    if (! is_array($advisory) || ! is_string($advisory['advisoryId'] ?? null)) {
                        throw new RuntimeException('Composer returned an unidentified advisory.');
                    }
                }
            }

            return app(ComposerAuditParser::class)->parse(app(AdvisoryExceptions::class)->forLock($audit, $data));
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
