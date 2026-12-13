<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            // Null means "use Lifna's Drupal defaults", so existing environments deploy exactly as before.
            $table->text('build_commands')->nullable()->after('deploy_mode');
            $table->text('deploy_commands')->nullable()->after('build_commands');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn(['build_commands', 'deploy_commands']);
        });
    }
};
