<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

function uptimeMigrations(): array
{
    return [
        require database_path('migrations/2026_12_19_080000_add_uptime_status_to_environments.php'),
        require database_path('migrations/2026_12_21_105900_add_uptime_monitored_since_to_environments.php'),
    ];
}

function dropUptimeColumns(): void
{
    [$status, $monitoredSince] = uptimeMigrations();
    $monitoredSince->down();
    $status->down();
}

$expected = ['uptime_status', 'uptime_failures', 'uptime_status_changed_at', 'uptime_checked_at', 'uptime_monitored_since'];

test('the uptime migrations finish on a database that ran the first, renamed version', function () use ($expected): void {
    dropUptimeColumns();
    Schema::table('environments', function (Blueprint $table): void {
        $table->string('uptime_monitor_id')->nullable();
        $table->string('uptime_monitor_url')->nullable();
        $table->string('uptime_status', 20)->nullable();
        $table->timestamp('uptime_status_changed_at')->nullable();
        $table->timestamp('uptime_checked_at')->nullable();
    });

    foreach (uptimeMigrations() as $migration) {
        $migration->up();
    }

    expect(Schema::hasColumns('environments', $expected))->toBeTrue();
    expect(Schema::hasColumns('environments', ['uptime_monitor_id', 'uptime_monitor_url']))->toBeTrue();
});

test('the uptime migrations add monitored-since to a database that ran the version without it', function () use ($expected): void {
    dropUptimeColumns();
    Schema::table('environments', function (Blueprint $table): void {
        $table->string('uptime_status', 20)->nullable();
        $table->unsignedTinyInteger('uptime_failures')->default(0);
        $table->timestamp('uptime_status_changed_at')->nullable();
        $table->timestamp('uptime_checked_at')->nullable();
    });

    foreach (uptimeMigrations() as $migration) {
        $migration->up();
    }

    expect(Schema::hasColumns('environments', $expected))->toBeTrue();
});

test('the uptime migrations can run twice and roll back cleanly', function () use ($expected): void {
    foreach ([...uptimeMigrations(), ...uptimeMigrations()] as $migration) {
        $migration->up();
    }
    expect(Schema::hasColumns('environments', $expected))->toBeTrue();

    dropUptimeColumns();
    foreach ($expected as $column) {
        expect(Schema::hasColumn('environments', $column))->toBeFalse();
    }
});
