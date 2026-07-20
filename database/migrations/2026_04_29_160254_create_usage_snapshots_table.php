<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Time-series storage / visits / bandwidth snapshots — one row per site per
 * day, written by the daily CollectUsageJob schedule. Powers the charts on
 * the site usage page.
 *
 * Kept separate from usage_records (which is updated in place as the rolling
 * current-month rollup driving warning/over_limit state). Snapshots are
 * append-only and never overwritten, so they're cheap to retain and prune
 * separately as the table grows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->timestamp('recorded_at');
            $table->unsignedBigInteger('db_size_bytes')->default(0);
            $table->unsignedBigInteger('files_size_bytes')->default(0);
            $table->unsignedBigInteger('solr_size_bytes')->default(0);
            $table->unsignedBigInteger('visits')->default(0);
            $table->unsignedBigInteger('bandwidth_bytes')->default(0);
            $table->timestamps();

            $table->index(['site_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_snapshots');
    }
};
