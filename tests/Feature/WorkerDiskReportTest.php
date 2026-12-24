<?php

declare(strict_types=1);

use App\Services\WorkerDiskReport;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->file = sys_get_temp_dir() . '/lifna-disk-report-' . Str::random(8);
});

afterEach(fn () => File::delete($this->file));

test('a worker logs its disk before each job and what a job left behind', function (): void {
    Log::spy();
    $report = app(WorkerDiskReport::class);
    $report->watch();

    $report->before('App\\Jobs\\ExampleJob');
    $handle = fopen($this->file, 'wb');
    ftruncate($handle, 30 * 1024 * 1024);
    fclose($handle);
    $report->after('App\\Jobs\\ExampleJob', 'finished');

    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Worker disk before job'
        && $context['job'] === 'App\\Jobs\\ExampleJob' && isset($context['temp_mb'], $context['storage_mb'], $context['free_mb']));
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Worker disk changed during job'
        && $context['outcome'] === 'finished' && $context['changed_mb']['temp'] >= 29);
});

test('a job that leaves the disk as it was adds no second line', function (): void {
    Log::spy();
    $report = app(WorkerDiskReport::class);
    $report->watch();

    $report->before('App\\Jobs\\ExampleJob');
    $report->after('App\\Jobs\\ExampleJob', 'finished');

    Log::shouldNotHaveReceived('warning');
});

test('jobs run outside a queue worker are not measured', function (): void {
    Log::spy();
    $report = app(WorkerDiskReport::class);

    $report->before('App\\Jobs\\ExampleJob');
    $report->after('App\\Jobs\\ExampleJob', 'finished');

    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('warning');
});
