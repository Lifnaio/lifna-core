<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->decimal('management_fee_percent', 5, 2)->nullable();
            $table->unsignedInteger('management_fee_minimum_pence')->nullable();
            $table->decimal('cover_margin_percent', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['management_fee_percent', 'management_fee_minimum_pence', 'cover_margin_percent']);
        });
    }
};
