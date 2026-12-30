<?php

use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

function releaseWorkflow(string $file): array
{
    return Yaml::parseFile(base_path(".github/workflows/{$file}"));
}

/** Runs a named step of the deploy checks the way GitHub does, and returns its exit code. */
function runReleaseStep(string $name, array $env): int
{
    $step = collect(releaseWorkflow('deploy.yml')['jobs']['check']['steps'])->firstWhere('name', $name);

    return Process::env($env)->run(['bash', '-e', '-c', $step['run']])->exitCode();
}

test('only a published release or a hand-started run deploys', function (): void {
    expect(file_get_contents(base_path('.github/workflows/deploy.yml')))
        ->toContain("on:\n  release:\n    types: [published]\n  workflow_dispatch:\n\n");
});

test('the deploy waits for the release checks and the production environment', function (): void {
    $jobs = releaseWorkflow('deploy.yml')['jobs'];

    expect($jobs['deploy']['needs'])->toBe('check')
        ->and($jobs['deploy']['environment']['name'])->toBe('production')
        ->and($jobs['check']['if'])->toBe("github.repository == 'Lifnaio/lifna-core' && !github.event.release.prerelease");
});

test('only the deploy job reads the deploy hook, and no workflow deploys over SSH', function (): void {
    $everywhere = implode("\n", array_map(file_get_contents(...), glob(base_path('.github/workflows/*.yml'))));

    expect(substr_count($everywhere, 'secrets.LARAVEL_CLOUD_DEPLOY_HOOK'))->toBe(1)
        ->and(json_encode(releaseWorkflow('deploy.yml')['jobs']['deploy']))->toContain('secrets.LARAVEL_CLOUD_DEPLOY_HOOK')
        ->and($everywhere)->not->toContain('PRODUCTION_SSH');
});

test('only a release manager can start a deploy', function (string $actor, string $triggeringActor, int $exitCode): void {
    expect(runReleaseStep('Only release managers deploy', ['ACTOR' => $actor, 'TRIGGERING_ACTOR' => $triggeringActor]))->toBe($exitCode);
})->with([
    'the first release manager' => ['c-archer', 'c-archer', 0],
    'the second release manager' => ['chris-archer-whisky', 'chris-archer-whisky', 0],
    'one re-running the other\'s run' => ['chris-archer-whisky', 'c-archer', 0],
    'someone else' => ['mallory', 'mallory', 1],
    'someone else re-running their run' => ['c-archer', 'mallory', 1],
    'a similar name' => ['c-archer-2', 'c-archer-2', 1],
    'nobody' => ['', '', 1],
]);

test('only version tags can be deployed', function (string $ref, int $exitCode): void {
    expect(runReleaseStep('Only version tags are deployed', ['REF' => $ref]))->toBe($exitCode);
})->with([
    ['refs/tags/v1.2.3', 0],
    ['refs/heads/main', 1],
    ['refs/heads/v1.2.3', 1],
    ['refs/tags/v1.2', 1],
    ['refs/tags/v1.2.3-beta', 1],
]);

test('the checks the main branch rule requires are jobs CI always runs', function (): void {
    $rules = collect(json_decode((string) file_get_contents(base_path('.github/rulesets/main.json')), true)['rules']);
    $required = array_column($rules->firstWhere('type', 'required_status_checks')['parameters']['required_status_checks'], 'context');
    $jobs = releaseWorkflow('ci.yml')['jobs'];

    expect(array_column($jobs, 'name'))->toContain(...$required)
        ->and($jobs['test']['if'])->toBe('always()')
        ->and($jobs['test']['needs'])->toBe(['standards', 'tests']);
});

test('every test file runs in exactly one part of the suite', function (): void {
    $parts = releaseWorkflow('ci.yml')['jobs']['tests']['strategy']['matrix']['part'];
    $files = [];
    foreach ($parts as $part) {
        $output = Process::run([base_path('scripts/ci/test-files.sh'), (string) $part, (string) count($parts)])->throw()->output();
        array_push($files, ...explode("\n", trim($output)));
    }

    expect($files)->toHaveCount(count(array_unique($files)))
        ->toContain('tests/Feature/ReleaseWorkflowTest.php', 'tests/Unit/SmokeTest.php');
});
