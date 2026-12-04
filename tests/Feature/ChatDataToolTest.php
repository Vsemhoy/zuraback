<?php

namespace Tests\Feature;

use App\Jobs\GenerateChatReply;
use App\Models\Book;
use App\Models\BookBlock;
use App\Models\BookBlockGroup;
use App\Models\BookPage;
use App\Models\ChatGroup;
use App\Models\ChatMessage;
use App\Models\ChatTopic;
use App\Models\Contact;
use App\Models\Darklog;
use App\Models\Diagram;
use App\Models\Event;
use App\Models\Fact;
use App\Models\FilerFile;
use App\Models\LedgerAccount;
use App\Models\LedgerTransaction;
use App\Models\PlanItem;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Scope;
use App\Models\ScopeMember;
use App\Models\Task;
use App\Models\Thing;
use App\Models\User;
use App\Services\ChatDataTool;
use Database\Seeders\BoDemoContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class ChatDataToolTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seed_is_repeatable_and_content_is_searchable(): void
    {
        $user = User::factory()->create(['email' => 'tester@example.test']);
        $scope = Scope::factory()->create(['owner_id' => $user->id, 'name' => 'BASE']);
        $this->seed(BoDemoContentSeeder::class);
        $task = Task::where('task_key', 'BODEMO-1')->firstOrFail();
        $task->update(['description' => 'User edit retained']);
        $this->seed(BoDemoContentSeeder::class);
        $this->assertSame(6, Task::where('scope_id', $scope->id)->count());
        $this->assertSame(2, Book::where('scope_id', $scope->id)->count());
        $this->assertSame('User edit retained', $task->fresh()->description);
        $group = ChatGroup::where('scope_id', $scope->id)->firstOrFail();
        $topic = ChatTopic::factory()->create(['chat_group_id' => $group->id]);
        $question = $topic->messages()->create(['role' => 'user', 'content' => 'Найди пилот']);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'running', 'reply_to' => $question->id]);
        $found = $this->invokeTool($reply, 'lore', null, ['query' => 'пилот']);
        $this->assertCount(1, $found['results']);
        $this->assertStringContainsString('тестировщиков', $this->invokeTool($reply, 'lore', $found['results'][0]['id'])['document']);
        $books = $this->invokeTool($reply, 'books', null, ['query' => '02:15']);
        $this->assertCount(1, $books['results']);
    }

    private function setupReply(): ChatMessage
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $scope = Scope::factory()->create(['owner_id' => $user->id]);
        $group = ChatGroup::factory()->create(['scope_id' => $scope->id, 'user_id' => $user->id]);
        $topic = ChatTopic::factory()->create(['chat_group_id' => $group->id]);
        $question = $topic->messages()->create(['role' => 'user', 'content' => 'Найди данные']);

        return $topic->messages()->create(['role' => 'assistant', 'status' => 'running', 'reply_to' => $question->id]);
    }

    private function invokeTool(ChatMessage $reply, string $source, ?string $id = null, array $extra = []): array
    {
        return app(ChatDataTool::class)->execute($id ? 'zuratax_read' : 'zuratax_search', ['source' => $source, ...($id ? ['id' => $id] : []), ...$extra], $reply);
    }

    public function test_task_search_read_and_project_scope_boundaries(): void
    {
        $reply = $this->setupReply();
        $g = $reply->topic->group;
        $project = Project::factory()->create(['scope_id' => $g->scope_id]);
        $other = Project::factory()->create(['scope_id' => $g->scope_id]);
        $task = Task::factory()->create(['scope_id' => $g->scope_id, 'project_id' => $project->id, 'title' => 'Visible', 'description' => 'Actual content']);
        Task::factory()->create(['scope_id' => $g->scope_id, 'project_id' => $other->id, 'title' => 'Hidden']);
        Task::factory()->create(['title' => 'Other scope']);
        $g->update(['project_id' => $project->id, 'sources' => ['tasks']]);
        $this->assertSame([$task->id], array_column($this->invokeTool($reply, 'tasks')['results'], 'id'));
        $this->assertStringContainsString('Actual content', $this->invokeTool($reply, 'tasks', $task->id)['document']);
        $this->assertSame('Actual content', $task->fresh()->description);
        Http::assertNothingSent();
    }

    public function test_direct_read_cannot_bypass_project_or_scope(): void
    {
        $reply = $this->setupReply();
        $foreign = Task::factory()->create();
        $this->expectException(RuntimeException::class);
        $this->invokeTool($reply, 'tasks', $foreign->id);
    }

    public function test_current_group_restriction_is_checked_for_every_call(): void
    {
        $reply = $this->setupReply();
        $this->invokeTool($reply, 'tasks');
        $reply->topic->group->update(['sources' => ['books']]);
        $this->expectException(ValidationException::class);
        $this->invokeTool($reply, 'tasks');
    }

    public function test_disabled_module_cannot_be_read(): void
    {
        $reply = $this->setupReply();
        $reply->topic->group->scope->update(['settings' => ['modules' => ['enabled' => ['eventor' => false]]]]);
        $this->expectException(ValidationException::class);
        $this->invokeTool($reply, 'events');
    }

    public function test_private_facts_and_sensitive_values_do_not_leak(): void
    {
        $reply = $this->setupReply();
        $g = $reply->topic->group;
        Fact::factory()->create(['scope_id' => $g->scope_id, 'project_id' => null, 'visibility' => 'private', 'label' => 'Hidden']);
        $fact = Fact::factory()->create(['scope_id' => $g->scope_id, 'project_id' => null, 'created_by' => $g->user_id, 'visibility' => 'scope', 'is_sensitive' => true, 'value' => 'TOP-SECRET']);
        $this->assertSame([$fact->id], array_column($this->invokeTool($reply, 'facts')['results'], 'id'));
        $this->assertStringNotContainsString('TOP-SECRET', json_encode($this->invokeTool($reply, 'facts', $fact->id)));
    }

    public function test_private_projects_are_hidden_for_member_and_denies_take_effect(): void
    {
        $reply = $this->setupReply();
        $g = $reply->topic->group;
        $member = User::factory()->create();
        ScopeMember::factory()->create(['scope_id' => $g->scope_id, 'user_id' => $member->id, 'project_access_mode' => 'all']);
        $g->update(['user_id' => $member->id]);
        $private = Project::factory()->create(['scope_id' => $g->scope_id, 'visibility' => 'private']);
        $denied = Project::factory()->create(['scope_id' => $g->scope_id, 'visibility' => 'scope']);
        ProjectMember::factory()->create(['project_id' => $denied->id, 'user_id' => $member->id, 'is_active' => true, 'permissions' => ['deny' => ['task.view']]]);
        foreach ([$private, $denied] as $project) {
            Task::factory()->create(['scope_id' => $g->scope_id, 'project_id' => $project->id]);
        }
        $this->assertSame([], $this->invokeTool($reply, 'tasks')['results']);
    }

    public function test_books_are_separated_from_lightbooks_and_pages_are_scoped(): void
    {
        $reply = $this->setupReply();
        $g = $reply->topic->group;
        $book = Book::factory()->create(['scope_id' => $g->scope_id, 'project_id' => null, 'created_by' => $g->user_id, 'kind' => 'book']);
        $light = Book::factory()->create(['scope_id' => $g->scope_id, 'project_id' => null, 'created_by' => $g->user_id, 'kind' => 'lightbook']);
        $page = BookPage::factory()->create(['book_id' => $book->id]);
        $group = BookBlockGroup::factory()->create(['page_id' => $page->id]);
        $block = BookBlock::factory()->create(['group_id' => $group->id, 'content' => 'Precise manual']);
        $group->update(['master_block_id' => $block->id]);
        $this->assertSame([$book->id], array_column($this->invokeTool($reply, 'books')['results'], 'id'));
        $this->assertSame([$light->id], array_column($this->invokeTool($reply, 'lightbooks')['results'], 'id'));
        $this->assertStringContainsString('Precise manual', $this->invokeTool($reply, 'books', $book->id, ['page_id' => $page->id])['document']);
        $this->expectException(RuntimeException::class);
        $this->invokeTool($reply, 'lightbooks', $light->id, ['page_id' => $page->id]);
    }

    public function test_lists_paginate_and_long_documents_have_continuation(): void
    {
        $reply = $this->setupReply();
        $g = $reply->topic->group;
        Task::factory()->count(11)->create(['scope_id' => $g->scope_id, 'project_id' => null]);
        $first = $this->invokeTool($reply, 'tasks');
        $this->assertCount(10, $first['results']);
        $this->assertSame(2, $first['next_page']);
        $this->assertCount(1, $this->invokeTool($reply, 'tasks', null, ['page' => 2])['results']);
        $task = Task::factory()->create(['scope_id' => $g->scope_id, 'project_id' => null, 'description' => str_repeat('text ', 2000).'END_MARKER']);
        $read = $this->invokeTool($reply, 'tasks', $task->id);
        $this->assertSame(3000, $read['next_offset']);
        $this->assertLessThanOrEqual(3000, mb_strlen($read['document']));
    }

    public function test_available_module_cards_can_be_searched_and_read(): void
    {
        $reply = $this->setupReply();
        $g = $reply->topic->group;
        foreach (['events' => Event::class, 'darklogs' => Darklog::class, 'diagrams' => Diagram::class, 'contacts' => Contact::class, 'plans' => PlanItem::class] as $source => $class) {
            $row = $class::factory()->create(['scope_id' => $g->scope_id, 'project_id' => null, 'created_by' => $g->user_id]);
            $this->assertSame([$row->id], array_column($this->invokeTool($reply, $source)['results'], 'id'), $source);
            $this->assertArrayHasKey('document', $this->invokeTool($reply, $source, $row->id), $source);
        }
        $thing = Thing::factory()->create(['scope_id' => $g->scope_id]);
        $this->assertSame($thing->id, $this->invokeTool($reply, 'equip')['results'][0]['id']);
        $this->assertArrayHasKey('document', $this->invokeTool($reply, 'equip', $thing->id));
        $file = FilerFile::factory()->create(['scope_id' => $g->scope_id, 'created_by' => $g->user_id]);
        $this->assertArrayHasKey('document', $this->invokeTool($reply, 'files', $file->id));
        $account = LedgerAccount::factory()->create(['scope_id' => $g->scope_id, 'project_id' => Project::factory()->create(['scope_id' => $g->scope_id])->id]);
        $entry = LedgerTransaction::factory()->create(['scope_id' => $g->scope_id, 'account_id' => $account->id]);
        $this->assertSame($entry->id, $this->invokeTool($reply, 'ledger')['results'][0]['id']);
        $this->assertStringContainsString('amount_minor', $this->invokeTool($reply, 'ledger', $entry->id)['document']);
    }

    public function test_model_receives_internal_tool_results_without_network_to_zuratax(): void
    {
        $reply = $this->setupReply();
        $reply->update(['status' => 'queued']);
        config(['chat.base_url' => 'https://model.test/v1', 'chat.api_key' => 'model-key']);
        $call = ['index' => 0, 'id' => 'internal_1', 'function' => ['name' => 'zuratax_search', 'arguments' => '{"source":"tasks"}']];
        $frame = fn ($delta, $finish) => 'data: '.json_encode(['choices' => [['delta' => $delta, 'finish_reason' => $finish]]])."\n\ndata: [DONE]\n\n";
        Http::fake(['https://model.test/v1/chat/completions' => Http::sequence()->push($frame(['tool_calls' => [$call]], 'tool_calls'))->push($frame(['content' => 'Записей нет'], 'stop'))]);
        app()->call([new GenerateChatReply($reply->id), 'handle']);
        $this->assertSame('completed', $reply->fresh()->status);
        $this->assertSame('ZTSEARCH', $reply->toolRuns()->first()->method);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => collect($request['messages'])->contains(fn ($m) => $m['role'] === 'tool' && str_contains($m['content'], 'results')));
    }
}
