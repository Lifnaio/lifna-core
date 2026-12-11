<?php

use Illuminate\Support\Facades\Artisan;

function maintenanceDeployWorkflow(): string
{
    return (string) file_get_contents(base_path('.github/workflows/deploy-production.yml'));
}

test('production deploy serves the updating page between the code reset and the cache rebuild', function (): void {
    $workflow = maintenanceDeployWorkflow();

    $down = strpos($workflow, 'php artisan down --render=errors::503 --retry=15 --refresh=15');
    $reset = strpos($workflow, 'git reset --hard "$DEPLOY_TARGET_SHA"');
    $migrate = strpos($workflow, 'php artisan migrate --force');
    $up = strpos($workflow, "echo \"==> Leaving maintenance mode\"\n            php artisan up");
    $routeCache = strrpos($workflow, 'php artisan route:cache');
    $smoke = strrpos($workflow, "smoke_check\n");

    expect($down)->toBeInt()
        ->and($up)->toBeInt()
        ->and($down)->toBeLessThan($reset)
        ->and($reset)->toBeLessThan($migrate)
        ->and($routeCache)->toBeLessThan($up)
        ->and($up)->toBeLessThan($smoke);
});

test('production deploy builds the Drupal runner before entering maintenance mode', function (): void {
    $workflow = maintenanceDeployWorkflow();

    expect($workflow)->toContain('git archive "$DEPLOY_TARGET_SHA" docker/drupal-runner')
        ->and(strpos($workflow, '"$RUNNER_BUILD_DIR/docker/drupal-runner/build.sh"'))
        ->toBeLessThan(strpos($workflow, 'php artisan down'))
        ->and(substr_count($workflow, 'build.sh'))->toBe(2);
});

test('a failed production deploy brings the app back out of maintenance mode', function (): void {
    $workflow = maintenanceDeployWorkflow();
    $trap = substr($workflow, strpos($workflow, 'rollback_to_current_sha() {'), 1200);

    expect(substr_count($trap, 'php artisan up'))->toBe(2);
});

test('maintenance mode renders the branded updating page', function (): void {
    Artisan::call('down', ['--render' => 'errors::503', '--retry' => 15, '--refresh' => 15]);

    try {
        $this->get('/login')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '15')
            ->assertHeader('Refresh', '15')
            ->assertSee("We're shipping an update", false)
            ->assertSee('src="data:image/png;base64,' . base64_encode((string) file_get_contents(public_path('images/lifna-icon-512.png'))), false)
            ->assertDontSee('cdn.tailwindcss.com', false);
    } finally {
        Artisan::call('up');
    }
});
