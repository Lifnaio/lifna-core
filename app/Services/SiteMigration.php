<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Action;
use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Site;

/**
 * How far an existing Drupal site has got with moving to Lifna. Each step reads the site's own records, so the guide
 * shows what is done and what is next instead of only listing instructions.
 *
 * @phpstan-type MigrationStep array{key: string, title: string, state: 'done'|'current'|'failed'|'waiting', detail: string}
 */
class SiteMigration
{
    // After this a site made from a repository is simply a site, even if it stays on its Lifna address.
    private const int RECENT_DAYS = 90;

    /** Whether the site was made from someone's own repository and visitors haven't been sent to it yet. */
    public function isMovingIn(Site $site): bool
    {
        return $site->type !== 'new'
            && in_array($site->status, ['active', 'provisioning'], true)
            && $site->created_at?->gt(now()->subDays(self::RECENT_DAYS)) === true
            && ! $site->domains()->where('verified', true)->exists();
    }

    /** The code came from a repository, but no database has: Drupal can't start until one is added or installed. */
    public function needsData(Site $site, mixed $production): bool
    {
        return $site->type !== 'new' && $site->status === 'active' && $production instanceof Environment && $production->drupal_installed_at === null;
    }

    public function lastUpload(Environment $environment): ?Action
    {
        return Action::query()->where('environment_id', $environment->id)->where('type', 'data_push')->latest('id')->first();
    }

    /** Whether someone has a token that can send data to this environment. */
    public function hasUploadToken(Environment $environment): bool
    {
        return LocalAccessToken::query()->where('site_id', $environment->site_id)->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('environment_id')->orWhere('environment_id', $environment->id))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get()->contains(fn (LocalAccessToken $token): bool => in_array(LocalAccessTokenService::ABILITY_PUSH, (array) $token->abilities, true));
    }

    /** Production refuses a push that doesn't name it, so the command does. */
    public function pushCommand(Site $site, Environment $environment): string
    {
        return 'ddev push lifna' . ($environment->isProduction() ? " --environment=LIFNA_CONFIRM_PUSH={$site->slug}/{$environment->slug}" : '');
    }

    /** @return list<MigrationStep> */
    public function steps(Site $site): array
    {
        $production = $site->productionEnvironment;
        $upload = $production instanceof Environment ? $this->lastUpload($production) : null;
        $created = $site->status !== 'provisioning' && $production instanceof Environment && filled($site->git_remote_url);
        $hasData = $upload?->status === 'success' || ($production instanceof Environment && $production->drupal_installed_at !== null);
        $connected = $site->domains()->where('verified', true)->exists();

        $data = match (true) {
            ! $created => ['waiting', 'After the site is created.'],
            $upload?->status === 'success' => ['done', 'Added ' . $upload->created_at?->diffForHumans() . '.'],
            in_array($upload?->status, ['pending', 'running'], true) => ['current', $upload->message ?: 'The upload is under way.'],
            $upload?->status === 'failed' => ['failed', $upload->message ?: 'The last upload did not finish.'],
            $hasData => ['done', 'Drupal is running with its own database.'],
            default => ['current', 'Send them from your computer with DDEV.'],
        };

        return [
            ['key' => 'code', 'title' => 'Connect the repository', 'state' => $created ? 'done' : 'current', 'detail' => $created ? 'The site is created from your code.' : 'Lifna is creating the site from your code.'],
            ['key' => 'data', 'title' => 'Add the database and files', 'state' => $data[0], 'detail' => $data[1]],
            ['key' => 'check', 'title' => 'Check the site', 'state' => $connected ? 'done' : ($hasData ? 'current' : 'waiting'), 'detail' => 'Look it over on its Lifna address. Visitors still see your old site.'],
            ['key' => 'domain', 'title' => 'Connect your domain', 'state' => $connected ? 'done' : 'waiting', 'detail' => $connected ? 'Your domain points at Lifna.' : 'Visitors move across only when you change its DNS record.'],
        ];
    }

    /**
     * Where the shared steps bar stands: the first step not done.
     *
     * @param  list<MigrationStep>  $steps
     */
    public function position(array $steps): int
    {
        foreach ($steps as $index => $step) {
            if ($step['state'] !== 'done') {
                return $index;
            }
        }

        return count($steps);
    }
}
