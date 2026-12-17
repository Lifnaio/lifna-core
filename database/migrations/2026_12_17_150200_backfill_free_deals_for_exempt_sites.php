<?php

use App\Models\Site;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Free sites are now driven by billing deals, so each site already marked free needs one,
        // or the next sync would put it back on standard billing.
        $now = now();
        DB::table('sites')
            ->where('billing_status', 'exempt')
            ->whereNotExists(fn ($query) => $query->from('billing_deals')
                ->whereColumn('billing_deals.dealable_id', 'sites.id')
                ->where('billing_deals.dealable_type', (new Site)->getMorphClass())
                ->whereNull('billing_deals.ended_at'))
            ->orderBy('id')
            ->each(function (object $site) use ($now): void {
                DB::table('billing_deals')->insert([
                    'dealable_type' => (new Site)->getMorphClass(),
                    'dealable_id' => $site->id,
                    'kind' => 'free',
                    'reason' => 'Marked free before billing deals existed',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
    }

    public function down(): void
    {
        DB::table('billing_deals')->where('reason', 'Marked free before billing deals existed')->delete();
    }
};
