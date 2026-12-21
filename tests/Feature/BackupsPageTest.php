<?php

declare(strict_types=1);

use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Carbon;

function backupsPageSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'backups-page']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'name' => 'Production', 'type' => 'production']);

    return [$user, $site, $env];
}

afterEach(fn () => Carbon::setTestNow());

test('the next nightly backup names its time zone', function (): void {
    config(['lifna.docker.enabled' => true, 'app.timezone' => 'UTC']);
    Carbon::setTestNow(Carbon::parse('2026-12-21 22:00', 'UTC'));
    [$user, $site, $env] = backupsPageSite();

    $this->actingAs($user)
        ->get(route('sites.backups', [$site->slug, 'env' => $env->slug]))
        ->assertOk()
        ->assertSee('Tomorrow, 02:00 UTC');
});

test('the next nightly backup is not promised where nothing schedules it', function (): void {
    config(['lifna.docker.enabled' => false, 'lifna.pod.enabled' => false]);
    [$user, $site, $env] = backupsPageSite();

    $this->actingAs($user)
        ->get(route('sites.backups', [$site->slug, 'env' => $env->slug]))
        ->assertOk()
        ->assertSee('On demand')
        ->assertDontSee('Tonight, ')
        ->assertDontSee('Tomorrow, ');
});

test('a failed newest backup is called out with the age of the last restore point', function (): void {
    config(['lifna.docker.enabled' => true]);
    [$user, $site, $env] = backupsPageSite();
    $good = Backup::create(['site_id' => $site->id, 'environment_id' => $env->id, 'status' => 'complete', 'storage_disk' => 'local', 'type' => 'automated']);
    $good->forceFill(['created_at' => now()->subDays(3)])->save();
    Backup::create(['site_id' => $site->id, 'environment_id' => $env->id, 'status' => 'failed', 'storage_disk' => 'local', 'type' => 'automated']);

    $this->actingAs($user)
        ->get(route('sites.backups', [$site->slug, 'env' => $env->slug]))
        ->assertOk()
        ->assertSee('data-backup-latest-failed', false)
        ->assertSee('The last backup failed')
        ->assertSee('The newest restore point is from ' . $good->created_at->format('j F'));
});

test('a successful newest backup shows no failure note', function (): void {
    config(['lifna.docker.enabled' => true]);
    [$user, $site, $env] = backupsPageSite();
    Backup::create(['site_id' => $site->id, 'environment_id' => $env->id, 'status' => 'complete', 'storage_disk' => 'local', 'type' => 'automated']);

    $this->actingAs($user)
        ->get(route('sites.backups', [$site->slug, 'env' => $env->slug]))
        ->assertOk()
        ->assertDontSee('data-backup-latest-failed', false);
});

test('the backups page names the object storage that holds off-server copies', function (): void {
    config([
        'lifna.backup_offsite.disk' => 'offsite-test',
        'filesystems.disks.offsite-test' => ['driver' => 's3', 'endpoint' => 'https://fsn1.your-objectstorage.com', 'bucket' => 'b'],
    ]);
    [$user, $site, $env] = backupsPageSite();

    $this->actingAs($user)
        ->get(route('sites.backups', [$site->slug, 'env' => $env->slug]))
        ->assertOk()
        ->assertSee('data-backup-storage="hetzner"', false)
        ->assertSee('Hetzner Object Storage');
});

test('the backups page names no storage provider when none is configured', function (): void {
    config(['lifna.backup_offsite.disk' => null]);
    [$user, $site, $env] = backupsPageSite();

    $this->actingAs($user)
        ->get(route('sites.backups', [$site->slug, 'env' => $env->slug]))
        ->assertOk()
        ->assertDontSee('data-backup-storage', false);
});
