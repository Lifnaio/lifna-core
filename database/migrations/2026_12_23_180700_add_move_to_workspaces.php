<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            // Set while a customer on the older per-site plan is being moved here, and cleared once their new plan starts.
            $table->foreignId('moving_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('plan_starts_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('moving_user_id');
            $table->dropColumn('plan_starts_at');
        });
    }
};
