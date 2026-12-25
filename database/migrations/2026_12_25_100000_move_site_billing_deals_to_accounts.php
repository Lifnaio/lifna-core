<?php

declare(strict_types=1);

use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const string MOVED = 'Moved from their sites: ';

    /**
     * Free billing and discounts belong to a person or a team. An account's site deals only move when nobody's bill
     * changes: any that would make a paying site cheaper or a free one dearer stay put, for an admin to settle under
     * Billing deals.
     */
    public function up(): void
    {
        $siteDeals = $this->activeDeals((new Site)->getMorphClass())->get()->keyBy('dealable_id');
        $sites = DB::table('sites')->whereNull('deleted_at')->whereIn('id', $siteDeals->keys())->get(['id', 'team_id', 'user_id']);

        foreach ($sites->groupBy(fn (object $site): string => $site->team_id !== null ? "team-{$site->team_id}" : "user-{$site->user_id}") as $owned) {
            $teamId = $owned->first()->team_id;
            $userId = $owned->first()->user_id;
            if ($teamId === null && $userId === null) {
                continue;
            }
            DB::transaction(fn () => $this->move($siteDeals->only($owned->pluck('id')->all()), $teamId, $userId));
        }
    }

    public function down(): void
    {
        DB::table('billing_deals')->where('reason', 'like', self::MOVED . '%')->orderBy('id')->get()->each(function (object $deal): void {
            $column = $deal->dealable_type === (new Team)->getMorphClass() ? 'team_id' : 'user_id';
            DB::table('billing_deals')
                ->where('dealable_type', (new Site)->getMorphClass())
                ->whereIn('dealable_id', DB::table('sites')->where($column, $deal->dealable_id)->select('id'))
                ->where('ended_at', $deal->created_at)->whereNull('ended_by_id')
                ->update(['ended_at' => null]);
            DB::table('billing_deals')->where('id', $deal->id)->delete();
        });
    }

    /** @param  Collection<int, object>  $siteDeals  one account's, keyed by site */
    private function move(Collection $siteDeals, ?int $teamId, ?int $userId): void
    {
        $now = now()->startOfSecond();
        $terms = $siteDeals->first();
        if ($siteDeals->unique(fn (object $deal): string => implode('|', [$deal->kind, $deal->percent_off, $deal->amount_off_pence, $deal->ends_at]))->count() > 1) {
            return;
        }

        $account = $teamId !== null
            ? ['dealable_type' => (new Team)->getMorphClass(), 'dealable_id' => $teamId]
            : ['dealable_type' => (new User)->getMorphClass(), 'dealable_id' => $userId];
        $existing = $this->activeDeals($account['dealable_type'])->where('dealable_id', $account['dealable_id'])->first();

        if ($existing !== null) {
            $same = $existing->kind === $terms->kind && $existing->percent_off === $terms->percent_off && $existing->amount_off_pence === $terms->amount_off_pence;
            $lastsAsLong = $existing->ends_at === null || ($terms->ends_at !== null && $existing->ends_at >= $terms->ends_at);
            if (! $same || ! $lastsAsLong) {
                return;
            }
        } else {
            if ($this->accountIsPaying($siteDeals->keys(), $teamId, $userId)) {
                return;
            }
            DB::table('billing_deals')->insert([
                ...$account,
                'kind' => $terms->kind,
                'percent_off' => $terms->percent_off,
                'amount_off_pence' => $terms->amount_off_pence,
                'reason' => mb_substr(self::MOVED . $terms->reason, 0, 500),
                'created_by_id' => $terms->created_by_id,
                'ends_at' => $terms->ends_at,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if ($terms->kind === 'free') {
            // Otherwise a site still on its trial would be asked for a card when that ends, on an account that is free.
            $trials = DB::table('sites')->where('billing_status', 'free')
                ->when($teamId !== null, fn ($query) => $query->where('team_id', $teamId), fn ($query) => $query->where('user_id', $userId)->whereNull('team_id'));
            (clone $trials)->where('status', 'billing_required')->update(['status' => 'active']);
            $trials->update(['billing_status' => 'exempt']);
        }

        DB::table('billing_deals')->whereIn('id', $siteDeals->pluck('id'))->update(['ended_at' => $now, 'updated_at' => $now]);
    }

    /** @param  Collection<int, int>  $coveredSiteIds */
    private function accountIsPaying(Collection $coveredSiteIds, ?int $teamId, ?int $userId): bool
    {
        $column = $teamId !== null ? 'team_id' : 'user_id';
        $id = $teamId ?? $userId;
        if (DB::table('sites')->where($column, $id)->whereNull('deleted_at')
            ->whereNotIn('id', $coveredSiteIds)->whereNotIn('billing_status', ['free', 'exempt', 'server'])->exists()) {
            return true;
        }

        return DB::table('workspace_subscriptions')->whereNotNull('stripe_subscription_id')->whereNull('ended_at')
            ->whereIn('workspace_id', DB::table('workspaces')->where($column, $id)->select('id'))->exists();
    }

    private function activeDeals(string $type): Illuminate\Database\Query\Builder
    {
        return DB::table('billing_deals')->where('dealable_type', $type)->whereNull('ended_at')
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))->orderBy('id');
    }
};
