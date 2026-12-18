<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('security_audits', function (Blueprint $table): void {
            $table->json('javascript_result')->nullable()->after('result');
            $table->text('javascript_failure')->nullable()->after('javascript_result');
        });
    }

    public function down(): void
    {
        Schema::table('security_audits', function (Blueprint $table): void {
            $table->dropColumn(['javascript_result', 'javascript_failure']);
        });
    }
};
