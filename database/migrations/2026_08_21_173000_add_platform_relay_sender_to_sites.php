<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->string('relay_from_address')->nullable()->after('email_sending_enabled');
            $table->string('relay_from_name')->nullable()->after('relay_from_address');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['relay_from_address', 'relay_from_name']);
        });
    }
};
