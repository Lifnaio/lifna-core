<?php

declare(strict_types=1);

test('workspace plans are Starter, Team and Agency with prices still to confirm', function () {
    $plans = config('lifna.plans');

    expect($plans['prices_confirmed'])->toBeFalse()
        ->and(array_keys($plans['tiers']))->toBe(['starter', 'team', 'agency'])
        ->and(array_column($plans['tiers'], 'production_sites'))->toBe([1, 5, 20]);
});
