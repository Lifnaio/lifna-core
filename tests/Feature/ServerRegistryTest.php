<?php

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Services\ExecutionTargetResolver;
use App\Services\SiteProvisioningService;

test('the local server is created once and reused', function () {
    $first = Server::local();
    $second = Server::local();

    expect($first->id)->toBe($second->id)
        ->and($first->isLocal())->toBeTrue()
        ->and($first->status)->toBe('active')
        ->and(Server::count())->toBe(1);
});

test('environments without a server resolve to the local server', function () {
    $env = Environment::factory()->for(Site::factory())->create();

    $server = app(ExecutionTargetResolver::class)->serverFor($env);

    expect($env->server_id)->toBeNull()
        ->and($server->slug)->toBe(Server::LOCAL_SLUG);
});

test('local environments keep using the configured provisioner', function () {
    $env = Environment::factory()->for(Site::factory())->create();

    $provisioner = app(ExecutionTargetResolver::class)->for($env);

    expect($provisioner)->toBeInstanceOf(SiteProvisioningService::class)
        ->and($provisioner)->toBeInstanceOf(get_class(app(SiteProvisioningService::class)));
});

test('an environment explicitly on the local server uses the provisioner', function () {
    $env = Environment::factory()->for(Site::factory())->create(['server_id' => Server::local()->id]);

    expect(app(ExecutionTargetResolver::class)->for($env->fresh()))->toBeInstanceOf(SiteProvisioningService::class);
});

test('pod servers refuse execution instead of falling back to local docker', function () {
    $pod = Server::factory()->create();
    $env = Environment::factory()->for(Site::factory())->create(['server_id' => $pod->id]);

    app(ExecutionTargetResolver::class)->for($env->fresh());
})->throws(ServerExecutionUnavailableException::class, 'remote execution is not available yet');

test('revoked servers refuse execution', function () {
    $server = Server::factory()->local()->revoked()->create();
    $env = Environment::factory()->for(Site::factory())->create(['server_id' => $server->id]);

    app(ExecutionTargetResolver::class)->for($env->fresh());
})->throws(ServerExecutionUnavailableException::class, 'revoked');
