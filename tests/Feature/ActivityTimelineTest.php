<?php

use App\Models\Action;
use App\Services\ActivityTimeline;

function timelineAction(string $type, string $status = 'success'): Action
{
    return new Action(['type' => $type, 'status' => $status]);
}

test('consecutive successful cron runs collapse into one entry', function (): void {
    $entries = app(ActivityTimeline::class)->collapse([
        timelineAction('deploy'),
        timelineAction('cron'),
        timelineAction('cron'),
        timelineAction('cron'),
        timelineAction('code_push'),
        timelineAction('cron'),
    ], 6);

    expect($entries)->toHaveCount(4)
        ->and($entries->pluck('action.type')->all())->toBe(['deploy', 'cron', 'code_push', 'cron'])
        ->and($entries[1]['runs'])->toHaveCount(3);
});

test('failed cron runs and non-cron repeats stay separate', function (): void {
    $entries = app(ActivityTimeline::class)->collapse([
        timelineAction('cron'),
        timelineAction('cron', 'failed'),
        timelineAction('cron'),
        timelineAction('deploy'),
        timelineAction('deploy'),
    ], 10);

    expect($entries)->toHaveCount(5);
});

test('collapse stops at the entry limit but still folds trailing repeats', function (): void {
    $entries = app(ActivityTimeline::class)->collapse([
        timelineAction('deploy'),
        timelineAction('cron'),
        timelineAction('cron'),
        timelineAction('sync'),
    ], 2);

    expect($entries)->toHaveCount(2)
        ->and($entries[1]['runs'])->toHaveCount(2);
});
