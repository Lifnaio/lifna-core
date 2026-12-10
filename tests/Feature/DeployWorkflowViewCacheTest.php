<?php

test('production deploy retries view caching instead of failing on a raced compiled view', function (): void {
    $workflow = file_get_contents(base_path('.github/workflows/deploy-production.yml'));

    expect($workflow)
        ->toContain('cache_views() {')
        ->toContain('php artisan view:clear && php artisan view:cache')
        ->and(substr_count($workflow, 'cache_views'))->toBe(3)
        ->and(substr_count($workflow, 'php artisan view:cache'))->toBe(1);
});
