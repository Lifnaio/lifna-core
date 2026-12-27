<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CdnPurgeController;
use App\Http\Controllers\Api\Cli\CliAuthController;
use App\Http\Controllers\Api\Cli\CliSiteController;
use App\Http\Controllers\Api\DdevEnvironmentController;
use App\Http\Controllers\Api\DdevTransferController;
use App\Http\Controllers\Api\ErrorIngestController;
use App\Http\Controllers\Api\PerformanceIngestController;
use App\Http\Controllers\Api\Pilot\PreviewController as PilotPreviewController;
use App\Http\Controllers\Api\Pilot\SiteDataController as PilotSiteDataController;
use App\Http\Controllers\Api\Pod\PodController;
use App\Http\Controllers\Api\Pod\PodJobController;
use App\Http\Controllers\Mcp\McpController;
use App\Http\Controllers\Mcp\McpOAuthController;
use App\Http\Controllers\Webhooks\GitHubWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('github/webhook', [GitHubWebhookController::class, 'handle'])
    ->middleware('github.webhook')
    ->name('api.github.webhook');

Route::post('lifna/v1/sites/{site}/cdn/purge', [CdnPurgeController::class, 'store'])
    ->middleware('throttle:60,1')
    ->name('api.lifna.cdn.purge');

// Called by the error reporter in tenant Drupal containers. Per-environment
// volume limits live in ErrorTrackingService, since tenants share an egress IP.
Route::post('lifna/v1/environments/{environment}/errors', [ErrorIngestController::class, 'store'])
    ->name('api.lifna.errors.store');

// Called by the performance recorder in tenant Drupal containers, about once a minute.
Route::post('lifna/v1/environments/{environment}/performance', [PerformanceIngestController::class, 'store'])
    ->name('api.lifna.performance.store');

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
        Route::post('/transfers', [DdevTransferController::class, 'store'])->middleware('throttle:20,1')->name('transfers.store');
        Route::get('/transfers/{ulid}', [DdevTransferController::class, 'show'])->name('transfers.show');
        Route::post('/transfers/{ulid}/complete', [DdevTransferController::class, 'complete'])->name('transfers.complete');
        Route::delete('/transfers/{ulid}', [DdevTransferController::class, 'destroy'])->name('transfers.destroy');
        Route::post('/spinup', [DdevEnvironmentController::class, 'spinup'])->name('spinup');
        Route::post('/pause', [DdevEnvironmentController::class, 'pause'])->name('pause');
    });

Route::prefix('cli/v1')->name('api.cli.')->group(function (): void {
    Route::get('version', [CliAuthController::class, 'version'])->name('version');
    Route::post('auth/device', [CliAuthController::class, 'device'])->middleware('throttle:10,1')->name('auth.device');
    Route::post('auth/token', [CliAuthController::class, 'token'])->middleware('throttle:40,1')->name('auth.token');

    Route::middleware(['cli.token', 'throttle:120,1'])->group(function (): void {
        Route::delete('auth/token', [CliAuthController::class, 'logout'])->name('auth.logout');
        Route::get('me', [CliAuthController::class, 'me'])->name('me');
        Route::get('sites', [CliSiteController::class, 'index'])->name('sites.index');
        Route::get('sites/{slug}', [CliSiteController::class, 'show'])->name('sites.show');
        Route::post('sites/{slug}/environments/{envSlug}/shell', [CliSiteController::class, 'shell'])->name('environments.shell');
    });
});

// Remote MCP server for AI assistants (OAuth 2.1 + PKCE, streamable HTTP).
Route::post('mcp', [McpController::class, 'handle'])->middleware(['mcp.grant', 'throttle:120,1'])->name('api.mcp');
Route::get('mcp', [McpController::class, 'stream'])->name('api.mcp.stream');
Route::post('oauth/register', [McpOAuthController::class, 'register'])->middleware('throttle:10,1')->name('mcp.oauth.register');
Route::post('oauth/token', [McpOAuthController::class, 'token'])->middleware('throttle:60,1')->name('mcp.oauth.token');

// Versioned REST API for Lifna Pilot on the same OAuth grants as MCP (docs/pilot-api.md).
Route::prefix('pilot/v1')->name('api.pilot.')->middleware(['mcp.grant', 'throttle:240,1'])->group(function (): void {
    Route::get('sites', [PilotSiteDataController::class, 'index'])->name('sites.index');
    Route::get('sites/{site}', [PilotSiteDataController::class, 'show'])->name('sites.show');
    Route::get('sites/{site}/environments/{environment}', [PilotSiteDataController::class, 'environment'])->name('environments.show');
    Route::get('sites/{site}/environments/{environment}/backups', [PilotSiteDataController::class, 'backups'])->name('environments.backups');
    Route::get('sites/{site}/environments/{environment}/drupal-logs', [PilotSiteDataController::class, 'drupalLogs'])->name('environments.drupal-logs');
    Route::get('sites/{site}/deployments', [PilotSiteDataController::class, 'deployments'])->name('deployments.index');
    Route::get('sites/{site}/deployments/{deployment}', [PilotSiteDataController::class, 'deployment'])->whereNumber('deployment')->name('deployments.show');
    Route::get('sites/{site}/security-findings', [PilotSiteDataController::class, 'securityFindings'])->name('security-findings.index');
    Route::get('sites/{site}/security-update-runs', [PilotSiteDataController::class, 'securityUpdateRuns'])->name('security-update-runs.index');
    Route::get('sites/{site}/environments/{environment}/performance', [PilotSiteDataController::class, 'performance'])->name('environments.performance');
    Route::get('sites/{site}/previews', [PilotPreviewController::class, 'index'])->name('previews.index');
    Route::get('previews/{preview}', [PilotPreviewController::class, 'show'])->name('previews.show');
    Route::post('previews/{preview}/start', [PilotPreviewController::class, 'start'])->name('previews.start');
});

Route::prefix('pod/v1')->name('api.pod.')->middleware('pod.enabled')->group(function (): void {
    Route::post('enrol', [PodController::class, 'enrol'])->middleware('throttle:pod-enrol')->name('enrol');
    Route::post('heartbeat', [PodController::class, 'heartbeat'])->middleware(['pod.signed', 'throttle:pod-heartbeat'])->name('heartbeat');
    Route::middleware(['pod.signed', 'throttle:pod-jobs'])->group(function (): void {
        Route::post('jobs/lease', [PodJobController::class, 'lease'])->name('jobs.lease');
        Route::post('jobs/{jobId}/events', [PodJobController::class, 'event'])->where('jobId', '[0-9A-HJKMNP-TV-Z]{26}')->name('jobs.events');
        Route::post('jobs/{jobId}/complete', [PodJobController::class, 'complete'])->where('jobId', '[0-9A-HJKMNP-TV-Z]{26}')->name('jobs.complete');
    });
});
