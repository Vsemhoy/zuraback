<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $pairs = ['request' => ['Task', 'Заявка'], 'action' => ['Action', 'Действие'], 'event' => ['Event', 'Событие'],
                'state' => ['State', 'Состояние'], 'note' => ['Note', 'Заметка'], 'synopsis' => ['Synopsis', 'Конспект']];
            foreach (DB::table('scopes')->orderBy('id')->lockForUpdate()->pluck('id') as $scope) {
                foreach ($pairs as $code => [$english, $russian]) {
                    $rows = DB::table('event_types')->where('scope_id', $scope)->orderBy('id')->lockForUpdate()->get()
                        ->filter(fn ($row) => in_array(mb_strtolower(trim($row->name)), [mb_strtolower($english), mb_strtolower($russian)], true));
                    if ($rows->isEmpty()) {
                        continue;
                    }
                    $target = $rows->first(fn ($row) => mb_strtolower(trim($row->name)) === mb_strtolower($english)) ?? $rows->first();
                    $default = $rows->contains(fn ($row) => (bool) $row->is_default);
                    foreach ($rows as $row) {
                        if ($row->id === $target->id) {
                            continue;
                        }
                        // Query builder deliberately includes archived/soft-deleted events.
                        DB::table('events')->where('scope_id', $scope)->where('type_id', $row->id)->update(['type_id' => $target->id]);
                        if (Schema::hasTable('legacy_import_records')) {
                            $oldMap = DB::table('legacy_import_records')->where('target_type', 'event_type')->where('target_id', $row->id)->first();
                            $newMap = DB::table('legacy_import_records')->where('target_type', 'event_type')->where('target_id', $target->id)->first();
                            if ($oldMap && $newMap) {
                                throw new RuntimeException('Two imported Eventor types require explicit import-map reconciliation.');
                            }
                            if ($oldMap) {
                                DB::table('legacy_import_records')->where('id', $oldMap->id)->update(['target_id' => $target->id]);
                            }
                        }
                        DB::table('event_types')->where('id', $row->id)->delete();
                    }
                    $patch = ['name' => $english, 'is_default' => $default, 'updated_at' => now()];
                    if (! DB::table('event_types')->where('scope_id', $scope)->where('code', $code)->where('id', '!=', $target->id)->exists()) {
                        $patch['code'] = $code;
                    }
                    DB::table('event_types')->where('id', $target->id)->update($patch);
                }
            }
        });
    }

    public function down(): void
    {
        // Forward-only reconciliation: recreating aliases cannot reconstruct original assignments.
    }
};
