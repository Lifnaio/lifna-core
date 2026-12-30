<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__ . '/Support/helpers.php';

uses(
    Tests\TestCase::class,
    RefreshDatabase::class,
)->in('Feature');
