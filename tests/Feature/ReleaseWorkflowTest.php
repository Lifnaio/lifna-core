<?php

use Symfony\Component\Yaml\Yaml;

function releaseWorkflow(string $file): array
{
    return Yaml::parseFile(base_path(".github/workflows/{$file}"));
}

test('Lifna Cloud deploys only from a published release or a release tag, after CI and approval', function (): void {
    $job = releaseWorkflow('deploy-production.yml')['jobs']['deploy-cloud'];

    expect($job['environment']['name'])->toBe('lifna-cloud')
        ->and($job['needs'])->toBe(['test', 'build-runner', 'build-shell-broker'])
        ->and($job['if'])
        ->toContain("github.repository == 'lifnaio/lifna-core'")
        ->toContain("github.event_name == 'release' && ! github.event.release.prerelease")
        ->toContain("github.event_name == 'workflow_dispatch' && startsWith(github.ref, 'refs/tags/')")
        ->not->toContain("'push'");
});

test('only the approved job can read the deploy hook', function (): void {
    foreach (glob(base_path('.github/workflows/*.yml')) as $path) {
        foreach (releaseWorkflow(basename($path))['jobs'] as $name => $job) {
            if ($name !== 'deploy-cloud') {
                expect(json_encode($job))->not->toContain('LIFNA_CLOUD_DEPLOY_HOOK');
            }
        }
    }
});

test('no workflow deploys over SSH', function (): void {
    foreach (glob(base_path('.github/workflows/*.yml')) as $path) {
        expect(file_get_contents($path))->not->toContain('PRODUCTION_SSH');
    }
});
