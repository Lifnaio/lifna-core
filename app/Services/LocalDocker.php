<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\LocalDockerDisabledException;

/**
 * Every local `docker` call takes its binary from here, so an instance with no Docker
 * daemon (Laravel Cloud) fails with one clear error instead of a missing-binary crash.
 */
class LocalDocker
{
    public static function enabled(): bool
    {
        return (bool) config('lifna.docker.enabled', true);
    }

    public static function binary(): string
    {
        if (! self::enabled()) {
            throw new LocalDockerDisabledException;
        }

        return config()->string('lifna.docker.binary');
    }
}
