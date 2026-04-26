<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ActionController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminSiteController;
use App\Http\Controllers\Admin\AdminSupportController;
use App\Http\Controllers\Agency\AgencyDashboardController;
use App\Http\Controllers\Agency\AgencyMarkupController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\EnvironmentController;
use App\Http\Controllers\SecurityUpdateController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SupportTicketController;
use Illuminate\Support\Facades\Route;

// Marketing site
Route::get('/', fn () => view('marketing.welcome'))->name('welcome');
Route::get('/pricing', fn () => view('marketing.pricing'))->name('pricing');
Route::get('/privacy', fn () => view('marketing.privacy'))->name('privacy');
Route::get('/terms', fn () => view('marketing.terms'))->name('terms');
Route::get('/dpa', fn () => view('marketing.dpa'))->name('dpa');
Route::get('/subprocessors', fn () => view('marketing.subprocessors'))->name('subprocessors');

// Auth
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.post');
    Route::get('/register', [RegisterController::class, 'showForm'])->name('register');
    Route::post('/register', [RegisterController::class, 'register'])->name('register.post');
});

Route::post('/logout', [LoginController::class, 'logout'])->name('logout')->middleware('auth');

// Authenticated user routes
Route::middleware('auth')->group(function () {
    // Dashboard
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    // Account
    Route::get('/account', [AccountController::class, 'show'])->name('account.show');
    Route::post('/account/delete', [AccountController::class, 'requestDeletion'])->name('account.delete');

    // Sites
    Route::get('/sites', [SiteController::class, 'index'])->name('sites.index');
    Route::get('/sites/create', [SiteController::class, 'create'])->name('sites.create');
    Route::post('/sites', [SiteController::class, 'store'])->name('sites.store');
    Route::get('/sites/{slug}', [SiteController::class, 'show'])->name('sites.show');
    Route::post('/sites/{slug}/domain', [SiteController::class, 'addDomain'])->name('sites.domain');
    Route::delete('/sites/{slug}', [SiteController::class, 'destroy'])->name('sites.destroy');

    // Environments
    Route::post('/sites/{slug}/environments/develop', [EnvironmentController::class, 'createDevelop'])->name('environments.create-develop');
    Route::post('/sites/{slug}/environments/preview', [EnvironmentController::class, 'createPreview'])->name('environments.create-preview');
    Route::get('/sites/{slug}/environments/{envSlug}', [EnvironmentController::class, 'show'])->name('environments.show');
    Route::post('/sites/{slug}/environments/{envSlug}/sync', [EnvironmentController::class, 'sync'])->name('environments.sync');
    Route::post('/sites/{slug}/environments/{envSlug}/clear-cache', [EnvironmentController::class, 'clearCache'])->name('environments.clear-cache');
    Route::post('/sites/{slug}/environments/{envSlug}/run-cron', [EnvironmentController::class, 'runCron'])->name('environments.run-cron');
    Route::get('/sites/{slug}/environments/{envSlug}/drupal-logs', [EnvironmentController::class, 'drupalLogs'])->name('environments.drupal-logs');
    Route::get('/sites/{slug}/environments/{envSlug}/env-vars', [EnvironmentController::class, 'envVars'])->name('environments.env-vars');
    Route::post('/sites/{slug}/environments/{envSlug}/env-vars', [EnvironmentController::class, 'setEnvVar'])->name('environments.set-env-var');
    Route::get('/sites/{slug}/environments/{envSlug}/env-vars/{key}/reveal', [EnvironmentController::class, 'revealEnvVar'])->name('environments.reveal-env-var');
    Route::delete('/sites/{slug}/environments/{envSlug}/env-vars/{key}', [EnvironmentController::class, 'deleteEnvVar'])->name('environments.delete-env-var');
    Route::delete('/sites/{slug}/environments/{envSlug}', [EnvironmentController::class, 'destroy'])->name('environments.destroy');

    // Deployments
    Route::get('/sites/{slug}/deployments', [DeploymentController::class, 'index'])->name('deployments.index');
    Route::get('/sites/{slug}/deployments/{deployment}', [DeploymentController::class, 'show'])->name('deployments.show');
    Route::get('/sites/{slug}/actions/{action}', [ActionController::class, 'show'])->name('actions.show');
    Route::get('/sites/{slug}/actions/{action}/json', [ActionController::class, 'showJson'])->name('actions.json');
    Route::post('/sites/{slug}/actions/{action}/cancel', [ActionController::class, 'cancel'])->name('actions.cancel');
    Route::post('/sites/{slug}/actions/{action}/retry', [ActionController::class, 'retry'])->name('actions.retry');
    Route::post('/sites/{slug}/environments/{envSlug}/deploy', [DeploymentController::class, 'deploy'])->name('deployments.deploy');

    // Backups
    Route::get('/sites/{slug}/environments/{envSlug}/backups', [BackupController::class, 'index'])->name('backups.index');
    Route::post('/sites/{slug}/environments/{envSlug}/backups', [BackupController::class, 'store'])->name('backups.store');
    Route::post('/sites/{slug}/backups/{backup}/restore', [BackupController::class, 'restore'])->name('backups.restore');
    Route::get('/sites/{slug}/backups/{backup}/download/{kind}', [BackupController::class, 'download'])->name('backups.download');

    // Security updates
    Route::get('/sites/{slug}/security-updates', [SecurityUpdateController::class, 'index'])->name('security-updates.index');
    Route::get('/sites/{slug}/security-updates/{run}', [SecurityUpdateController::class, 'show'])->name('security-updates.show');
    Route::post('/sites/{slug}/security-updates/{run}/approve', [SecurityUpdateController::class, 'approve'])->name('security-updates.approve');
    Route::post('/sites/{slug}/security-updates/{run}/reject', [SecurityUpdateController::class, 'reject'])->name('security-updates.reject');

    // Data exports (DDEV/local dev support)
    Route::get('/sites/{slug}/export', [DataExportController::class, 'create'])->name('exports.create');
    Route::post('/sites/{slug}/export', [DataExportController::class, 'store'])->name('exports.store');
    Route::get('/exports/{export}', [DataExportController::class, 'show'])->name('exports.show');
    Route::get('/exports/download/{token}', [DataExportController::class, 'download'])->name('exports.download');

    // Support tickets
    Route::get('/support', [SupportTicketController::class, 'index'])->name('support.index');
    Route::get('/support/create', [SupportTicketController::class, 'create'])->name('support.create');
    Route::post('/support', [SupportTicketController::class, 'store'])->name('support.store');
    Route::get('/support/{ticket}', [SupportTicketController::class, 'show'])->name('support.show');
    Route::post('/support/{ticket}/reply', [SupportTicketController::class, 'reply'])->name('support.reply');

    // Agency routes
    Route::middleware('agency')->prefix('agency')->name('agency.')->group(function () {
        Route::get('/dashboard', AgencyDashboardController::class)->name('dashboard');
        Route::post('/sites/{slug}/markup', [AgencyMarkupController::class, 'setMarkup'])->name('markup');
        Route::post('/discount/apply', [AgencyMarkupController::class, 'applyForDiscount'])->name('discount.apply');
    });

    // Admin routes
    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/dashboard', AdminDashboardController::class)->name('dashboard');
        Route::get('/sites', [AdminSiteController::class, 'index'])->name('sites');
        Route::get('/users', [AdminSiteController::class, 'users'])->name('users');
        Route::get('/agencies', [AdminSiteController::class, 'agencies'])->name('agencies');
        Route::get('/support', [AdminSupportController::class, 'index'])->name('support.index');
        Route::get('/support/{ticket}', [AdminSupportController::class, 'show'])->name('support.show');
        Route::post('/support/{ticket}/reply', [AdminSupportController::class, 'reply'])->name('support.reply');
        Route::get('/discount-applications', [AdminSupportController::class, 'discountApplications'])->name('discount-applications');
        Route::post('/discount-applications/{application}/review', [AdminSupportController::class, 'reviewDiscountApplication'])->name('discount-applications.review');
    });
});
