<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('moving billing exemption to sites makes exempt owners\' sites free and drops the user flag', function (): void {
    $migration = require database_path('migrations/2026_12_15_120000_move_billing_exemption_to_sites.php');
    $migration->down();

    $exemptOwner = User::factory()->create();
    DB::table('users')->where('id', $exemptOwner->id)->update(['billing_exempt' => true]);
    $standardOwner = User::factory()->create();

    $inherited = Site::factory()->for($exemptOwner)->create(['billing_status' => 'active', 'billing_started_at' => now()]);
    $standard = Site::factory()->for($standardOwner)->create(['billing_status' => 'active']);

    $migration->up();

    expect(Schema::hasColumn('users', 'billing_exempt'))->toBeFalse();
    expect($inherited->fresh()->billing_status)->toBe('exempt');
    expect($inherited->fresh()->billing_started_at)->toBeNull();
    expect($standard->fresh()->billing_status)->toBe('active');
});
