<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs before the app is booted (by parent::setUp). Forces the env var that
     * decides which connection RefreshDatabase will migrate:fresh — protecting
     * the dev MySQL DB from being wiped if phpunit.xml's <env> ever fails to
     * override DDEV's web_environment.
     */
    #[\Override]
    protected function refreshApplication(): void
    {
        putenv('DB_CONNECTION=testing');
        $_ENV['DB_CONNECTION'] = 'testing';
        $_SERVER['DB_CONNECTION'] = 'testing';

        parent::refreshApplication();

        $defaultConnection = config('database.default');
        $defaultDb = config("database.connections.{$defaultConnection}.database");
        if ($defaultConnection !== 'testing' || $defaultDb !== ':memory:') {
            throw new \RuntimeException(
                "Refusing to run tests against connection '{$defaultConnection}' (db={$defaultDb}). "
                . 'Tests must use the in-memory `testing` SQLite connection. '
                . 'Check .env / DDEV web_environment / phpunit.xml do not override DB_CONNECTION.',
            );
        }
    }

    /** Switching user in a test is a new browser, not one browser whose password changed. */
    #[\Override]
    public function be(\Illuminate\Contracts\Auth\Authenticatable $user, $guard = null)
    {
        if ($this->app['auth']->id() !== $user->getAuthIdentifier()) {
            $this->startSession();
            $this->app['session']->forget('password_hash_web');
            $this->app['session']->save();
        }

        return parent::be($user, $guard);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Pages load CSS through @vite; tests shouldn't need `npm run build` first.
        $this->withoutVite();

        // Tests pin old agent releases freely; PodAgentUpgradeTest covers the minimum itself.
        config(['lifna.pod.agent_minimum_version' => null]);

        // Always use the in-memory mock provisioner in tests, regardless of the
        // developer's .env. Tests must never reach for Docker / external systems.
        $this->app->singleton(
            \App\Services\SiteProvisioningService::class,
            \App\Services\MockSiteProvisioningService::class,
        );
    }
}
