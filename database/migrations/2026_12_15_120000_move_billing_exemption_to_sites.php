<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sites used to inherit "no billing" from their owner at read time, so
        // make every exempt owner's sites exempt in their own right before the flag goes.
        DB::table('sites')
            ->whereIn('user_id', DB::table('users')->where('billing_exempt', true)->select('id'))
            ->where('billing_status', '!=', 'exempt')
            ->update([
                'billing_status' => 'exempt',
                'billing_started_at' => null,
                'payment_failed_at' => null,
            ]);

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('billing_exempt');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('billing_exempt')->default(false)->after('blocked_at');
        });
    }
};
