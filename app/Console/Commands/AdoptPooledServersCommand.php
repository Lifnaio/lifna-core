<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\WorkspaceBillingException;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Lifna no longer offers pooled hosting for new sites. The pooled servers that already run sites
 * become ordinary servers owned by one account; the sites on them stay exactly where they are.
 */
class AdoptPooledServersCommand extends Command
{
    protected $signature = 'lifna:servers:adopt-pooled
        {owner : Email of the account that will own the pooled servers}
        {--except=* : Slug of a pooled server to leave as it is, such as one about to be deleted}
        {--apply : Make the change. Without it, only shows what would change}';

    protected $description = 'Give Lifna\'s pooled servers to one account. Sites stay put; refuses a server that runs another account\'s sites';

    public function handle(): int
    {
        $owner = User::where('email', (string) $this->argument('owner'))->first();
        if (! $owner instanceof User) {
            $this->error('No account has that email.');

            return self::FAILURE;
        }

        $servers = Server::query()
            ->whereNull('user_id')
            ->whereNull('agency_id')
            ->where('provider', '!=', 'local')
            ->where('status', '!=', 'revoked')
            ->whereNotIn('slug', array_filter((array) $this->option('except'), is_string(...)))
            ->orderBy('name')
            ->get();

        if ($servers->isEmpty()) {
            $this->info('There are no pooled servers left to give away.');

            return self::SUCCESS;
        }

        $refused = 0;
        foreach ($servers as $server) {
            $siteIds = Environment::query()->where('server_id', $server->id)->pluck('site_id')
                ->merge(Site::query()->where('server_id', $server->id)->pluck('id'))
                ->unique();
            $sites = Site::query()->whereIn('id', $siteIds)->orderBy('name')->get(['id', 'name', 'user_id']);
            $others = $sites->reject(fn (Site $site): bool => $site->user_id === $owner->id);

            $this->line("{$server->name} ({$server->provider}, {$server->status}): " . ($sites->isEmpty() ? 'no sites' : $sites->pluck('name')->implode(', ')));
            // An owned server with a recorded provider cost is invoiced each month, so say so before it happens.
            $this->line($server->monthly_cost_minor !== null && $server->provider_server_id !== null
                ? sprintf('  Once owned, it is invoiced monthly: its cost of %s %s plus the management fee.', number_format($server->monthly_cost_minor / 100, 2), strtoupper($server->cost_currency ?? 'EUR'))
                : '  Once owned, it is not invoiced: no provider cost is recorded for it.');
            if ($others->isNotEmpty()) {
                $refused++;
                $this->warn("  Skipped: also runs sites owned by other accounts ({$others->pluck('name')->implode(', ')}).");

                continue;
            }

            if ($this->option('apply')) {
                try {
                    $server->forceFill(['user_id' => $owner->id])->save();
                } catch (WorkspaceBillingException $e) {
                    $refused++;
                    $this->warn("  Skipped: {$e->getMessage()}");

                    continue;
                }
                $this->info("  Now owned by {$owner->email}.");
            } else {
                $this->line("  Would be owned by {$owner->email}.");
            }
        }

        if (! $this->option('apply')) {
            $this->comment('Nothing changed. Run again with --apply to make the change.');
        }

        return $refused > 0 ? self::FAILURE : self::SUCCESS;
    }
}
