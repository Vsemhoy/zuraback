<?php

namespace App\Services;

use App\Models\Specification;
use App\Models\SpecificationItem;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class SpecificationComposition
{
    public function read(Specification $document, Collection $items): array
    {
        return $document->composition ?? [['id' => $document->id, 'type' => 'master', 'item_ids' => $this->outlineIds($items)]];
    }

    public function replace(Specification $document, array $blocks): void
    {
        $masters = array_filter($blocks, fn (array $block): bool => $block['type'] === 'master');
        $placed = array_merge([], ...array_values(array_column($masters, 'item_ids')));
        $current = $document->items()->pluck('id')->all();
        sort($current, SORT_STRING);
        sort($placed, SORT_STRING);
        if ($masters === [] || $current !== $placed) {
            throw ValidationException::withMessages(['composition' => 'Оставьте хотя бы одну группу подпунктов и разместите каждый пункт этого документа ровно один раз.']);
        }
        $document->update(['composition' => $blocks]);
    }

    public function placeNew(Specification $document, SpecificationItem $item, ?string $masterId): void
    {
        if ($document->composition === null && $masterId === null) {
            return;
        }
        $items = $document->items()->get(['id', 'parent_id', 'sort_order']);
        $blocks = $this->read($document, $items->reject(fn (SpecificationItem $row): bool => $row->id === $item->id));
        $target = null;
        foreach ($blocks as $index => $block) {
            if ($block['type'] !== 'master') {
                continue;
            }
            if ($masterId !== null) {
                if ($block['id'] === $masterId) {
                    $target = $index;
                    break;
                }

                continue;
            }
            $target ??= $index;
            if (in_array($item->parent_id, $block['item_ids'], true)) {
                $target = $index;
                break;
            }
        }
        if ($target === null) {
            throw ValidationException::withMessages(['master_id' => 'Группа подпунктов должна принадлежать этому документу.']);
        }
        $siblings = $blocks[$target]['item_ids'];
        $anchor = $item->parent_id;
        if ($anchor !== null && in_array($anchor, $siblings, true)) {
            $branch = [$anchor => true];
            $children = $items->groupBy('parent_id');
            $stack = [$anchor];
            while ($stack !== []) {
                foreach ($children->get(array_pop($stack), collect()) as $child) {
                    if (! isset($branch[$child->id])) {
                        $branch[$child->id] = true;
                        $stack[] = $child->id;
                    }
                }
            }
            $last = 0;
            foreach ($siblings as $index => $id) {
                if (isset($branch[$id])) {
                    $last = $index + 1;
                }
            }
            array_splice($siblings, $last, 0, [$item->id]);
        } else {
            $siblings[] = $item->id;
        }
        $blocks[$target]['item_ids'] = $siblings;
        $document->update(['composition' => $blocks]);
    }

    public function forget(Specification $document, array $ids): void
    {
        if ($document->composition === null) {
            return;
        }
        $document->update(['composition' => array_map(function (array $block) use ($ids): array {
            if ($block['type'] === 'master') {
                $block['item_ids'] = array_values(array_diff($block['item_ids'], $ids));
            }

            return $block;
        }, $document->composition)]);
    }

    public function placeNewSubpoint(Specification $document, SpecificationItem $item, string $groupId): void
    {
        $parent = $document->items()->whereKey($item->parent_id)->first(['id', 'blocks']);
        $blocks = $parent?->blocks ?? [];
        foreach ($blocks as $index => $block) {
            if ($block['type'] === 'subpoints' && $block['id'] === $groupId) {
                $blocks[$index]['item_ids'][] = $item->id;
                $parent->update(['blocks' => $blocks]);

                return;
            }
        }

        throw ValidationException::withMessages(['subpoints_group_id' => 'Группа подпунктов должна принадлежать выбранному родителю.']);
    }

    public function validatePointGroups(Specification $document, ?SpecificationItem $point, array $blocks): void
    {
        $groups = array_filter($blocks, fn (array $block): bool => $block['type'] === 'subpoints');
        $ids = array_merge([], ...array_column($groups, 'item_ids'));
        if ($ids === []) {
            return;
        }
        $children = $point ? $document->items()->where('parent_id', $point->id)->whereIn('id', $ids)->pluck('id')->all() : [];
        if (count($children) !== count($ids) || array_diff($ids, $children) !== []) {
            throw ValidationException::withMessages(['blocks' => 'В группу можно поместить только прямые подпункты этого пункта, каждый — не более одного раза.']);
        }
    }

    public function pointContentBlocks(array $blocks): array
    {
        return array_values(array_filter($blocks, fn (array $block): bool => $block['type'] !== 'subpoints'));
    }

    public function forgetPointPlacements(Specification $document, array $childrenByParent): void
    {
        if ($childrenByParent === []) {
            return;
        }
        $parents = $document->items()->whereIn('id', array_keys($childrenByParent))->whereNotNull('blocks')->get(['id', 'blocks']);
        foreach ($parents as $parent) {
            $blocks = array_map(function (array $block) use ($childrenByParent, $parent): array {
                if ($block['type'] === 'subpoints') {
                    $block['item_ids'] = array_values(array_diff($block['item_ids'], $childrenByParent[$parent->id]));
                }

                return $block;
            }, $parent->blocks);
            if ($blocks !== $parent->blocks) {
                $parent->update(['blocks' => $blocks]);
            }
        }
    }

    public function reflectOutlineOrder(Specification $document, Collection $items): void
    {
        if ($document->composition === null) {
            return;
        }
        $rank = array_flip($this->outlineIds($items));
        $document->update(['composition' => array_map(function (array $block) use ($rank): array {
            if ($block['type'] === 'master') {
                usort($block['item_ids'], fn (string $left, string $right): int => $rank[$left] <=> $rank[$right]);
            }

            return $block;
        }, $document->composition)]);
    }

    private function outlineIds(Collection $items): array
    {
        $sorted = $items->sortBy([['sort_order', 'asc'], ['id', 'asc']]);
        $known = $sorted->keyBy('id');
        $children = $sorted->groupBy(fn (SpecificationItem $item) => $known->has($item->parent_id ?? '') ? $item->parent_id : '');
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

        return array_values(array_unique([...array_keys($placed), ...$sorted->pluck('id')->all()]));
    }
}
