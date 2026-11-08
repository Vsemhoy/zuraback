<?php

namespace Tests\Feature;

use App\Models\Scope;
use App\Models\Specification;
use App\Models\SpecificationItem;
use App\Models\SpecificationRevision;
use App\Models\SpecificationTaskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SpecificationCompositionTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): array
    {
        $owner = User::factory()->create();
        $scope = Scope::factory()->create(['owner_id' => $owner->id]);
        $document = Specification::factory()->create(['scope_id' => $scope->id, 'created_by' => $owner->id, 'visibility' => 'scope']);
        $this->actingAs($owner)->withHeaders(['Accept' => 'application/json', 'Content-Type' => 'application/json', 'X-App-Request' => 'Zuratax']);

        return [$document, "/api/scopes/{$scope->id}/specifications/{$document->id}", $scope];
    }

    private function master(array $ids = [], ?string $id = null): array
    {
        return ['id' => $id ?? (string) Str::ulid(), 'type' => 'master', 'item_ids' => $ids];
    }

    private function subpoints(array $ids = []): array
    {
        return ['id' => (string) Str::ulid(), 'type' => 'subpoints', 'item_ids' => $ids];
    }

    public function test_backfill_places_old_points_in_tree_order_without_changing_points_links_or_snapshots(): void
    {
        [$document, $url] = $this->workspace();
        $parent = SpecificationItem::factory()->for($document)->create(['sort_order' => 200, 'number' => 1]);
        $child = SpecificationItem::factory()->for($document)->create(['parent_id' => $parent->id, 'sort_order' => 900, 'number' => 2]);
        $first = SpecificationItem::factory()->for($document)->create(['sort_order' => 100, 'number' => 3]);
        $link = SpecificationTaskLink::factory()->for($child, 'item')->create();
        $oldSnapshot = ['format_version' => 1, 'items' => [['id' => $child->id]]];
        $version = SpecificationRevision::factory()->for($document)->create(['snapshot' => $oldSnapshot]);

        (require database_path('migrations/2026_11_08_170639_place_existing_specification_items.php'))->up();

        $this->assertSame([$this->master([$first->id, $parent->id, $child->id], $document->id)], $document->refresh()->composition);
        $this->assertSame($parent->id, $child->refresh()->parent_id);
        $this->assertSame(2, $child->number);
        $this->assertModelExists($link);
        $this->getJson("$url/versions/{$version->id}")->assertOk()->assertJsonPath('data.snapshot', $oldSnapshot);
    }

    public function test_cross_master_move_keeps_parent_acceptance_and_task_link(): void
    {
        [$document, $url] = $this->workspace();
        $parent = SpecificationItem::factory()->for($document)->create(['number' => 1]);
        $child = SpecificationItem::factory()->for($document)->create(['number' => 2, 'parent_id' => $parent->id, 'acceptance_status' => 'accepted', 'accepted_revision' => 1]);
        $link = SpecificationTaskLink::factory()->for($child, 'item')->create();
        $layout = [$this->master([$parent->id]), ['id' => (string) Str::ulid(), 'type' => 'divider'], $this->master([$child->id])];

        $this->putJson("$url/composition", ['revision' => 1, 'composition' => $layout])->assertOk()
            ->assertJsonPath('data.composition', $layout)->assertJsonPath('data.revision', 2);
        $this->assertSame($layout, $document->refresh()->composition);
        $this->assertDatabaseHas('specification_items', ['id' => $child->id, 'parent_id' => $parent->id, 'accepted_revision' => 1, 'acceptance_status' => 'accepted']);
        $this->assertModelExists($link);
    }

    public function test_layout_rejects_missing_duplicate_and_foreign_points_and_stale_revisions(): void
    {
        [$document, $url] = $this->workspace();
        $item = SpecificationItem::factory()->for($document)->create();
        $foreign = SpecificationItem::factory()->create();
        $layout = [$this->master([$item->id])];
        $this->putJson("$url/composition", ['revision' => 1, 'composition' => $layout])->assertOk();

        $this->putJson("$url/composition", ['revision' => 2, 'composition' => [$this->master()]])->assertUnprocessable()->assertJsonValidationErrors('composition');
        $this->putJson("$url/composition", ['revision' => 2, 'composition' => [$this->master([$item->id]), $this->master([$item->id])]])->assertUnprocessable();
        $this->putJson("$url/composition", ['revision' => 2, 'composition' => [$this->master([$foreign->id])]])->assertUnprocessable()->assertJsonValidationErrors('composition');
        $this->putJson("$url/composition", ['revision' => 2, 'composition' => []])->assertUnprocessable()->assertJsonValidationErrors('composition');
        $this->putJson("$url/composition", ['revision' => 1, 'composition' => $layout])->assertConflict();
        $this->assertSame($layout, $document->refresh()->composition);
        $this->assertSame(2, $document->revision);
    }

    public function test_unprivileged_member_cannot_recompose_even_when_assigned_to_a_point(): void
    {
        [$document, $url, $scope] = $this->workspace();
        $member = User::factory()->create();
        $scope->members()->create(['user_id' => $member->id, 'role' => 'observer', 'project_access_mode' => 'all',
            'permissions' => ['allow' => ['specifier.view', 'specifier.update'], 'deny' => []]]);
        $item = SpecificationItem::factory()->for($document)->create(['responsible_id' => $member->id]);

        $this->actingAs($member)->putJson("$url/composition", ['revision' => 1, 'composition' => [$this->master([$item->id])]])->assertForbidden();
        $this->assertNull($document->refresh()->composition);
    }

    public function test_new_points_enter_the_requested_master_and_branch_removal_cleans_placements(): void
    {
        [$document, $url] = $this->workspace();
        $layout = [$this->master(), $this->master()];
        $this->putJson("$url/composition", ['revision' => 1, 'composition' => $layout])->assertOk();

        $this->postJson("$url/items", ['revision' => 2, 'title' => 'Пункт', 'master_id' => (string) Str::ulid()])->assertUnprocessable()->assertJsonValidationErrors('master_id');
        $data = $this->postJson("$url/items", ['revision' => 2, 'title' => 'Пункт', 'master_id' => $layout[1]['id']])->assertCreated()->json('data');
        $item = $data['items'][0]['id'];
        $this->assertSame([], $data['composition'][0]['item_ids']);
        $this->assertSame([$item], $data['composition'][1]['item_ids']);

        $this->deleteJson("$url/items/$item", ['revision' => $data['revision']])->assertOk()->assertJsonPath('data.composition', $layout);
        $this->assertSoftDeleted('specification_items', ['id' => $item]);
    }

    public function test_approved_snapshot_freezes_layout_and_point_blocks(): void
    {
        [$document, $url] = $this->workspace();
        $item = SpecificationItem::factory()->for($document)->create(['acceptance_status' => 'accepted', 'accepted_revision' => 1]);
        $code = ['id' => (string) Str::ulid(), 'type' => 'code', 'text' => 'SELECT 1;'];
        $layout = [$this->master([$item->id])];

        $this->patchJson("$url/items/{$item->id}", ['revision' => 1, 'blocks' => [$code]])->assertOk()->assertJsonPath('data.items.0.acceptance_status', 'unchecked');
        $this->putJson("$url/composition", ['revision' => 2, 'composition' => $layout])->assertOk();
        $approved = $this->postJson("$url/approve", ['revision' => 3])->assertOk()->json('data');
        $this->putJson("$url/composition", ['revision' => 4, 'composition' => $layout])->assertUnprocessable();
        $this->getJson("$url/versions/{$approved['revisions'][0]['id']}")->assertOk()
            ->assertJsonPath('data.snapshot.composition', $layout)->assertJsonPath('data.snapshot.items.0.blocks', [$code]);
    }

    public function test_link_blocks_reject_executable_urls_and_master_blocks_cannot_nest_inside_points(): void
    {
        [$document, $url] = $this->workspace();
        $item = SpecificationItem::factory()->for($document)->create();
        $link = ['id' => (string) Str::ulid(), 'type' => 'link', 'url' => 'javascript:alert(1)'];

        $this->patchJson("$url/items/{$item->id}", ['revision' => 1, 'blocks' => [$link]])->assertUnprocessable()->assertJsonValidationErrors('blocks.0.url');
        $this->patchJson("$url/items/{$item->id}", ['revision' => 1, 'blocks' => [$this->master()]])->assertUnprocessable()->assertJsonValidationErrors('blocks.0.type');
        $this->assertNull($item->refresh()->blocks);
    }

    public function test_creates_a_direct_child_in_the_selected_subpoint_group(): void
    {
        [$document, $url] = $this->workspace();
        $parent = SpecificationItem::factory()->for($document)->create([
            'number' => 10, 'acceptance_status' => 'accepted', 'accepted_revision' => 1,
        ]);
        $first = $this->subpoints();
        $target = $this->subpoints();
        $parent->update(['blocks' => [$first, $target]]);

        $items = $this->postJson("$url/items", [
            'revision' => 1, 'title' => 'Новый подпункт', 'parent_id' => $parent->id, 'subpoints_group_id' => $target['id'],
        ])->assertCreated()->assertJsonPath('data.revision', 2)->json('data.items');

        $child = collect($items)->firstWhere('title', 'Новый подпункт');
        $this->assertSame($parent->id, $child['parent_id']);
        $target['item_ids'] = [$child['id']];
        $this->assertSame([$first, $target], $parent->refresh()->blocks);
        $this->assertSame(1, $parent->accepted_revision);
    }

    public function test_returns_422_without_creating_a_point_if_the_group_belongs_to_another_parent(): void
    {
        [$document, $url] = $this->workspace();
        $parent = SpecificationItem::factory()->for($document)->create(['number' => 10]);
        $group = $this->subpoints();
        $other = SpecificationItem::factory()->for($document)->create(['number' => 11, 'blocks' => [$group]]);

        $this->postJson("$url/items", [
            'revision' => 1, 'title' => 'Подпункт не создан', 'parent_id' => $parent->id, 'subpoints_group_id' => $group['id'],
        ])->assertUnprocessable()->assertJsonValidationErrors('subpoints_group_id');

        $this->assertSame(2, $document->items()->count());
        $this->assertSame(1, $document->refresh()->revision);
        $this->assertSame([$group], $other->refresh()->blocks);
    }

    public function test_returns_422_if_group_creation_has_no_parent_or_two_destinations(): void
    {
        [$document, $url] = $this->workspace();
        $group = $this->subpoints();
        $parent = SpecificationItem::factory()->for($document)->create(['blocks' => [$group]]);
        $payload = ['revision' => 1, 'title' => 'Подпункт не создан', 'subpoints_group_id' => $group['id']];

        $this->postJson("$url/items", $payload)->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->postJson("$url/items", $payload + ['parent_id' => $parent->id, 'master_id' => $document->id])
            ->assertUnprocessable()->assertJsonValidationErrors('subpoints_group_id');

        $this->assertSame(1, $document->items()->count());
    }

    public function test_grouping_direct_children_preserves_acceptance_identity_and_approved_layout(): void
    {
        [$document, $url] = $this->workspace();
        $text = ['id' => (string) Str::ulid(), 'type' => 'markdown', 'text' => 'Уже проверенный текст'];
        $parent = SpecificationItem::factory()->for($document)->create([
            'number' => 1, 'sort_order' => 100, 'blocks' => [$text], 'content_revision' => 1,
            'acceptance_status' => 'accepted', 'accepted_revision' => 1,
        ]);
        $children = SpecificationItem::factory()->for($document)->count(2)->sequence(['number' => 2], ['number' => 3])->create(['parent_id' => $parent->id]);
        $layout = [$this->subpoints([$children[1]->id]), $text, $this->subpoints()];
        $link = SpecificationTaskLink::factory()->for($children[1], 'item')->create();

        $this->patchJson("$url/items/{$parent->id}", ['revision' => 1, 'blocks' => $layout])->assertOk()->assertJsonPath('data.revision', 2);
        $this->assertSame($layout, $parent->refresh()->blocks);
        $this->assertSame('accepted', $parent->acceptance_status);
        $this->assertSame(1, $parent->content_revision);
        $this->assertSame(1, $parent->accepted_revision);
        $this->assertSame($parent->id, $children[1]->refresh()->parent_id);
        $this->assertModelExists($link);

        $version = $this->postJson("$url/approve", ['revision' => 2])->assertOk()->json('data.revisions.0.id');
        $this->patchJson("$url/items/{$parent->id}", ['revision' => 3, 'blocks' => [$text]])->assertUnprocessable();
        $items = $this->getJson("$url/versions/$version")->assertOk()->json('data.snapshot.items');
        $this->assertSame($layout, collect($items)->firstWhere('id', $parent->id)['blocks']);
    }

    public function test_subpoint_groups_reject_grandchildren_foreign_and_duplicate_placements(): void
    {
        [$document, $url] = $this->workspace();
        $parent = SpecificationItem::factory()->for($document)->create(['number' => 1]);
        $child = SpecificationItem::factory()->for($document)->create(['number' => 2, 'parent_id' => $parent->id]);
        $grandchild = SpecificationItem::factory()->for($document)->create(['number' => 3, 'parent_id' => $child->id]);
        $foreign = SpecificationItem::factory()->create();

        foreach ([$parent->id, $grandchild->id, $foreign->id] as $id) {
            $this->patchJson("$url/items/{$parent->id}", ['revision' => 1, 'blocks' => [$this->subpoints([$id])]])
                ->assertUnprocessable()->assertJsonValidationErrors('blocks');
        }
        $this->patchJson("$url/items/{$parent->id}", ['revision' => 1, 'blocks' => [$this->subpoints([$child->id]), $this->subpoints([$child->id])]])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.1.item_ids.0');
        $group = $this->subpoints();
        unset($group['item_ids']);
        $this->patchJson("$url/items/{$parent->id}", ['revision' => 1, 'blocks' => [$group]])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.0.item_ids');
        $this->assertNull($parent->refresh()->blocks);
    }

    public function test_deleting_and_reparenting_children_clear_old_placements(): void
    {
        [$document, $url] = $this->workspace();
        $parent = SpecificationItem::factory()->for($document)->create(['number' => 1]);
        [$moved, $reordered, $deleted] = SpecificationItem::factory()->for($document)->count(3)
            ->sequence(['number' => 2], ['number' => 3], ['number' => 4])->create(['parent_id' => $parent->id])->all();
        $group = $this->subpoints([$moved->id, $reordered->id, $deleted->id]);
        $parent->update(['blocks' => [$group]]);

        $this->patchJson("$url/items/{$moved->id}", ['revision' => 1, 'parent_id' => null])->assertOk();
        $this->assertSame([$reordered->id, $deleted->id], $parent->refresh()->blocks[0]['item_ids']);
        $this->putJson("$url/outline", ['revision' => 2, 'items' => [
            ['id' => $parent->id, 'parent_id' => null, 'sort_order' => 100],
            ['id' => $moved->id, 'parent_id' => $parent->id, 'sort_order' => 200],
            ['id' => $reordered->id, 'parent_id' => null, 'sort_order' => 300],
            ['id' => $deleted->id, 'parent_id' => $parent->id, 'sort_order' => 400],
        ]])->assertOk();
        $this->assertSame([$deleted->id], $parent->refresh()->blocks[0]['item_ids']);
        $this->deleteJson("$url/items/{$deleted->id}", ['revision' => 3])->assertOk();
        $this->assertSame([], $parent->refresh()->blocks[0]['item_ids']);
    }
}
