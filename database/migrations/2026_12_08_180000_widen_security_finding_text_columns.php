<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Advisory feeds list every affected minor line (e.g. symfony/http-kernel), which overflows varchar(255).
    public function up(): void
    {
        Schema::table('security_findings', function (Blueprint $table): void {
            $table->text('title')->nullable()->change();
            $table->text('affected_versions')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('security_findings')->update([
            'title' => DB::raw('SUBSTR(title, 1, 255)'),
            'affected_versions' => DB::raw('SUBSTR(affected_versions, 1, 255)'),
        ]);
        Schema::table('security_findings', function (Blueprint $table): void {
            $table->string('title')->nullable()->change();
            $table->string('affected_versions')->nullable()->change();
        });
    }
};
