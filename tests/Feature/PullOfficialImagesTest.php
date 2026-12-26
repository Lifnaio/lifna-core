<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Runs the real script against a stand-in docker that refuses the registries named.
 *
 * @param  list<string>  $refusing
 * @return array{bool, list<string>}
 */
function pullOfficial(array $refusing): array
{
    $dir = sys_get_temp_dir() . '/lifna-pull-' . bin2hex(random_bytes(6));
    File::makeDirectory($dir);
    $cases = implode("\n", array_map(fn (string $registry): string => "case \"\$*\" in 'pull {$registry}'*) exit 1;; esac", $refusing));
    File::put("{$dir}/docker", "#!/bin/sh\necho \"\$*\" >> {$dir}/calls\n{$cases}\nexit 0\n");
    chmod("{$dir}/docker", 0755);

    try {
        $result = Process::env(['PATH' => $dir . ':' . getenv('PATH'), 'PULL_RETRY_SECONDS' => '0'])
            ->run(['bash', base_path('docker/drupal-runner/pull-official.sh'), 'php:8.4-apache']);

        return [$result->successful(), File::lines("{$dir}/calls")->filter()->values()->all()];
    } finally {
        File::deleteDirectory($dir);
    }
}

test('base images come from the usual registry when it answers', function (): void {
    expect(pullOfficial([]))->toBe([true, ['pull public.ecr.aws/docker/library/php:8.4-apache']]);
});

test('a registry that keeps refusing is retried, then another takes over under the usual name', function (): void {
    $ecr = 'pull public.ecr.aws/docker/library/php:8.4-apache';

    expect(pullOfficial(['public.ecr.aws', 'docker.io']))->toBe([true, [
        $ecr, $ecr, $ecr,
        'pull docker.io/library/php:8.4-apache',
        'pull mirror.gcr.io/library/php:8.4-apache',
        'tag mirror.gcr.io/library/php:8.4-apache public.ecr.aws/docker/library/php:8.4-apache',
    ]]);
});

test('the build stops when no registry has the image', function (): void {
    [$successful, $calls] = pullOfficial(['public.ecr.aws', 'docker.io', 'mirror.gcr.io']);

    expect($successful)->toBeFalse()->and($calls)->toHaveCount(5);
});
