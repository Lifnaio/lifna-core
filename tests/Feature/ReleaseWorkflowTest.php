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

test('jobs for a Hetzner host stay off unless the repository turns them on', function (): void {
    expect(releaseWorkflow('deploy-production.yml')['jobs']['deploy']['if'])->toStartWith("vars.LIFNA_HETZNER_DEPLOY == 'true' &&")
        ->and(releaseWorkflow('rebuild-runner.yml')['jobs']['rebuild']['if'])->toBe("vars.LIFNA_HETZNER_DEPLOY == 'true'");
});
