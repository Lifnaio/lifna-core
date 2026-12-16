<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Encrypted params carry file contents (composer.lock for a codebase sync), well past TEXT's 64 KB.
    public function up(): void
    {
        Schema::table('pod_jobs', function (Blueprint $table): void {
            $table->longText('params')->change();
        });
    }

    public function down(): void
    {
        Schema::table('pod_jobs', function (Blueprint $table): void {
            $table->text('params')->change();
        });
    }
};
