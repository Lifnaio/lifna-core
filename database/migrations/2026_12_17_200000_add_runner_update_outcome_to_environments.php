<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->string('runner_update_outcome', 32)->nullable()->after('health_message');
            $table->text('runner_update_message')->nullable()->after('runner_update_outcome');
            $table->timestamp('runner_update_at')->nullable()->after('runner_update_message');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn(['runner_update_outcome', 'runner_update_message', 'runner_update_at']);
        });
    }
};
