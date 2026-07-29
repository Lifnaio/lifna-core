<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CdnPurgeController;
use App\Http\Controllers\Api\DdevEnvironmentController;
use App\Http\Controllers\Webhooks\GitHubWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('github/webhook', [GitHubWebhookController::class, 'handle'])
    ->middleware('github.webhook')
    ->name('api.github.webhook');

Route::post('lifna/v1/sites/{site}/cdn/purge', [CdnPurgeController::class, 'store'])
    ->middleware('throttle:60,1')
    ->name('api.lifna.cdn.purge');

Route::prefix('ddev/v1/sites/{siteSlug}/environments/{envSlug}')
    ->name('api.ddev.environments.')
    ->group(function (): void {
        Route::get('/', [DdevEnvironmentController::class, 'status'])->name('status');
        Route::get('/pull/database', [DdevEnvironmentController::class, 'pullDatabase'])->name('pull-database');
        Route::get('/pull/files', [DdevEnvironmentController::class, 'pullFiles'])->name('pull-files');
        Route::post('/push/database', [DdevEnvironmentController::class, 'pushDatabase'])->name('push-database');
        Route::post('/push/database/chunk', [DdevEnvironmentController::class, 'pushDatabaseChunk'])->name('push-database-chunk');
        Route::post('/push/database/complete', [DdevEnvironmentController::class, 'completeDatabasePush'])->name('push-database-complete');
        Route::post('/push/files', [DdevEnvironmentController::class, 'pushFiles'])->name('push-files');
        Route::post('/push/files/chunk', [DdevEnvironmentController::class, 'pushFilesChunk'])->name('push-files-chunk');
        Route::post('/push/files/complete', [DdevEnvironmentController::class, 'completeFilesPush'])->name('push-files-complete');
        Route::post('/spinup', [DdevEnvironmentController::class, 'spinup'])->name('spinup');
        Route::post('/pause', [DdevEnvironmentController::class, 'pause'])->name('pause');
    });
