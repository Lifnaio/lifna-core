<?php

use App\Models\Environment;
use App\Models\Site;

test('preview env stores its source environment', function () {
    $site = Site::factory()->create();
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $preview = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'preview',
        'slug' => 'feature-x',
        'source_environment_id' => $main->id,
    ]);

    expect($preview->source->id)->toBe($main->id)
        ->and($main->children->pluck('id'))->toContain($preview->id);
});

test('environment without source has no parent', function () {
    $env = Environment::factory()->create(['source_environment_id' => null]);
    expect($env->source)->toBeNull();
});
