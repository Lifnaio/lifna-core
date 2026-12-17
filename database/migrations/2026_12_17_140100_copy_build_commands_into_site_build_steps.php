<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Turns the old one-command-per-row build steps into one script per environment type. Each row
 * becomes a "# name" comment and its command; disabled rows are kept as commented-out lines so
 * nothing is lost. The build_commands table is left in place so this can be rolled back.
 */
return new class extends Migration
{
    private const array TYPES = ['production', 'development', 'preview'];

    public function up(): void
    {
        $siteIds = DB::table('build_commands')->distinct()->pluck('site_id');

        foreach ($siteIds as $siteId) {
            $blocks = array_fill_keys(self::TYPES, []);
            $rows = DB::table('build_commands')->where('site_id', $siteId)->orderBy('order')->orderBy('id')->get();

            foreach ($rows as $row) {
                $decoded = is_string($row->environments) ? json_decode($row->environments, true) : null;
                $listed = is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
                $types = $listed === [] ? self::TYPES : array_values(array_intersect(self::TYPES, $listed));
                // Rows that only named types which no longer exist never ran; keep them, commented out.
                $enabled = (bool) $row->enabled && $types !== [];
                $types = $types === [] ? ['production'] : $types;

                $block = '# ' . trim(preg_replace('/\R/', ' ', (string) $row->name) ?? '') . ($enabled ? '' : ' (disabled)') . "\n"
                    . ($enabled ? '' : '# ') . trim(preg_replace('/\R/', ' ', (string) $row->command) ?? '');

                foreach ($types as $type) {
                    $blocks[$type][] = $block;
                }
            }

            $scripts = array_filter(array_map(fn (array $parts): string => implode("\n\n", $parts), $blocks), fn (string $script): bool => $script !== '');
            if ($scripts === []) {
                continue;
            }

            DB::table('sites')->where('id', $siteId)->whereNull('build_steps')->update(['build_steps' => json_encode($scripts)]);
        }
    }

    public function down(): void
    {
        DB::table('sites')->update(['build_steps' => null]);
    }
};
