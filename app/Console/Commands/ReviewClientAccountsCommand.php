<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Agency;
use Illuminate\Console\Command;

class ReviewClientAccountsCommand extends Command
{
    protected $signature = 'lifna:client-accounts';

    protected $description = 'List the older agency client accounts and who can reach what. Changes nothing';

    public function handle(): int
    {
        $agencies = Agency::with(['owner', 'memberships.user', 'sites.user'])->withCount('clientTasks')->orderBy('id')->get();
        if ($agencies->isEmpty()) {
            $this->info('There are no client accounts.');

            return self::SUCCESS;
        }
        foreach ($agencies as $agency) {
            $this->newLine();
            $this->line("<options=bold>Agency {$agency->id}</>, owned by account {$agency->owner_id}: {$agency->client_tasks_count} tasks, payout balance £{$agency->payout_balance}");
            $this->table(['Person', 'Role in the agency'], $agency->memberships->map(fn ($member): array => ["Account {$member->user_id}", $member->role])->all());
            $this->table(['Site', 'Held by', 'In a team', 'Billing', 'Client price set'], $agency->sites->map(fn ($site): array => [
                $site->slug, "Account {$site->user_id}", $site->team_id === null ? 'No' : "Team {$site->team_id}", $site->billing_status, $site->agency_markup ? 'Yes' : 'No',
            ])->all());
        }

        return self::SUCCESS;
    }
}
