<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Always use the in-memory mock provisioner in tests, regardless of the
        // developer's .env. Tests must never reach for Docker / external systems.
        $this->app->singleton(
            \App\Services\SiteProvisioningService::class,
            \App\Services\MockSiteProvisioningService::class,
        );
    }
}
