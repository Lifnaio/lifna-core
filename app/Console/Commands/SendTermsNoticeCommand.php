<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ConsentRecord;
use App\Models\User;
use App\Notifications\TermsUpdatedNotification;
use App\Services\Legal\TermsAcceptance;
use Illuminate\Console\Command;

class SendTermsNoticeCommand extends Command
{
    protected $signature = 'lifna:terms-notice {--send : Send the emails. Without it, only count them.}';

    protected $description = 'Email customers who have not agreed to the current terms, once per version';

    public function handle(TermsAcceptance $terms): int
    {
        $version = $terms->version();
        $deadline = $terms->deadline();
        $told = ConsentRecord::query()->where('type', 'terms_notice')->where('version', $version)->pluck('user_id');
        $users = User::query()->whereNull('blocked_at')->whereNotIn('id', $told)->get()->filter($terms->isOutstanding(...));

        $this->line("Terms {$version}, to be accepted by {$deadline->toDateString()} (" . max(0, (int) now()->startOfDay()->diffInDays($deadline)) . ' days from today).');
        if (! $this->option('send')) {
            $this->info("{$users->count()} customer(s) would be emailed. Add --send to email them.");

            return self::SUCCESS;
        }

        foreach ($users as $user) {
            $user->consentRecords()->create(['type' => 'terms_notice', 'version' => $version, 'accepted' => false]);
            $user->notify(new TermsUpdatedNotification($deadline));
        }
        $this->info("Emailed {$users->count()} customer(s).");

        return self::SUCCESS;
    }
}
