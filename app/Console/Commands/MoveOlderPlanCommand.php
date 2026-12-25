<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\WorkspaceBillingException;
use App\Models\User;
use App\Services\Billing\Workspaces\OlderPlanMove;
use Illuminate\Console\Command;

class MoveOlderPlanCommand extends Command
{
    protected $signature = 'lifna:move-older-plan
        {email? : One customer. Without it, everyone still on the per-site plan is listed}
        {--apply : Open the move for this customer, so they can start a workspace plan. Needs LIFNA_PLAN_MOVES_ENABLED and their recorded agreement}
        {--by= : Email of the admin doing it, for the record}';

    protected $description = 'Show what moving a per-site customer to a workspace plan would do. Changes nothing without --apply';

    public function handle(OlderPlanMove $moves): int
    {
        $email = $this->argument('email');
        if (! is_string($email) || $email === '') {
            if ($this->option('apply')) {
                $this->error('Name one customer. Customers are never moved in bulk.');

                return self::INVALID;
            }
            foreach ($moves->customers() as $user) {
                $this->show($moves, $user);
            }

            return self::SUCCESS;
        }
        $user = User::where('email', $email)->first();
        if (! $user instanceof User) {
            $this->error('No account has that email.');

            return self::FAILURE;
        }
        $this->show($moves, $user);
        if (! $this->option('apply')) {
            $this->info('Nothing was changed.');

            return self::SUCCESS;
        }
        $admin = User::where('email', $this->option('by'))->first();
        if (! $admin instanceof User || ! $admin->isAdmin()) {
            $this->error('Give --by with the email of a Lifna admin.');

            return self::INVALID;
        }
        try {
            $workspace = $moves->open($user, $admin);
        } catch (WorkspaceBillingException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("{$workspace->name()} can now start a workspace plan. The per-site plan carries on until they do.");

        return self::SUCCESS;
    }

    private function show(OlderPlanMove $moves, User $user): void
    {
        $preview = $moves->preview($user);
        $money = fn (?int $pence): string => $pence === null ? 'not known' : '£' . number_format($pence / 100, 2);
        $this->newLine();
        $this->line("<options=bold>Account {$user->id}, {$user->email}</>: {$money($preview['beforePence'])} a month now, {$money($preview['afterPence'])} after" . (app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? ', before VAT' : ''));
        foreach ($preview['steps'] as $step) {
            $this->line(($step['done'] ? '  done   ' : '  to do  ') . $step['title'] . ': ' . $step['detail']);
        }
    }
}
