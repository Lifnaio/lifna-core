<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('pilot_events')->where('type', 'advisories_already_covered')->whereNotNull('pilot_task_id')->orderBy('id')
            ->each(function (object $event): void {
                if (! preg_match('/^(\d+ advisor(?:y|ies)) found by this audit (?:is|are) already being handled by run #(\d+)\.$/', (string) $event->message, $matches)
                    || (int) $matches[2] !== (int) $event->pilot_task_id) {
                    return;
                }

                DB::table('pilot_events')->where('id', $event->id)->update(['message' => "A new audit found {$matches[1]} that this run already covers."]);
            });
    }

    public function down(): void
    {
        DB::table('pilot_events')->where('type', 'advisories_already_covered')->whereNotNull('pilot_task_id')->orderBy('id')
            ->each(function (object $event): void {
                if (! preg_match('/^A new audit found ((\d+) advisor(?:y|ies)) that this run already covers\.$/', (string) $event->message, $matches)) {
                    return;
                }

                $verb = (int) $matches[2] === 1 ? 'is' : 'are';
                DB::table('pilot_events')->where('id', $event->id)
                    ->update(['message' => "{$matches[1]} found by this audit {$verb} already being handled by run #{$event->pilot_task_id}."]);
            });
    }
};
