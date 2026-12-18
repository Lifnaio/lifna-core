<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_export_requests', function (Blueprint $table): void {
            $table->text('failure_reason')->nullable()->after('stage');
        });
    }

    public function down(): void
    {
        Schema::table('data_export_requests', function (Blueprint $table): void {
            $table->dropColumn('failure_reason');
        });
    }
};
