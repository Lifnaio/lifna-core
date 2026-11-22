<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('sites')
            ->whereNull('db_root_password')
            ->orderBy('id')
            ->select(['id'])
            ->chunkById(100, function ($sites): void {
                foreach ($sites as $site) {
                    DB::table('sites')
                        ->where('id', $site->id)
                        ->whereNull('db_root_password')
                        ->update(['db_root_password' => Crypt::encryptString(bin2hex(random_bytes(24)))]);
                }
            });

        DB::table('sites')
            ->where(function ($query): void {
                $query->whereNull('db_driver')
                    ->orWhere('db_driver', 'sqlite');
            })
            ->update(['db_driver' => 'mariadb']);

        DB::table('environments')
            ->orderBy('id')
            ->select(['id', 'slug', 'db_name', 'db_user', 'db_password'])
            ->chunkById(100, function ($environments): void {
                foreach ($environments as $environment) {
                    $slug = preg_replace('/[^a-z0-9_]/', '_', (string) $environment->slug);

                    DB::table('environments')
                        ->where('id', $environment->id)
                        ->update([
                            'db_name' => $environment->db_name ?: 'drupal_' . $slug,
                            'db_user' => $environment->db_user ?: 'drupal_' . substr($slug, 0, 14),
                            'db_password' => $environment->db_password ?: Crypt::encryptString(bin2hex(random_bytes(20))),
                        ]);
                }
            });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites ALTER db_driver SET DEFAULT 'mariadb'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites ALTER db_driver SET DEFAULT 'sqlite'");
        }
    }
};
