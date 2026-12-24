<?php

declare(strict_types=1);

use App\Services\WorkerDiskCleaner;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->exports = storage_path('framework/testing/exports-' . Str::random(8));
    File::ensureDirectoryExists($this->exports . '/1');
    config()->set(['lifna.exports_path' => $this->exports, 'lifna.docker.enabled' => false]);
    $this->leftover = function (string $path, int $ageMinutes): string {
        file_put_contents($path, 'leftover');
        touch($path, now()->subMinutes($ageMinutes)->getTimestamp());

        return $path;
    };
});

afterEach(fn () => File::deleteDirectory($this->exports));

test('files left by a killed job are removed and ones still in use are kept', function (): void {
    $tmp = sys_get_temp_dir();
    $old = [
        ($this->leftover)($tmp . '/lifna-offsite-' . Str::random(8), 90),
        ($this->leftover)($tmp . '/lifna-restore-' . Str::random(8), 90),
        ($this->leftover)($this->exports . '/1/export-1-a.part', 90),
        ($this->leftover)($this->exports . '/1/export-1-b.encrypted', 90),
    ];
    $kept = [
        ($this->leftover)($tmp . '/lifna-restore-' . Str::random(8), 20),
        ($this->leftover)($this->exports . '/1/export-2-a.encrypted', 20),
        ($this->leftover)($this->exports . '/1/unrelated.txt', 90),
    ];

    app(WorkerDiskCleaner::class)->sweep();

    expect(array_filter($old, file_exists(...)))->toBe([])
        ->and(array_filter($kept, file_exists(...)))->toBe($kept);
    File::delete($kept);
});

test('finished exports kept on a host with local docker are left alone', function (): void {
    config()->set('lifna.docker.enabled', true);
    $finished = ($this->leftover)($this->exports . '/1/export-1-a.encrypted', 90);

    app(WorkerDiskCleaner::class)->sweep();

    expect(file_exists($finished))->toBeTrue();
});

test('a queue worker sweeps when it starts, then every ten minutes', function (): void {
    $sweepsAway = function (): bool {
        $path = ($this->leftover)($this->exports . '/1/export-1-a.part', 90);
        event(new Looping('redis', 'default'));

        return ! file_exists($path);
    };

    expect($sweepsAway())->toBeTrue()->and($sweepsAway())->toBeFalse();
    $this->travel(11)->minutes();
    expect($sweepsAway())->toBeTrue();
});
