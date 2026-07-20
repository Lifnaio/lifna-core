<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            // For "new" sites, which Composer package to scaffold:
            //   drupal/cms                 → curated CMS distribution (default)
            //   drupal/recommended-project → bare Drupal core
            $table->string('drupal_package', 64)->default('drupal/cms')->after('drupal_version');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('drupal_package');
        });
    }
};
