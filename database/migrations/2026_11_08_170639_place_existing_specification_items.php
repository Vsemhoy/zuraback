<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('specifications')->whereNull('composition')->select('id')->chunkById(100, function (Collection $documents): void {
            $items = DB::table('specification_items')->whereIn('specification_id', $documents->pluck('id'))
                ->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'specification_id', 'parent_id'])->groupBy('specification_id');
            foreach ($documents as $document) {
                $rows = $items->get($document->id, collect());
                $known = $rows->keyBy('id');
                $children = $rows->groupBy(fn (object $item) => $known->has($item->parent_id ?? '') ? $item->parent_id : '');
                $stack = array_reverse($children->get('', collect())->pluck('id')->all());
                $placed = [];
                while ($stack !== []) {
                    $id = array_pop($stack);
                    if (isset($placed[$id])) {
                        continue;
                    }
                    $placed[$id] = true;
                    array_push($stack, ...array_reverse($children->get($id, collect())->pluck('id')->all()));
                }
                $ids = array_values(array_unique([...array_keys($placed), ...$rows->pluck('id')->all()]));
                DB::table('specifications')->where('id', $document->id)->whereNull('composition')->update([
                    'composition' => json_encode([['id' => $document->id, 'type' => 'master', 'item_ids' => $ids]], JSON_THROW_ON_ERROR),
                ]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Backfill is additive; do not erase edited compositions on a data-only rollback.
    }
};
