<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Project;
use App\Models\Scope;
use App\Models\Specification;
use App\Models\SpecificationItem;
use App\Models\SpecificationRevision;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SpecificationApiTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): array
    {
        $owner = User::factory()->create();
        $scope = Scope::factory()->create(['owner_id' => $owner->id]);
        $this->actingAs($owner)->withHeaders(['Accept' => 'application/json', 'Content-Type' => 'application/json', 'X-App-Request' => 'Zuratax']);

        return [$owner, $scope, "/api/scopes/{$scope->id}/specifications"];
    }

    private function document(string $base, array $extra = []): array
    {
        return $this->postJson($base, ['title' => 'Проверяемая спецификация', 'visibility' => 'scope', ...$extra])->assertCreated()->json('data');
    }

    private function item(string $base, array $document, array $extra = []): array
    {
        return $this->postJson("$base/{$document['id']}/items", ['revision' => $document['revision'], 'title' => 'Выбор получателей', ...$extra])->assertCreated()->json('data');
    }

    public function test_private_defaults_and_ordinary_roles_receive_no_automatic_new_access(): void
    {
        [$owner, $scope, $base] = $this->workspace();
        $document = $this->postJson($base, ['title' => 'Личная спецификация'])->assertCreated()->assertJsonPath('data.visibility', 'private')->json('data');
        $this->assertDatabaseHas('specifications', ['id' => $document['id'], 'created_by' => $owner->id, 'visibility' => 'private']);
        $member = User::factory()->create();
        $scope->members()->create(['user_id' => $member->id, 'role' => 'member', 'project_access_mode' => 'all']);
        $this->actingAs($member)->getJson($base)->assertForbidden();
        $scope->members()->where('user_id', $member->id)->update(['permissions' => ['allow' => ['specifier.view'], 'deny' => []]]);
        $this->getJson($base)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$base/{$document['id']}")->assertNotFound();
    }

    public function test_outline_renumbering_preserves_stable_ids_and_rejects_cycles_and_stale_writes(): void
    {
        [, , $base] = $this->workspace();
        $document = $this->document($base);
        $document = $this->item($base, $document, ['title' => 'Глава', 'kind' => 'section']);
        $parent = $document['items'][0];
        $document = $this->item($base, $document, ['parent_id' => $parent['id']]);
        $child = collect($document['items'])->firstWhere('parent_id', $parent['id']);
        $oldRevision = $document['revision'];
        $rows = [['id' => $parent['id'], 'parent_id' => null, 'sort_order' => 2000], ['id' => $child['id'], 'parent_id' => null, 'sort_order' => 1000]];
        $updated = $this->putJson("$base/{$document['id']}/outline", ['revision' => $oldRevision, 'items' => $rows])->assertOk()->json('data');
        $this->assertSame($child['number'], collect($updated['items'])->firstWhere('id', $child['id'])['number']);
        $this->patchJson("$base/{$document['id']}/items/{$child['id']}", ['revision' => $oldRevision, 'title' => 'Lost edit'])->assertConflict();
        $this->assertDatabaseMissing('specification_items', ['id' => $child['id'], 'title' => 'Lost edit']);
        $rows[0]['parent_id'] = $child['id'];
        $rows[1]['parent_id'] = $parent['id'];
        $this->putJson("$base/{$document['id']}/outline", ['revision' => $updated['revision'], 'items' => $rows])->assertUnprocessable();
        $this->assertDatabaseHas('specification_items', ['id' => $parent['id'], 'parent_id' => null]);
    }

    public function test_acceptance_is_for_a_saved_content_revision_and_document_snapshots_are_immutable(): void
    {
        [$owner, , $base] = $this->workspace();
        $document = $this->item($base, $this->document($base), ['content' => '# Поведение', 'acceptance_criteria' => ['Два адреса выбираются']]);
        $item = $document['items'][0];
        $document = $this->patchJson("$base/{$document['id']}/items/{$item['id']}", ['revision' => $document['revision'], 'acceptance_status' => 'accepted', 'acceptance_note' => 'Проверено по сценарию'])->assertOk()
            ->assertJsonPath('data.items.0.accepted_revision', 1)->assertJsonPath('data.items.0.implementation_status', 'todo')->json('data');
        $document = $this->postJson("$base/{$document['id']}/approve", ['revision' => $document['revision']])->assertOk()->assertJsonPath('data.status', 'approved')->json('data');
        $snapshot = $this->getJson("$base/{$document['id']}/versions/{$document['revisions'][0]['id']}")->assertOk()->assertJsonPath('data.snapshot.items.0.content', '# Поведение')->json('data');
        $this->patchJson("$base/{$document['id']}/items/{$item['id']}", ['revision' => $document['revision'], 'content' => 'Незаметная подмена'])->assertUnprocessable();
        $document = $this->postJson("$base/{$document['id']}/revise", ['revision' => $document['revision']])->assertOk()->json('data');
        $this->patchJson("$base/{$document['id']}/items/{$item['id']}", ['revision' => $document['revision'], 'content' => 'Новая редакция'])->assertOk()->assertJsonPath('data.items.0.acceptance_status', 'unchecked')->assertJsonPath('data.items.0.content_revision', 2);
        $this->assertSame($snapshot['snapshot'], SpecificationRevision::query()->findOrFail($snapshot['id'])->snapshot);
        $this->assertDatabaseHas('activity_logs', ['subject_id' => $item['id'], 'actor_id' => $owner->id, 'action' => 'specifier.item_updated']);
    }

    public function test_responsible_agent_and_native_task_creation_preserve_project_delegation_and_retry_identity(): void
    {
        [$owner, $scope, $base] = $this->workspace();
        $project = Project::factory()->create(['scope_id' => $scope->id, 'created_by' => $owner->id, 'key' => 'SPX', 'visibility' => 'scope']);
        $agent = User::factory()->agent()->create(['created_by' => $owner->id]);
        $scope->members()->create(['user_id' => $agent->id, 'role' => 'observer', 'project_access_mode' => 'all', 'permissions' => ['allow' => ['specifier.view', 'specifier.update', 'task.view'], 'deny' => []]]);
        $document = $this->document($base, ['project_id' => $project->id]);
        $document = $this->item($base, $document, ['responsible_id' => $agent->id, 'content' => 'Исходное требование']);
        $item = $document['items'][0];
        $payload = ['revision' => $document['revision'], 'idempotency_key' => (string) Str::uuid(), 'title' => 'Реализовать выбор'];
        $url = "$base/{$document['id']}/items/{$item['id']}/tasks";
        $result = $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.task.project.id', $project->id)->json('data');
        $this->assertDatabaseHas('tasks', ['id' => $result['task']['id'], 'project_id' => $project->id, 'delegated_agent_id' => $agent->id, 'is_agent_delegatable' => true, 'parent_id' => null]);
        $again = $this->postJson($url, $payload)->assertOk()->json('data.task.id');
        $this->assertSame($result['task']['id'], $again);
        $this->assertDatabaseCount('tasks', 1);
        $this->postJson($url, [...$payload, 'title' => 'Другое задание'])->assertConflict();
        Task::query()->findOrFail($again)->update(['status' => 'done']);
        $this->getJson("$base/{$document['id']}")->assertOk()->assertJsonPath('data.items.0.acceptance_status', 'unchecked');
    }

    public function test_agent_needs_token_and_account_capability_and_cannot_accept_its_own_item_with_update_only(): void
    {
        [$owner, $scope, $base] = $this->workspace();
        $agent = User::factory()->agent()->create(['created_by' => $owner->id]);
        $scope->members()->create(['user_id' => $agent->id, 'role' => 'observer', 'project_access_mode' => 'all', 'permissions' => ['allow' => ['specifier.view', 'specifier.update'], 'deny' => []]]);
        $document = $this->item($base, $this->document($base), ['responsible_id' => $agent->id]);
        $agentBase = str_replace('/api/scopes/', '/api/agent/scopes/', $base);
        Sanctum::actingAs($agent, ['specifier.view', 'specifier.update']);
        $this->getJson("$agentBase/{$document['id']}")->assertOk();
        $this->patchJson("$agentBase/{$document['id']}/items/{$document['items'][0]['id']}", ['revision' => $document['revision'], 'acceptance_status' => 'accepted', 'acceptance_note' => 'Self approval'])->assertForbidden();
        $this->assertDatabaseHas('specification_items', ['id' => $document['items'][0]['id'], 'acceptance_status' => 'unchecked']);
        Sanctum::actingAs($agent, ['task.view']);
        $this->getJson("$agentBase/{$document['id']}")->assertForbidden();
    }

    public function test_foreign_scope_items_and_module_disable_are_rejected_without_changes(): void
    {
        [$owner, $scope, $base] = $this->workspace();
        $document = $this->document($base);
        $foreignDocument = Specification::factory()->create();
        $foreign = SpecificationItem::factory()->create(['specification_id' => $foreignDocument->id]);
        $this->patchJson("$base/{$document['id']}/items/{$foreign->id}", ['revision' => $document['revision'], 'title' => 'Cross scope'])->assertNotFound();
        $this->getJson("$base/{$foreignDocument->id}")->assertNotFound();
        $this->assertDatabaseMissing('specification_items', ['id' => $foreign->id, 'title' => 'Cross scope']);
        $scope->update(['settings' => ['modules' => ['enabled' => ['specifier' => false]]]]);
        $this->getJson("$base/{$document['id']}")->assertForbidden()->assertJsonPath('code', 'module_disabled');
    }

    public function test_comments_allow_one_reply_level_and_soft_deletion_never_deletes_linked_tasks(): void
    {
        [$owner, $scope, $base] = $this->workspace();
        $document = $this->item($base, $this->document($base));
        $item = $document['items'][0];
        $url = "$base/{$document['id']}/items/{$item['id']}";
        $task = Task::factory()->create(['scope_id' => $scope->id, 'created_by' => $owner->id, 'project_id' => null]);
        $document = $this->postJson("$url/task-links", ['revision' => $document['revision'], 'task_id' => $task->id])->assertOk()->json('data');
        $document = $this->postJson("$url/comments", ['revision' => $document['revision'], 'content' => 'Вопрос'])->assertOk()->json('data');
        $comment = Comment::query()->where('commentable_id', $item['id'])->firstOrFail();
        $document = $this->postJson("$url/comments", ['revision' => $document['revision'], 'content' => 'Ответ', 'parent_id' => $comment->id])->assertOk()->json('data');
        $reply = Comment::query()->where('parent_id', $comment->id)->firstOrFail();
        $this->postJson("$url/comments", ['revision' => $document['revision'], 'content' => 'Лишний уровень', 'parent_id' => $reply->id])->assertUnprocessable();
        $this->getJson("$url/comments")->assertOk()->assertJsonCount(2, 'data');
        $this->deleteJson("$url/comments/{$comment->id}", ['revision' => $document['revision']])->assertOk();
        $this->assertSoftDeleted($comment);
        $this->assertSoftDeleted($reply);
        $current = $this->getJson("$base/{$document['id']}")->json('data');
        $this->deleteJson("$base/{$document['id']}", ['revision' => $current['revision']])->assertNoContent();
        $this->assertSoftDeleted('specifications', ['id' => $document['id']]);
        $this->assertModelExists($task);
        $this->getJson("$base/{$document['id']}")->assertNotFound();
    }

    public function test_assigned_member_can_patch_own_item_without_wiping_content_or_reading_hidden_tasks(): void
    {
        [$owner, $scope, $base] = $this->workspace();
        $member = User::factory()->create();
        $scope->members()->create(['user_id' => $member->id, 'role' => 'observer', 'project_access_mode' => 'all',
            'permissions' => ['allow' => ['specifier.view', 'specifier.update'], 'deny' => ['task.view']]]);
        $document = $this->item($base, $this->document($base), ['responsible_id' => $member->id,
            'content' => 'Не терять определение', 'acceptance_criteria' => ['Проверить результат']]);
        $own = $document['items'][0];
        $document = $this->item($base, $document, ['title' => 'Чужой пункт']);
        $other = collect($document['items'])->firstWhere('title', 'Чужой пункт');
        $task = Task::factory()->create(['scope_id' => $scope->id, 'created_by' => $owner->id, 'project_id' => null, 'title' => 'Скрытая работа']);
        $document = $this->postJson("$base/{$document['id']}/items/{$own['id']}/task-links", ['revision' => $document['revision'], 'task_id' => $task->id])->assertOk()->json('data');

        $this->actingAs($member);
        $this->getJson("$base/{$document['id']}")->assertOk()->assertJsonCount(0, 'data.items.0.tasks')->assertJsonPath('data.can_link_tasks', false);
        $this->getJson("$base/{$document['id']}/candidates")->assertForbidden();
        $document = $this->patchJson("$base/{$document['id']}/items/{$own['id']}", ['revision' => $document['revision'], 'implementation_status' => 'in_progress'])
            ->assertOk()->assertJsonPath('data.items.0.content', 'Не терять определение')->assertJsonPath('data.items.0.acceptance_criteria.0', 'Проверить результат')->json('data');
        $this->patchJson("$base/{$document['id']}/items/{$other['id']}", ['revision' => $document['revision'], 'content' => 'Подмена'])->assertForbidden();
        $this->patchJson("$base/{$document['id']}/items/{$own['id']}", ['revision' => $document['revision'], 'parent_id' => $other['id']])->assertForbidden();
        $this->assertDatabaseHas('specification_items', ['id' => $own['id'], 'content' => 'Не терять определение', 'implementation_status' => 'in_progress', 'parent_id' => null]);
    }

    public function test_private_item_content_and_request_payload_do_not_leak_through_agent_activity(): void
    {
        [$owner, $scope, $base] = $this->workspace();
        $agent = User::factory()->agent()->create(['created_by' => $owner->id]);
        $scope->members()->create(['user_id' => $agent->id, 'role' => 'observer', 'project_access_mode' => 'all',
            'permissions' => ['allow' => ['specifier.view', 'specifier.create', 'specifier.update'], 'deny' => []]]);
        Sanctum::actingAs($agent, ['specifier.view', 'specifier.create', 'specifier.update']);
        $agentBase = str_replace('/api/scopes/', '/api/agent/scopes/', $base);
        $document = $this->postJson($agentBase, ['title' => 'Private draft'])->assertCreated()->json('data');
        $this->item($agentBase, $document, ['content' => 'PRIVATE-DEFINITION-DO-NOT-LEAK']);

        $this->actingAs($owner, 'web');
        auth()->shouldUse('web');
        $this->getJson("/api/scopes/{$scope->id}/contractors/{$agent->id}/activity")->assertOk()
            ->assertDontSee('PRIVATE-DEFINITION-DO-NOT-LEAK')->assertJsonFragment(['action' => 'specifier.restricted']);
        $this->getJson("$base/{$document['id']}")->assertNotFound();
    }

    public function test_responsibility_and_task_links_do_not_cross_scope_or_project_boundaries(): void
    {
        [$owner, $scope, $base] = $this->workspace();
        $project = Project::factory()->create(['scope_id' => $scope->id, 'created_by' => $owner->id]);
        $document = $this->item($base, $this->document($base, ['project_id' => $project->id]));
        $item = $document['items'][0];
        $outsider = User::factory()->create();
        $url = "$base/{$document['id']}/items/{$item['id']}";
        $this->patchJson($url, ['revision' => $document['revision'], 'responsible_id' => $outsider->id])->assertUnprocessable();
        $foreign = Task::factory()->create();
        $this->postJson("$url/task-links", ['revision' => $document['revision'], 'task_id' => $foreign->id])->assertNotFound();
        $wrongProject = Task::factory()->create(['scope_id' => $scope->id, 'created_by' => $owner->id, 'project_id' => null]);
        $this->postJson("$url/task-links", ['revision' => $document['revision'], 'task_id' => $wrongProject->id])->assertUnprocessable();
        $this->assertDatabaseCount('specification_task_links', 0);
        $this->assertDatabaseHas('specifications', ['id' => $document['id'], 'revision' => $document['revision']]);
    }

    public function test_task_trash_can_be_purged_without_deleting_its_source_requirement(): void
    {
        [$owner, $scope, $base] = $this->workspace();
        $document = $this->item($base, $this->document($base), ['content' => 'Определение не исчезает вместе с задачей']);
        $item = $document['items'][0];
        $task = Task::factory()->create(['scope_id' => $scope->id, 'created_by' => $owner->id, 'project_id' => null, 'status' => 'cancelled']);
        $this->postJson("$base/{$document['id']}/items/{$item['id']}/task-links", ['revision' => $document['revision'], 'task_id' => $task->id])->assertOk();
        $this->deleteJson("/api/scopes/{$scope->id}/tasks/trash")->assertOk()->assertJsonPath('data.deleted_count', 1);
        $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
        $this->assertDatabaseCount('specification_task_links', 0);
        $this->assertDatabaseHas('specification_items', ['id' => $item['id'], 'content' => 'Определение не исчезает вместе с задачей', 'deleted_at' => null]);
    }
}
