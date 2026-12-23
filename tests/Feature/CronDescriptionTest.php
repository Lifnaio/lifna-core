<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Site;
use App\Services\CronDescription;
use App\Services\LifnaManagedCron;

test('cron expressions are described in plain words', function (string $expression, string $words): void {
    expect(CronDescription::describe($expression))->toBe($words);
})->with([
    ['*/15 * * * *', 'Every 15 minutes'],
    ['0 * * * *', 'Every hour, on the hour'],
    ['30 * * * *', 'Every hour at :30'],
    ['0 2 * * *', 'Every day at 02:00'],
    ['15 3 * * 1', 'Every Monday at 03:15'],
    ['0 4 1 * *', 'On day 1 of each month at 04:00'],
    ['15 3 * * 1-5', '15 3 * * 1-5'],
]);

test('the next runs carry a date when they are not today and follow the time zone given', function (): void {
    $this->travelTo(Carbon\Carbon::parse('2026-07-01 12:00', 'UTC'));

    expect(CronDescription::nextRuns('0 3 * * *', 2))->toBe(['2 Jul 03:00', '3 Jul 03:00'])
        ->and(CronDescription::nextRuns('0 14 * * *', 1, 'Europe/London'))->toBe(['14:00']);
});

test('the next runs of an expression are listed and invalid ones give none', function (): void {
    $this->travelTo(now()->setDate(2026, 12, 21)->setTime(10, 5));

    expect(CronDescription::nextRuns('*/15 * * * *'))->toBe(['10:15', '10:30', '10:45'])
        ->and(CronDescription::nextRuns('not a cron'))->toBe([]);
});

test('Lifna runs Drupal cron on production until the site schedules its own', function (): void {
    config(['lifna.docker.enabled' => true]);
    $site = Site::factory()->create();
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    $test = Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop']);
    $cron = app(LifnaManagedCron::class);

    expect($cron->covers($production))->toBeTrue()
        ->and($cron->covers($test))->toBeFalse();

    Action::create(['site_id' => $site->id, 'environment_id' => $production->id, 'type' => 'cron', 'status' => 'success', 'message' => 'Cron ran.']);
    expect($cron->lastRun($production)?->status)->toBe('success');

    EnvironmentWorker::factory()->for($production)->schedule('0 * * * *', 'drush cron')->create();

    expect($cron->covers($production->fresh()))->toBeFalse()
        ->and($cron->replacedByOwnJob($production->fresh()))->toBeTrue();
});
