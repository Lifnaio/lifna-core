<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ActionController;
use App\Http\Controllers\Admin\AdminBillingDealController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminEnvironmentMoveController;
use App\Http\Controllers\Admin\AdminFeatureRequestController;
use App\Http\Controllers\Admin\AdminInterestRegistrationController;
use App\Http\Controllers\Admin\AdminOlderPlanController;
use App\Http\Controllers\Admin\AdminQueueController;
use App\Http\Controllers\Admin\AdminRevenueController;
use App\Http\Controllers\Admin\AdminServerController;
use App\Http\Controllers\Admin\AdminSiteController;
use App\Http\Controllers\Admin\AdminSupportController;
use App\Http\Controllers\Admin\AdminTeamController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AdminWorkspaceController;
use App\Http\Controllers\Agency\AgencyDashboardController;
use App\Http\Controllers\Agency\AgencyMarkupController;
use App\Http\Controllers\Agency\AgencyTeamController;
use App\Http\Controllers\Agency\ClientTaskController;
use App\Http\Controllers\Agency\ClientTaskSuggestionController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\ClientTaskApprovalController;
use App\Http\Controllers\CompromisedPasswordController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardOverviewController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\DataUploadWindowController;
use App\Http\Controllers\Demo\DemoPaymentController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\EnvironmentController;
use App\Http\Controllers\EnvironmentPerformanceController;
use App\Http\Controllers\EnvironmentWorkerController;
use App\Http\Controllers\ErrorIssueController;
use App\Http\Controllers\GitHubController;
use App\Http\Controllers\HelpArticleController;
use App\Http\Controllers\InterestRegistrationController;
use App\Http\Controllers\LocalAccessTokenController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SecurityUpdateController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\ServerSizeScheduleController;
use App\Http\Controllers\ServerTransferController;
use App\Http\Controllers\SiteCdnController;
use App\Http\Controllers\SiteClientTaskController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SiteEmailController;
use App\Http\Controllers\SiteIntegrationController;
use App\Http\Controllers\SiteRepositoryController;
use App\Http\Controllers\SiteResourcePresetController;
use App\Http\Controllers\SiteStagingServerController;
use App\Http\Controllers\SupportAccessController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\Teams;
use App\Http\Controllers\TermsController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\WhatsNewController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Controllers\Workspaces;
use App\Services\MarketingPages;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

// Marketing site — signed-in people go straight to their sites
Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('sites.index');
    }

    return view('marketing.welcome');
})->name('welcome');
// Browsers fetch these two without a session, and the worker has to come from the root to control every page.
Route::withoutMiddleware('web')->group(function (): void {
    Route::get('/manifest.webmanifest', [App\Http\Controllers\InstalledAppController::class, 'manifest'])->name('app.manifest');
    Route::get('/service-worker.js', [App\Http\Controllers\InstalledAppController::class, 'serviceWorker'])->name('app.service-worker');
});
Route::get('/pricing', fn (): View => view('marketing.pricing'))->name('pricing');
Route::get('/migrate', fn (): View => view('marketing.migrate'))->name('migrate');
Route::get('/how-it-works', fn (): View => view('marketing.how-it-works'))->name('marketing.how-it-works');
Route::get('/drupal-cms-hosting', fn (): View => view('marketing.drupal-cms'))->name('marketing.drupal-cms');
Route::get('/drupal-cloud-hosting', fn (): View => view('marketing.cloud'))->name('marketing.cloud');
Route::get('/affordable-drupal-hosting', fn (): View => view('marketing.affordable'))->name('marketing.affordable');
Route::get('/drupal-hosting-for-agencies', fn (): View => view('marketing.agencies'))->name('marketing.agencies');
Route::get('/drupal-commerce-hosting', fn (): View => view('marketing.commerce'))->name('marketing.commerce');
Route::get('/drupal-hosting-for-freelancers', fn (): View => view('marketing.freelancers'))->name('marketing.freelancers');
// Temporary, because the page can come back if customers may connect their own servers again.
Route::redirect('/bring-your-own-server', '/drupal-hosting-providers');
Route::permanentRedirect('/drupal-hosting-for-developers', '/drupal-hosting-for-freelancers');
Route::permanentRedirect('/drupal-hosting', '/');
// The public plan facts for other Lifna sites. No session, and no price until prices are published.
Route::withoutMiddleware('web')->get('/plans.json', fn (App\Services\Billing\PlanCatalogue $plans) => response()
    ->json($plans->publicFeed())->setPublic()->setMaxAge(300)->header('Access-Control-Allow-Origin', '*'))->name('plans.feed');
Route::get('/drupal-hosting-providers', fn (): View => view('marketing.providers'))->name('marketing.providers');
Route::get('/self-hosted-drupal', fn (): View => view('marketing.self-hosted'))->name('marketing.self-hosted');
Route::get('/drupal-preview-environments', fn (): View => view('marketing.previews'))->name('marketing.previews');
Route::get('/drupal-security-updates', fn (): View => view('marketing.security'))->name('marketing.security');
Route::get('/privacy', fn (): View => view('marketing.privacy'))->name('privacy');
Route::get('/terms', fn (): View => view('marketing.terms'))->name('terms');
Route::get('/what-we-do-and-what-you-do', fn (): View => view('marketing.responsibilities'))->name('marketing.responsibilities');
Route::get('/dpa', fn (): View => view('marketing.dpa'))->name('dpa');
Route::get('/cookies', fn (): View => view('marketing.cookies'))->name('cookies');
Route::get('/subprocessors', fn (): View => view('marketing.subprocessors'))->name('subprocessors');
Route::get('/what-lifna-can-access', fn (): View => view('marketing.access'))->name('access');
Route::get('/docs', fn (): View => view('marketing.docs.index'))->name('docs.index');
Route::get('/docs/php', fn (): View => view('marketing.docs.php'))->name('docs.php');
Route::get('/docs/setting-up-a-site', fn (): View => view('marketing.docs.setting-up-a-site'))->name('docs.setting-up-a-site');
Route::get('/docs/guides', [HelpArticleController::class, 'index'])->name('docs.guides.index');
Route::get('/docs/guides/{article}', [HelpArticleController::class, 'show'])->where('article', '[a-z0-9-]+')->name('docs.guides.show');
// The guides used to need a sign-in. Above the support routes, which would read "help" as a ticket.
Route::permanentRedirect('/support/help', '/docs/guides');
Route::permanentRedirect('/support/help/{article}', '/docs/guides/{article}')->where('article', '[a-z0-9-]+');
Route::get('/.well-known/security.txt', function (): Response {
    $email = config('lifna.legal.security_email');

    return response(implode("\n", [
        "Contact: mailto:{$email}",
        'Policy: ' . route('security.txt'),
        'Preferred-Languages: en',
        'Canonical: ' . url('/.well-known/security.txt'),
        'Expires: ' . now()->addMonths(6)->toRfc7231String(),
        '',
    ]), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
})->name('security.txt');
Route::get('/robots.txt', function (MarketingPages $pages): Response {
    $lines = $pages->isCanonicalHost(request()->getHost())
        ? ['User-agent: *', 'Disallow: /api/', 'Disallow: /webhooks/', '', 'Sitemap: ' . $pages->canonical('sitemap.xml')]
        : ['User-agent: *', 'Disallow: /'];

    return response(implode("\n", $lines) . "\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
})->name('robots');
// Trimmed because an XML declaration after any whitespace makes the whole sitemap invalid.
Route::get('/sitemap.xml', fn (MarketingPages $pages): Response => response(
    trim(view('marketing.sitemap', ['urls' => $pages->sitemapUrls()])->render()),
    200,
    ['Content-Type' => 'application/xml; charset=UTF-8'],
))->name('sitemap');
Route::get('/interest', [InterestRegistrationController::class, 'create'])->name('interest.create');
Route::post('/interest', [InterestRegistrationController::class, 'store'])->middleware('throttle:10,1')->name('interest.store');
Route::get('/interest/thanks', [InterestRegistrationController::class, 'thanks'])->name('interest.thanks');

// Auth
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'showForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:5,1')->name('login.post');
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])->middleware('throttle:6,1')->name('password.store');
    Route::get('/register', [RegisterController::class, 'showForm'])->name('register');
    Route::post('/register', [RegisterController::class, 'register'])->middleware('throttle:5,1')->name('register.post');
    Route::get('/register/sent', [RegisterController::class, 'sent'])->name('register.sent');
    Route::get('/two-factor-challenge', [TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
    Route::post('/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])->middleware(['throttle:5,1', 'throttle:two-factor'])->name('two-factor.challenge.store');
    Route::get('/register/complete', [RegisterController::class, 'showComplete'])->middleware('signed')->name('register.complete');
    Route::post('/register/complete', [RegisterController::class, 'complete'])->middleware(['signed', 'throttle:6,1'])->name('register.complete.store');
});

Route::get('/github/connect', [GitHubController::class, 'redirect'])->middleware(['password.safe', 'two_factor', 'throttle:10,1'])->name('github.connect');
Route::get('/github/callback', [GitHubController::class, 'callback'])->middleware(['password.safe', 'two_factor', 'throttle:10,1'])->name('github.callback');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout')->middleware('auth');

// OAuth discovery for the MCP server. Clients probe both the bare and the path-suffixed form.
Route::get('/.well-known/oauth-protected-resource', [App\Http\Controllers\Mcp\McpOAuthController::class, 'protectedResource'])->name('mcp.oauth.protected-resource');
Route::get('/.well-known/oauth-protected-resource/api/mcp', [App\Http\Controllers\Mcp\McpOAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-authorization-server', [App\Http\Controllers\Mcp\McpOAuthController::class, 'authorizationServer'])->name('mcp.oauth.authorization-server');

// Webhooks (no auth, but HMAC-verified by middleware)
Route::post('/webhooks/shell/event', [App\Http\Controllers\Webhooks\ShellEventController::class, 'handle'])
    ->middleware('shell.webhook')
    ->name('webhooks.shell.event');

// Password change gate
Route::middleware(['auth', 'not_blocked'])->group(function (): void {
    Route::get('/account/password-required', [CompromisedPasswordController::class, 'edit'])->name('account.password.required');
    Route::patch('/account/password-required', [CompromisedPasswordController::class, 'update'])->middleware('throttle:6,1')->name('account.password.required.update');
});

// Two-factor setup gate
Route::middleware(['auth', 'not_blocked', 'password.safe'])->group(function (): void {
    Route::get('/account/two-factor/setup', [TwoFactorController::class, 'setup'])->name('account.two-factor.setup');
    Route::post('/account/two-factor/setup', [TwoFactorController::class, 'confirm'])->middleware('throttle:6,1')->name('account.two-factor.confirm');
    Route::get('/account/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('account.two-factor.recovery-codes');
    Route::get('/account/two-factor/continue', [TwoFactorController::class, 'continue'])->name('account.two-factor.continue');
});

// Terms gate
Route::middleware(['auth', 'not_blocked', 'password.safe', 'two_factor'])->group(function (): void {
    Route::get('/account/terms', [TermsController::class, 'show'])->name('terms.review');
    Route::post('/account/terms', [TermsController::class, 'accept'])->name('terms.accept');
});

// Authenticated user routes
Route::middleware(['auth', 'not_blocked', 'password.safe', 'two_factor', 'terms', 'environment'])->group(function (): void {
    // The routes that check the current password share one limit, so guesses can't be spread over them.
    Route::post('/account/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->middleware('throttle:6,1,account-password')->name('account.two-factor.recovery-codes.regenerate');
    Route::delete('/account/two-factor', [TwoFactorController::class, 'destroy'])->middleware('throttle:6,1,account-password')->name('account.two-factor.destroy');

    // Dashboard
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/search', SearchController::class)->name('search');
    Route::get('/dashboard/failed-deploys', [DashboardOverviewController::class, 'failedDeploys'])->name('dashboard.failed-deploys');
    Route::get('/dashboard/security-updates', [DashboardOverviewController::class, 'securityUpdates'])->name('dashboard.security-updates');

    // Account
    Route::get('/account', [AccountController::class, 'show'])->name('account.show');

    // Teams
    Route::get('/teams/create', [Teams\TeamController::class, 'create'])->name('teams.create');
    Route::post('/teams', [Teams\TeamController::class, 'store'])->name('teams.store');
    Route::post('/teams/switch/{team?}', [Teams\TeamController::class, 'switch'])->name('teams.switch');
    Route::get('/teams/{team:slug}', [Teams\TeamController::class, 'show'])->name('teams.show');
    Route::get('/teams/{team:slug}/settings', [Teams\TeamController::class, 'settings'])->name('teams.settings');
    Route::patch('/teams/{team:slug}', [Teams\TeamController::class, 'update'])->name('teams.update');
    Route::delete('/teams/{team:slug}', [Teams\TeamController::class, 'destroy'])->name('teams.destroy');
    Route::patch('/teams/{team:slug}/members/{member}', [Teams\TeamMemberController::class, 'update'])->name('teams.members.update');
    Route::delete('/teams/{team:slug}/members/{member}', [Teams\TeamMemberController::class, 'destroy'])->name('teams.members.destroy');
    Route::post('/teams/{team:slug}/invitations', [Teams\TeamInvitationController::class, 'store'])->middleware('throttle:20,1')->name('teams.invitations.store');
    Route::post('/teams/{team:slug}/invitations/{invitation}/resend', [Teams\TeamInvitationController::class, 'resend'])->middleware('throttle:20,1')->name('teams.invitations.resend');
    Route::delete('/teams/{team:slug}/invitations/{invitation}', [Teams\TeamInvitationController::class, 'destroy'])->name('teams.invitations.destroy');
    Route::get('/team-invitations/{token}', [Teams\AcceptTeamInvitationController::class, 'show'])->name('team-invitations.show');
    Route::post('/team-invitations/{token}', [Teams\AcceptTeamInvitationController::class, 'accept'])->name('team-invitations.accept');

    // Workspace: whichever team (or personal space) is selected in the sidebar
    Route::get('/workspace/members', [WorkspaceController::class, 'members'])->name('workspace.members');
    Route::get('/workspace/usage', [WorkspaceController::class, 'usage'])->name('workspace.usage');
    Route::get('/workspace/billing', [WorkspaceController::class, 'billing'])->name('workspace.billing');
    Route::post('/workspace/billing/portal', [WorkspaceController::class, 'billingPortal'])->middleware('throttle:10,1')->name('workspace.billing.portal');
    Route::middleware('throttle:20,1,workspace-payment')->group(function (): void {
        Route::put('/workspace/billing/details', [Workspaces\PaymentDetailsController::class, 'update'])->name('workspace.billing.details');
        Route::post('/workspace/billing/card', [Workspaces\PaymentDetailsController::class, 'startCard'])->name('workspace.billing.card');
        Route::get('/workspace/billing/card/saved', [Workspaces\PaymentDetailsController::class, 'cardSaved'])->name('workspace.billing.card.saved');
    });
    // Stripe's pages, simulated. They answer 404 unless this is a demo install.
    Route::middleware(['signed', 'throttle:30,1'])->group(function (): void {
        Route::get('/demo/checkout/{workspace}/{plan}', [DemoPaymentController::class, 'checkout'])->name('demo.checkout');
        Route::post('/demo/checkout/{workspace}/{plan}', [DemoPaymentController::class, 'pay']);
        Route::get('/demo/portal/{workspace}', [DemoPaymentController::class, 'portal'])->name('demo.portal');
        Route::post('/demo/portal/{workspace}', [DemoPaymentController::class, 'settle']);
    });
    Route::get('/workspace/overview', [Workspaces\SubscriptionController::class, 'overview'])->name('workspace.overview');
    Route::get('/workspace/infrastructure', [Workspaces\SubscriptionController::class, 'infrastructure'])->name('workspace.infrastructure');
    Route::get('/workspace/setup', Workspaces\SetupController::class)->name('workspace.setup');
    Route::get('/workspace/subscription', [Workspaces\SubscriptionController::class, 'show'])->name('workspace.subscription');
    Route::get('/workspace/subscription/cancel', [Workspaces\SubscriptionController::class, 'confirmCancel'])->name('workspace.subscription.cancel');
    Route::middleware('throttle:30,1,workspace-plan')->group(function (): void {
        Route::post('/workspace/subscription/cancel', [Workspaces\SubscriptionController::class, 'cancel'])->name('workspace.subscription.cancel.store');
        Route::post('/workspace/subscription/keep', [Workspaces\SubscriptionController::class, 'keep'])->name('workspace.subscription.keep');
        Route::post('/workspace/subscription/trial', [Workspaces\SubscriptionController::class, 'trial'])->name('workspace.subscription.trial');
        Route::post('/workspace/subscription/portal', [Workspaces\SubscriptionController::class, 'portal'])->name('workspace.subscription.portal');
        Route::post('/workspace/subscription/start/{plan}', [Workspaces\SubscriptionController::class, 'checkout'])->name('workspace.subscription.checkout');
        Route::get('/workspace/subscription/change/{plan}', [Workspaces\SubscriptionController::class, 'preview'])->name('workspace.subscription.change');
        Route::post('/workspace/subscription/change/{plan}', [Workspaces\SubscriptionController::class, 'change'])->name('workspace.subscription.change.store');
    });

    // Customers' own servers
    Route::get('/servers', [ServerController::class, 'index'])->name('servers.index');
    Route::get('/servers/create', [ServerController::class, 'create'])->middleware('terms:now')->name('servers.create');
    Route::post('/servers', [ServerController::class, 'store'])->middleware(['terms:now', 'throttle:10,1'])->name('servers.store');
    Route::patch('/servers/{server}/own-cost', [ServerController::class, 'ownCost'])->name('servers.own-cost');
    Route::post('/servers/{server}/team', [ServerController::class, 'moveToTeam'])->name('servers.team');
    Route::get('/servers/{server}', [ServerController::class, 'show'])->name('servers.show');
    Route::get('/servers/{server}/usage', [ServerController::class, 'usage'])->middleware('throttle:60,1')->name('servers.usage');
    Route::delete('/servers/{server}', [ServerController::class, 'destroy'])->name('servers.destroy');
    Route::get('/servers/{server}/transfer', [ServerTransferController::class, 'create'])->name('servers.transfer');
    Route::post('/servers/{server}/transfer', [ServerTransferController::class, 'store'])->middleware('throttle:10,1')->name('servers.transfer.store');
    Route::delete('/servers/{server}/transfer', [ServerTransferController::class, 'destroy'])->name('servers.transfer.destroy');
    Route::get('/server-offers/{token}', [ServerTransferController::class, 'show'])->name('server-offers.show');
    Route::post('/server-offers/{token}/accept', [ServerTransferController::class, 'accept'])->middleware('throttle:10,1')->name('server-offers.accept');
    Route::post('/server-offers/{token}/decline', [ServerTransferController::class, 'decline'])->name('server-offers.decline');
    Route::get('/servers/{server}/size', [ServerController::class, 'size'])->name('servers.size');
    Route::post('/servers/{server}/resize', [ServerController::class, 'resize'])->middleware('throttle:10,1')->name('servers.resize');
    Route::post('/servers/{server}/size-schedules', [ServerSizeScheduleController::class, 'store'])->middleware('throttle:10,1')->name('servers.size-schedules.store');
    Route::get('/servers/{server}/size-schedules/quote', [ServerSizeScheduleController::class, 'quote'])->middleware('throttle:60,1')->name('servers.size-schedules.quote');
    Route::post('/servers/{server}/size-schedules/{schedule}/come-down', [ServerSizeScheduleController::class, 'comeDown'])->name('servers.size-schedules.come-down');
    Route::delete('/servers/{server}/size-schedules/{schedule}', [ServerSizeScheduleController::class, 'destroy'])->name('servers.size-schedules.destroy');
    Route::put('/servers/{server}/autoscale', [ServerController::class, 'autoscale'])->name('servers.autoscale');
    Route::put('/servers/{server}/cover', [ServerController::class, 'cover'])->name('servers.cover');
    Route::delete('/account/cli-tokens/{token}', [App\Http\Controllers\CliAuthorizeController::class, 'revoke'])->name('account.cli-tokens.destroy');

    // AI assistants send people here to approve an MCP connection.
    Route::get('/oauth/authorize', [App\Http\Controllers\Mcp\McpOAuthController::class, 'show'])->name('mcp.oauth.authorize');
    Route::post('/oauth/authorize', [App\Http\Controllers\Mcp\McpOAuthController::class, 'decide'])->middleware('throttle:20,1')->name('mcp.oauth.authorize.decide');
    Route::get('/account/ai-connections/{grant}', [AccountController::class, 'mcpGrantActivity'])->name('account.mcp-grants.show');
    Route::delete('/account/ai-connections/{grant}', [AccountController::class, 'revokeMcpGrant'])->name('account.mcp-grants.destroy');

    // `lifna login` sends people here to approve the CLI's device code.
    Route::get('/cli/authorize', [App\Http\Controllers\CliAuthorizeController::class, 'show'])->name('cli.authorize');
    Route::post('/cli/authorize', [App\Http\Controllers\CliAuthorizeController::class, 'decide'])->middleware('throttle:20,1')->name('cli.authorize.decide');
    // Push notifications and the count on the installed app's icon.
    Route::get('/account/notifications/state', [NotificationController::class, 'state'])->middleware('throttle:60,1,push-state')->name('notifications.state');
    Route::post('/account/notifications/device', [NotificationController::class, 'store'])->middleware('throttle:20,1,push-device')->name('notifications.device.store');
    Route::delete('/account/notifications/device', [NotificationController::class, 'destroy'])->name('notifications.device.destroy');
    Route::post('/account/notifications/test', [NotificationController::class, 'test'])->middleware('throttle:6,1,push-test')->name('notifications.test');
    Route::patch('/account/notifications', [NotificationController::class, 'update'])->name('notifications.update');
    Route::delete('/account/notifications/devices/{device}', [NotificationController::class, 'remove'])->name('notifications.devices.remove');
    Route::patch('/account/profile', [AccountController::class, 'updateProfile'])->middleware('throttle:10,1,account-profile')->name('account.profile.update');
    Route::get('/account/email/confirm', [AccountController::class, 'confirmEmail'])->middleware('signed')->name('account.email.confirm');
    Route::patch('/account/password', [AccountController::class, 'updatePassword'])->middleware('throttle:6,1,account-password')->name('account.password.update');
    Route::post('/account/delete', [AccountController::class, 'requestDeletion'])->name('account.delete');

    // GitHub integration
    Route::delete('/github/disconnect', [GitHubController::class, 'disconnect'])->name('github.disconnect');

    // Sites
    Route::get('/sites', [SiteController::class, 'index'])->name('sites.index');
    Route::get('/sites/create', [SiteController::class, 'create'])->name('sites.create');
    Route::get('/sites/migrate', [SiteController::class, 'migrate'])->name('sites.migrate');
    Route::post('/sites', [SiteController::class, 'store'])->name('sites.store');
    // Site tasks are hidden until the feature is ready; flip LIFNA_SITE_TASKS_ENABLED to restore.
    Route::middleware('feature:site_tasks')->group(function (): void {
        Route::get('/sites/{slug}/tasks', [SiteClientTaskController::class, 'index'])->name('sites.tasks.index');
        Route::post('/sites/{slug}/tasks', [SiteClientTaskController::class, 'store'])->name('sites.tasks.store');
        Route::post('/sites/{slug}/tasks/{task}/spin-up', [SiteClientTaskController::class, 'spinUp'])->name('sites.tasks.spin-up');
        Route::post('/sites/{slug}/tasks/{task}/approve', [SiteClientTaskController::class, 'approve'])->name('sites.tasks.approve');
        Route::post('/sites/{slug}/tasks/{task}/archive', [SiteClientTaskController::class, 'archive'])->name('sites.tasks.archive');
    });
    Route::get('/sites/{slug}', [SiteController::class, 'show'])->name('sites.show');
    Route::get('/sites/{slug}/settings', [SiteController::class, 'settings'])->name('sites.settings');
    Route::patch('/sites/{slug}/settings/name', [SiteController::class, 'updateName'])->name('sites.name.update');
    Route::post('/sites/{slug}/settings/previews', [SiteController::class, 'updatePreviewSettings'])->name('sites.previews.save');
    Route::patch('/sites/{slug}/settings/resources', [SiteResourcePresetController::class, 'update'])->name('sites.resources.update');
    Route::patch('/sites/{slug}/settings/staging-server', [SiteStagingServerController::class, 'update'])->name('sites.staging-server.update');
    Route::patch('/sites/{slug}/settings/team', [Teams\SiteTeamController::class, 'update'])->name('sites.team.update');
    Route::post('/sites/{slug}/settings/repository', [SiteRepositoryController::class, 'store'])->name('sites.repository.connect');
    Route::get('/sites/{slug}/support-access', [SupportAccessController::class, 'show'])->name('sites.support-access');
    Route::post('/sites/{slug}/support-access', [SupportAccessController::class, 'store'])->middleware('throttle:20,1')->name('sites.support-access.store');
    Route::delete('/sites/{slug}/support-access', [SupportAccessController::class, 'destroy'])->name('sites.support-access.destroy');
    Route::get('/sites/{slug}/usage', [App\Http\Controllers\SiteUsageController::class, 'show'])->name('sites.usage');
    Route::get('/sites/{slug}/radar', [App\Http\Controllers\SiteRadarController::class, 'show'])->name('sites.radar');
    Route::get('/sites/{slug}/domains', [SiteController::class, 'domains'])->name('sites.domains');
    Route::post('/sites/{slug}/domain', [SiteController::class, 'addDomain'])->name('sites.domain');
    Route::post('/sites/{slug}/domain/verify', [SiteController::class, 'verifyDomain'])->name('sites.domain.verify');
    Route::post('/sites/{slug}/domains/verify', [SiteController::class, 'verifyWaitingDomains'])->name('sites.domains.verify-waiting');
    Route::post('/sites/{slug}/domains/{domain}/verify', [SiteController::class, 'verifySiteDomain'])->name('sites.domains.verify');
    Route::post('/sites/{slug}/domains/{domain}/primary', [SiteController::class, 'setPrimaryDomain'])->name('sites.domains.primary');
    Route::delete('/sites/{slug}/domains/{domain}', [SiteController::class, 'removeSiteDomain'])->name('sites.domains.remove');
    Route::post('/sites/{slug}/storage/buy', [App\Http\Controllers\StorageController::class, 'buy'])->name('sites.storage.buy');
    Route::post('/sites/{slug}/storage/remove', [App\Http\Controllers\StorageController::class, 'remove'])->name('sites.storage.remove');
    Route::post('/sites/{slug}/add-ons/{addon}/add', [App\Http\Controllers\SiteAddonController::class, 'add'])
        ->whereIn('addon', ['storage', 'visitors'])->name('sites.addon-blocks.add');
    Route::post('/sites/{slug}/add-ons/{addon}/remove', [App\Http\Controllers\SiteAddonController::class, 'remove'])
        ->whereIn('addon', ['storage', 'visitors'])->name('sites.addon-blocks.remove');
    Route::post('/sites/{slug}/storage/refresh', [App\Http\Controllers\StorageController::class, 'refresh'])->name('sites.storage.refresh');
    Route::post('/sites/{slug}/cdn/enable', [SiteCdnController::class, 'enable'])->name('sites.cdn.enable');
    Route::post('/sites/{slug}/cdn/purge', [SiteCdnController::class, 'purge'])->name('sites.cdn.purge');
    Route::put('/sites/{slug}/integrations/{provider}', [SiteIntegrationController::class, 'update'])
        ->whereIn('provider', ['logzio', 'newrelic'])->name('sites.integrations.update');
    Route::delete('/sites/{slug}/integrations/{provider}', [SiteIntegrationController::class, 'destroy'])
        ->whereIn('provider', ['logzio', 'newrelic'])->name('sites.integrations.destroy');
    Route::post('/sites/{slug}/integrations/{provider}/test', [SiteIntegrationController::class, 'test'])
        ->whereIn('provider', ['logzio'])->name('sites.integrations.test');
    Route::post('/sites/{slug}/runtime', [SiteController::class, 'setRuntime'])->name('sites.runtime');
    Route::post('/sites/{slug}/addons', [SiteController::class, 'setAddons'])->name('sites.addons');
    Route::post('/sites/{slug}/billing/activate', [SiteController::class, 'activateBilling'])->middleware('throttle:10,1')->name('sites.billing.activate');
    Route::get('/sites/{slug}/billing/card-added', [SiteController::class, 'billingCardAdded'])->name('sites.billing.card-added');
    Route::get('/sites/{slug}/email', [SiteController::class, 'emailSettings'])->name('sites.email');
    Route::post('/sites/{slug}/email', [SiteEmailController::class, 'update'])->name('sites.email.save');
    Route::post('/sites/{slug}/email/domains', [SiteEmailController::class, 'storeDomain'])->middleware('throttle:10,1')->name('sites.email.domains.store');
    Route::post('/sites/{slug}/email/domains/{domain}/verify', [SiteEmailController::class, 'verifyDomain'])->middleware('throttle:20,1')->name('sites.email.domains.verify');
    Route::delete('/sites/{slug}/email/domains/{domain}', [SiteEmailController::class, 'destroyDomain'])->name('sites.email.domains.destroy');
    Route::post('/sites/{slug}/access', [SiteController::class, 'setAccessSettings'])->name('sites.access.save');
    Route::post('/sites/{slug}/local-access-tokens', [LocalAccessTokenController::class, 'store'])->name('sites.local-access-tokens.store');
    Route::get('/sites/{slug}/local-access-tokens/{token}', [LocalAccessTokenController::class, 'show'])->name('sites.local-access-tokens.show');
    Route::patch('/sites/{slug}/local-access-tokens/{token}', [LocalAccessTokenController::class, 'update'])->name('sites.local-access-tokens.update');
    Route::post('/sites/{slug}/local-access-tokens/{token}/replace', [LocalAccessTokenController::class, 'replace'])->name('sites.local-access-tokens.replace');
    Route::delete('/sites/{slug}/local-access-tokens/{token}', [LocalAccessTokenController::class, 'destroy'])->name('sites.local-access-tokens.destroy');
    Route::get('/sites/{slug}/env-vars', [SiteController::class, 'envVars'])->name('sites.env-vars');
    Route::post('/sites/{slug}/env-vars', [SiteController::class, 'setEnvVar'])->name('sites.set-env-var');
    Route::get('/sites/{slug}/env-vars/export', [SiteController::class, 'exportEnvVars'])->name('sites.export-env-vars');
    Route::post('/sites/{slug}/env-vars/bulk', [SiteController::class, 'bulkEnvVars'])->name('sites.bulk-env-vars');
    Route::post('/sites/{slug}/env-vars/bulk/preview', [SiteController::class, 'previewBulkEnvVars'])->name('sites.preview-bulk-env-vars');
    Route::get('/sites/{slug}/env-vars/{key}/reveal', [SiteController::class, 'revealEnvVar'])->name('sites.reveal-env-var');
    Route::delete('/sites/{slug}/env-vars/{key}', [SiteController::class, 'deleteEnvVar'])->name('sites.delete-env-var');
    Route::put('/sites/{slug}/build-steps', [SiteController::class, 'updateBuildSteps'])->name('sites.build-steps.update');
    Route::get('/sites/{slug}/settings/workers/new', [App\Http\Controllers\SiteWorkerFormController::class, 'createWorker'])->name('sites.workers.create');
    Route::get('/sites/{slug}/settings/jobs/new', [App\Http\Controllers\SiteWorkerFormController::class, 'createJob'])->name('sites.jobs.create');
    Route::get('/sites/{slug}/settings/workers/{worker}/edit', [App\Http\Controllers\SiteWorkerFormController::class, 'edit'])->whereNumber('worker')->name('sites.workers.edit');
    Route::get('/sites/{slug}/settings/workers/{worker}', [App\Http\Controllers\SiteWorkerController::class, 'show'])->whereNumber('worker')->name('sites.workers.show');
    Route::get('/sites/{slug}/settings/jobs/next-runs', [App\Http\Controllers\SiteWorkerFormController::class, 'nextRuns'])->name('sites.jobs.next-runs');
    Route::get('/sites/{slug}/settings/jobs/lifna-cron', [App\Http\Controllers\SiteWorkerController::class, 'lifnaCron'])->name('sites.jobs.lifna-cron');
    Route::put('/sites/{slug}/settings/build', [SiteController::class, 'updateBuildSettings'])->name('sites.build-settings.update');
    Route::delete('/sites/{slug}', [SiteController::class, 'destroy'])->name('sites.destroy');

    // Environments
    Route::get('/sites/{slug}/environments', [SiteController::class, 'environments'])->name('sites.environments');
    Route::post('/sites/{slug}/environments/develop', [EnvironmentController::class, 'createDevelop'])->name('environments.create-develop');
    Route::post('/sites/{slug}/environments/preview', [EnvironmentController::class, 'createPreview'])->name('environments.create-preview');
    Route::get('/sites/{slug}/environments/{envSlug}/open', [EnvironmentController::class, 'open'])->name('environments.open');
    Route::get('/sites/{slug}/environments/{envSlug}', [EnvironmentController::class, 'show'])->name('environments.show');
    Route::post('/sites/{slug}/environments/{envSlug}/parent', [EnvironmentController::class, 'setParent'])->name('environments.parent');
    Route::post('/sites/{slug}/environments/{envSlug}/php', [EnvironmentController::class, 'setPhpVersion'])->name('environments.php');
    Route::post('/sites/{slug}/environments/{envSlug}/sync', [EnvironmentController::class, 'sync'])->name('environments.sync');
    Route::post('/sites/{slug}/environments/{envSlug}/start', [EnvironmentController::class, 'start'])->name('environments.start');
    Route::post('/sites/{slug}/environments/{envSlug}/clear-cache', [EnvironmentController::class, 'clearCache'])->name('environments.clear-cache');
    Route::post('/sites/{slug}/environments/{envSlug}/sanitize', [EnvironmentController::class, 'sanitize'])->name('environments.sanitize');
    Route::post('/sites/{slug}/environments/{envSlug}/admin-login', [EnvironmentController::class, 'adminLogin'])->name('environments.admin-login');
    Route::post('/sites/{slug}/environments/{envSlug}/shell', [App\Http\Controllers\ShellController::class, 'start'])->name('environments.shell-start');
    Route::get('/sites/{slug}/environments/{envSlug}/db-console', [App\Http\Controllers\DatabaseConsoleController::class, 'show'])->name('environments.db-console');
    Route::post('/sites/{slug}/environments/{envSlug}/db-console/run', [App\Http\Controllers\DatabaseConsoleController::class, 'run'])->name('environments.db-console.run');
    Route::post('/sites/{slug}/environments/{envSlug}/console', [App\Http\Controllers\ConsoleCommandController::class, 'run'])->middleware('throttle:20,1,console-command')->name('environments.console-run');
    Route::get('/sites/{slug}/environments/{envSlug}/console/{action}', [App\Http\Controllers\ConsoleCommandController::class, 'result'])->whereNumber('action')->name('environments.console-result');
    Route::post('/sites/{slug}/environments/{envSlug}/run-cron', [EnvironmentController::class, 'runCron'])->name('environments.run-cron');
    Route::post('/sites/{slug}/environments/{envSlug}/restart-installer', [EnvironmentController::class, 'restartInstaller'])->name('environments.restart-installer');
    Route::get('/sites/{slug}/environments/{envSlug}/drupal-logs', [EnvironmentController::class, 'drupalLogs'])->name('environments.drupal-logs');
    Route::get('/sites/{slug}/environments/{envSlug}/issues', [ErrorIssueController::class, 'index'])->name('environments.issues');
    Route::get('/sites/{slug}/environments/{envSlug}/issues/{issue}', [ErrorIssueController::class, 'show'])->whereNumber('issue')->name('environments.issues.show');
    Route::patch('/sites/{slug}/environments/{envSlug}/issues/{issue}', [ErrorIssueController::class, 'update'])->whereNumber('issue')->name('environments.issues.update');
    Route::get('/sites/{slug}/environments/{envSlug}/performance', [EnvironmentPerformanceController::class, 'show'])->name('environments.performance');
    Route::get('/sites/{slug}/environments/{envSlug}/settings', [EnvironmentController::class, 'settings'])->name('environments.settings');
    Route::get('/sites/{slug}/environments/{envSlug}/commands', [EnvironmentController::class, 'commands'])->name('environments.commands');
    Route::put('/sites/{slug}/environments/{envSlug}/commands', [EnvironmentController::class, 'updateCommands'])->name('environments.update-commands');
    Route::get('/sites/{slug}/environments/{envSlug}/workers', [EnvironmentWorkerController::class, 'index'])->name('environments.workers');
    Route::post('/sites/{slug}/environments/{envSlug}/workers', [EnvironmentWorkerController::class, 'store'])->name('environments.workers.store');
    Route::put('/sites/{slug}/environments/{envSlug}/workers/{worker}', [EnvironmentWorkerController::class, 'update'])->whereNumber('worker')->name('environments.workers.update');
    Route::delete('/sites/{slug}/environments/{envSlug}/workers/{worker}', [EnvironmentWorkerController::class, 'destroy'])->whereNumber('worker')->name('environments.workers.destroy');
    Route::post('/sites/{slug}/environments/{envSlug}/workers/{worker}/run', [App\Http\Controllers\SiteWorkerController::class, 'run'])->whereNumber('worker')->middleware('throttle:10,1')->name('environments.workers.run');
    Route::get('/sites/{slug}/environments/{envSlug}/env-vars', [EnvironmentController::class, 'envVars'])->name('environments.env-vars');
    Route::post('/sites/{slug}/environments/{envSlug}/env-vars', [EnvironmentController::class, 'setEnvVar'])->name('environments.set-env-var');
    Route::get('/sites/{slug}/environments/{envSlug}/env-vars/export', [EnvironmentController::class, 'exportEnvVars'])->name('environments.export-env-vars');
    Route::post('/sites/{slug}/environments/{envSlug}/env-vars/bulk', [EnvironmentController::class, 'bulkEnvVars'])->name('environments.bulk-env-vars');
    Route::post('/sites/{slug}/environments/{envSlug}/env-vars/bulk/preview', [EnvironmentController::class, 'previewBulkEnvVars'])->name('environments.preview-bulk-env-vars');
    Route::get('/sites/{slug}/environments/{envSlug}/env-vars/{key}/reveal', [EnvironmentController::class, 'revealEnvVar'])->name('environments.reveal-env-var');
    Route::delete('/sites/{slug}/environments/{envSlug}/env-vars/{key}', [EnvironmentController::class, 'deleteEnvVar'])->name('environments.delete-env-var');
    Route::post('/sites/{slug}/environments/{envSlug}/env-vars/apply-pending', [EnvironmentController::class, 'applyPendingEnvVars'])->name('environments.apply-pending-env-vars');
    Route::post('/sites/{slug}/environments/{envSlug}/env-vars/discard-pending', [EnvironmentController::class, 'discardPendingEnvVars'])->name('environments.discard-pending-env-vars');
    Route::post('/sites/{slug}/environments/{envSlug}/domain', [EnvironmentController::class, 'addDomain'])->name('environments.domain');
    Route::post('/sites/{slug}/environments/{envSlug}/domain/verify', [EnvironmentController::class, 'verifyDomain'])->name('environments.domain.verify');
    Route::delete('/sites/{slug}/environments/{envSlug}/domain', [EnvironmentController::class, 'removeDomain'])->name('environments.domain.remove');
    Route::delete('/sites/{slug}/environments/{envSlug}', [EnvironmentController::class, 'destroy'])->name('environments.destroy');

    // Deployments
    Route::get('/sites/{slug}/deployments', [DeploymentController::class, 'index'])->name('deployments.index');
    Route::get('/sites/{slug}/deployments/{deployment}', [DeploymentController::class, 'show'])->name('deployments.show');
    Route::get('/sites/{slug}/deployments/{deployment}/log', [DeploymentController::class, 'log'])->name('deployments.log');
    Route::get('/sites/{slug}/actions', [ActionController::class, 'index'])->name('actions.index');
    Route::get('/sites/{slug}/actions/{action}', [ActionController::class, 'show'])->name('actions.show');
    Route::get('/sites/{slug}/actions/{action}/json', [ActionController::class, 'showJson'])->name('actions.json');
    Route::post('/sites/{slug}/actions/{action}/cancel', [ActionController::class, 'cancel'])->name('actions.cancel');
    Route::post('/sites/{slug}/actions/{action}/retry', [ActionController::class, 'retry'])->name('actions.retry');
    Route::post('/sites/{slug}/environments/{envSlug}/deploy', [DeploymentController::class, 'deploy'])->name('deployments.deploy');
    Route::post('/sites/{slug}/environments/{envSlug}/deploy/release-queue', [DeploymentController::class, 'releaseQueue'])->name('deployments.release-queue');
    Route::get('/sites/{slug}/environments/{envSlug}/deploy/queue-status', [DeploymentController::class, 'queueStatus'])->name('deployments.queue-status');
    Route::post('/sites/{slug}/environments/{envSlug}/deploy-mode', [DeploymentController::class, 'setDeployMode'])->name('deployments.deploy-mode');

    // Backups
    Route::get('/sites/{slug}/backups', [BackupController::class, 'site'])->name('sites.backups');
    Route::get('/sites/{slug}/environments/{envSlug}/backups', [BackupController::class, 'index'])->name('backups.index');
    Route::post('/sites/{slug}/environments/{envSlug}/backups', [BackupController::class, 'store'])->name('backups.store');
    Route::post('/sites/{slug}/backups/{backup}/restore', [BackupController::class, 'restore'])->name('backups.restore');
    Route::get('/sites/{slug}/backups/{backup}/download/{kind}', [BackupController::class, 'download'])->name('backups.download');

    // Site updates (formerly security updates)
    Route::get('/sites/{slug}/security-updates', [SecurityUpdateController::class, 'index'])->name('security-updates.index');
    Route::post('/sites/{slug}/security-updates/check', [SecurityUpdateController::class, 'checkNow'])->name('security-updates.check');
    Route::post('/sites/{slug}/security-updates/settings', [SecurityUpdateController::class, 'updateSettings'])->name('security-updates.settings');
    Route::post('/sites/{slug}/security-updates/{task}/start', [SecurityUpdateController::class, 'startPreview'])->name('security-updates.start');
    Route::post('/sites/{slug}/security-updates/{task}/cancel', [SecurityUpdateController::class, 'cancel'])->name('security-updates.cancel');
    Route::post('/sites/{slug}/security-updates/{task}/rerun', [SecurityUpdateController::class, 'rerun'])->name('security-updates.rerun');
    Route::get('/sites/{slug}/security-updates/{task}', [SecurityUpdateController::class, 'show'])->name('security-updates.show');

    Route::post('/sites/{slug}/environments/{environment}/data-uploads', [DataUploadWindowController::class, 'store'])->whereNumber('environment')->name('environments.data-uploads.store');
    Route::delete('/sites/{slug}/environments/{environment}/data-uploads', [DataUploadWindowController::class, 'destroy'])->whereNumber('environment')->name('environments.data-uploads.destroy');

    // Data exports (DDEV/local dev support)
    Route::get('/sites/{slug}/export', [DataExportController::class, 'create'])->name('exports.create');
    Route::post('/sites/{slug}/export', [DataExportController::class, 'store'])->middleware('throttle:6,1')->name('exports.store');
    Route::get('/exports/{export}', [DataExportController::class, 'show'])->name('exports.show');
    Route::delete('/exports/{export}', [DataExportController::class, 'destroy'])->name('exports.destroy');
    Route::get('/exports/download/{token}', [DataExportController::class, 'download'])->middleware('signed')->name('exports.download');

    // Releases, votes on features and requests for new ones
    Route::get('/whats-new', [WhatsNewController::class, 'index'])->name('whats-new');
    Route::post('/whats-new/features/{issue}/vote', [WhatsNewController::class, 'vote'])->whereNumber('issue')->name('whats-new.vote');
    Route::delete('/whats-new/features/{issue}/vote', [WhatsNewController::class, 'withdrawVote'])->whereNumber('issue')->name('whats-new.vote.destroy');
    Route::get('/whats-new/request', [WhatsNewController::class, 'create'])->name('whats-new.request');
    Route::post('/whats-new/request', [WhatsNewController::class, 'store'])->middleware('throttle:feature-requests')->name('whats-new.request.store');
    Route::redirect('/feature-requests', '/whats-new');

    // Support tickets
    Route::get('/support', [SupportTicketController::class, 'index'])->name('support.index');
    Route::get('/support/create', [SupportTicketController::class, 'create'])->name('support.create');
    Route::post('/support', [SupportTicketController::class, 'store'])->name('support.store');
    Route::get('/support/{ticket}', [SupportTicketController::class, 'show'])->name('support.show');
    Route::post('/support/{ticket}/reply', [SupportTicketController::class, 'reply'])->name('support.reply');
    Route::post('/client-tasks/{task}/approve', ClientTaskApprovalController::class)->name('client-tasks.approve');

    // Agency routes
    Route::middleware('agency')->prefix('agency')->name('agency.')->group(function (): void {
        Route::get('/dashboard', AgencyDashboardController::class)->name('dashboard');
        Route::get('/tasks', [ClientTaskController::class, 'index'])->name('tasks.index');
        Route::post('/tasks/{task}/approve', [ClientTaskController::class, 'approve'])->name('tasks.approve');
        Route::post('/tasks/{task}/archive', [ClientTaskController::class, 'archive'])->name('tasks.archive');
        Route::delete('/team/{membership}', [AgencyTeamController::class, 'destroy'])->name('team.destroy');
        // Client access is no longer offered, so these stay closed unless an install turns it back on.
        Route::middleware('feature:client_access')->group(function (): void {
            Route::post('/tasks', [ClientTaskController::class, 'store'])->name('tasks.store');
            Route::post('/tasks/{task}/spin-up', [ClientTaskController::class, 'spinUp'])->name('tasks.spin-up');
            Route::post('/client-task-suggestions', ClientTaskSuggestionController::class)
                ->middleware('throttle:10,1')
                ->name('client-task-suggestions.store');
            Route::post('/team', [AgencyTeamController::class, 'store'])->name('team.store');
            Route::post('/sites/{slug}/markup', [AgencyMarkupController::class, 'setMarkup'])->name('markup');
            Route::post('/discount/apply', [AgencyMarkupController::class, 'applyForDiscount'])->name('discount.apply');
        });
    });

    // Admin routes
    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('/dashboard', AdminDashboardController::class)->name('dashboard');
        Route::get('/interest', [AdminInterestRegistrationController::class, 'index'])->name('interest');
        Route::post('/interest/{registration}/create-user', [AdminUserController::class, 'createFromInterest'])->name('interest.create-user');
        Route::post('/interest/{registration}/spam', [AdminInterestRegistrationController::class, 'markSpam'])->name('interest.spam');
        Route::delete('/interest/{registration}/spam', [AdminInterestRegistrationController::class, 'unmarkSpam'])->name('interest.not-spam');
        Route::delete('/interest/{registration}', [AdminInterestRegistrationController::class, 'destroy'])->name('interest.destroy');
        Route::get('/sites', [AdminSiteController::class, 'index'])->name('sites');
        Route::get('/sites/{site}', [AdminSiteController::class, 'show'])->name('sites.show');
        Route::get('/sites/{site}/delete', [AdminSiteController::class, 'confirmDelete'])->name('sites.confirm-delete');
        Route::delete('/sites/{site}', [AdminSiteController::class, 'destroy'])->name('sites.destroy');
        Route::post('/environments/{environment}/move', [AdminEnvironmentMoveController::class, 'store'])->name('environments.move');
        Route::get('/users', [AdminUserController::class, 'index'])->name('users');
        Route::post('/users', [AdminUserController::class, 'store'])->name('users.store');
        Route::post('/users/{user}/password-reset-link', [AdminUserController::class, 'sendPasswordResetLink'])->name('users.password-reset-link');
        Route::post('/users/{user}/reset-two-factor', [AdminUserController::class, 'resetTwoFactor'])->name('users.reset-two-factor');
        Route::post('/users/{user}/block', [AdminUserController::class, 'block'])->name('users.block');
        Route::post('/users/{user}/unblock', [AdminUserController::class, 'unblock'])->name('users.unblock');
        Route::get('/users/{user}/delete', [AdminUserController::class, 'confirmDelete'])->name('users.confirm-delete');
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->name('users.destroy');
        Route::get('/teams', [AdminTeamController::class, 'index'])->name('teams');
        Route::get('/agencies', [AdminSiteController::class, 'agencies'])->name('agencies');
        Route::get('/workspaces', [AdminWorkspaceController::class, 'index'])->name('workspaces');
        Route::get('/workspaces/{workspace}', [AdminWorkspaceController::class, 'show'])->name('workspaces.show');
        Route::put('/workspaces/{workspace}/terms', [AdminWorkspaceController::class, 'terms'])->name('workspaces.terms');
        Route::post('/workspaces/{workspace}/sync', [AdminWorkspaceController::class, 'sync'])->middleware('throttle:20,1')->name('workspaces.sync');
        Route::get('/older-plans', [AdminOlderPlanController::class, 'index'])->name('older-plans');
        Route::get('/older-plans/{user}', [AdminOlderPlanController::class, 'show'])->name('older-plans.show');
        Route::post('/older-plans/{user}/agreement', [AdminOlderPlanController::class, 'agree'])->name('older-plans.agree');
        Route::post('/older-plans/{user}/open', [AdminOlderPlanController::class, 'open'])->name('older-plans.open');
        Route::get('/revenue', [AdminRevenueController::class, 'index'])->name('revenue');
        Route::get('/billing-deals', [AdminBillingDealController::class, 'index'])->name('billing-deals');
        Route::post('/billing-deals', [AdminBillingDealController::class, 'store'])->name('billing-deals.store');
        Route::post('/billing-deals/{deal}/end', [AdminBillingDealController::class, 'end'])->name('billing-deals.end');
        Route::post('/billing-deals/{deal}/move', [AdminBillingDealController::class, 'move'])->name('billing-deals.move');
        Route::put('/revenue/customers/{user}/terms', [AdminRevenueController::class, 'updateTerms'])->name('revenue.terms');
        Route::get('/servers', [AdminServerController::class, 'index'])->name('servers');
        Route::get('/servers/create', [AdminServerController::class, 'create'])->middleware('terms:now')->name('servers.create');
        Route::get('/servers/ssh-key', [AdminServerController::class, 'sshKey'])->name('servers.ssh-key');
        Route::get('/servers/progress', [AdminServerController::class, 'progress'])->name('servers.progress');
        Route::get('/servers/{server}/usage', [AdminServerController::class, 'usage'])->name('servers.usage');
        Route::post('/servers/ssh-keys', [AdminServerController::class, 'storeSshKey'])->name('servers.ssh-keys.store');
        Route::delete('/servers/ssh-keys/{operatorSshKey}', [AdminServerController::class, 'destroySshKey'])->name('servers.ssh-keys.destroy');
        Route::post('/servers', [AdminServerController::class, 'store'])->name('servers.store');
        Route::post('/servers/{server}/approve', [AdminServerController::class, 'approve'])->name('servers.approve');
        Route::post('/servers/{server}/reenrol', [AdminServerController::class, 'reenrol'])->middleware('throttle:10,1')->name('servers.reenrol');
        Route::post('/servers/{server}/join-command', [AdminServerController::class, 'joinCommand'])->middleware('throttle:10,1')->name('servers.join-command');
        Route::post('/servers/runner-rollout', [AdminServerController::class, 'rollOutRunner'])->middleware('throttle:10,1')->name('servers.runner-rollout');
        Route::delete('/servers/{server}', [AdminServerController::class, 'destroy'])->name('servers.destroy');
        Route::get('/queue', [AdminQueueController::class, 'index'])->name('queue');
        Route::delete('/queue/jobs/{uuid}', [AdminQueueController::class, 'stop'])->whereUuid('uuid')->name('queue.stop');
        Route::delete('/queue/pod-jobs/{podJob}', [AdminQueueController::class, 'stopPodJob'])->name('queue.stop-pod-job');
        Route::get('/support', [AdminSupportController::class, 'index'])->name('support.index');
        Route::get('/support/{ticket}', [AdminSupportController::class, 'show'])->name('support.show');
        Route::post('/support/{ticket}/reply', [AdminSupportController::class, 'reply'])->name('support.reply');
        Route::get('/feature-requests', [AdminFeatureRequestController::class, 'index'])->name('feature-requests.index');
        Route::post('/feature-requests/{featureRequest}/review', [AdminFeatureRequestController::class, 'review'])->name('feature-requests.review');
        Route::get('/discount-applications', [AdminSupportController::class, 'discountApplications'])->name('discount-applications');
        Route::post('/discount-applications/{application}/review', [AdminSupportController::class, 'reviewDiscountApplication'])->name('discount-applications.review');
    });
});
