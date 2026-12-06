<?php

namespace Tests\Feature;

use App\Jobs\GenerateChatReply;
use App\Models\ChatGroup;
use App\Models\ChatMessage;
use App\Models\ChatTopic;
use App\Models\Project;
use App\Models\Scope;
use App\Models\ScopeMember;
use App\Models\User;
use App\Services\ChatContextService;
use App\Services\ChatToolRegistry;
use App\Services\ChatVisibleText;
use App\Services\ChatWebTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): array
    {
        config(['chat.api_key' => 'test-only', 'chat.base_url' => 'https://model.test/v1']);
        $user = User::factory()->create();
        $scope = Scope::factory()->create(['owner_id' => $user->id]);
        $group = ChatGroup::factory()->create(['scope_id' => $scope->id, 'user_id' => $user->id]);
        $topic = ChatTopic::factory()->create(['chat_group_id' => $group->id]);
        $this->actingAs($user)->withHeaders(['X-App-Request' => 'Zuratax', 'Accept' => 'application/json']);

        return [$user, $scope, $group, $topic, "/api/scopes/{$scope->id}/chat"];
    }

    public function test_deleting_topic_removes_history_but_preserves_group_and_other_topics(): void
    {
        [, , $group, $topic, $base] = $this->workspace();
        $other = ChatTopic::factory()->create(['chat_group_id' => $group->id]);
        $message = $topic->messages()->create(['role' => 'user', 'content' => 'Hello']);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'completed']);
        $run = $reply->toolRuns()->create(['user_message_id' => $message->id, 'request_key' => 'test', 'method' => 'GET', 'url' => 'https://example.com', 'status' => 'completed']);
        $summary = $topic->summaries()->create(['through_message_id' => $reply->id, 'content' => 'Summary', 'model' => 'test']);
        $this->deleteJson("{$base}/topics/{$topic->id}")->assertOk();
        $this->assertDatabaseMissing('chat_topics', ['id' => $topic->id]);
        $this->assertDatabaseMissing('chat_messages', ['id' => $message->id]);
        $this->assertDatabaseMissing('chat_messages', ['id' => $reply->id]);
        $this->assertDatabaseMissing('chat_tool_runs', ['id' => $run->id]);
        $this->assertDatabaseMissing('chat_summaries', ['id' => $summary->id]);
        $this->assertDatabaseHas('chat_groups', ['id' => $group->id]);
        $this->assertDatabaseHas('chat_topics', ['id' => $other->id]);
        $this->deleteJson("{$base}/topics/{$topic->id}")->assertNotFound();
    }

    public function test_delete_rejects_busy_and_foreign_topics(): void
    {
        [, $scope, , $topic, $base] = $this->workspace();
        $topic->messages()->create(['role' => 'assistant', 'status' => 'queued']);
        $this->deleteJson("{$base}/topics/{$topic->id}")->assertConflict();
        $foreignGroup = ChatGroup::factory()->create(['scope_id' => $scope->id]);
        $foreign = ChatTopic::factory()->create(['chat_group_id' => $foreignGroup->id]);
        $this->deleteJson("{$base}/topics/{$foreign->id}")->assertNotFound();
        $this->assertDatabaseHas('chat_topics', ['id' => $topic->id]);
        $this->assertDatabaseHas('chat_topics', ['id' => $foreign->id]);
    }

    private function streamBody(string $text, string $finish = 'stop'): string
    {
        return 'data: '.json_encode(['choices' => [['delta' => ['content' => $text]]]])."\n\n"
            .'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => $finish]], 'usage' => ['completion_tokens' => 12]])."\n\ndata: [DONE]\n\n";
    }

    private function runReply(ChatMessage $reply): void
    {
        app()->call([new GenerateChatReply($reply->id), 'handle']);
    }

    public function test_textual_tool_call_is_not_executed_or_reported_as_success(): void
    {
        [, , , $topic] = $this->workspace();
        $question = $topic->messages()->create(['role' => 'user', 'content' => 'Найди инструкцию']);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued', 'reply_to' => $question->id]);
        Http::preventStrayRequests();
        $body = '';
        foreach (['Проверю. ', '<tool_', 'call><function=zuratax_search>', '<parameter=query>поиск</parameter></function></tool_call>'] as $piece) {
            $body .= 'data: '.json_encode(['choices' => [['delta' => ['content' => $piece]]]])."\n\n";
        }
        $body .= "data: [DONE]\n\n";
        Http::fake(['https://model.test/v1/chat/completions' => Http::sequence()->push($body)->push($body)->push($body)]);
        $this->runReply($reply);
        $this->assertSame('failed', $reply->fresh()->status);
        $this->assertSame('', $reply->fresh()->content);
        $this->assertStringContainsString('после автоматического исправления', $reply->fresh()->error);
        $this->assertSame(0, $reply->toolRuns()->count());
        Http::assertSentCount(3);
    }

    public function test_textual_call_is_repaired_then_multiple_search_results_are_analyzed(): void
    {
        [, , , $topic] = $this->workspace();
        $question = $topic->messages()->create(['role' => 'user', 'content' => 'Find and explain']);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued', 'reply_to' => $question->id]);
        $topic->group->update(['web_enabled' => true]);
        $web = $this->mock(ChatWebTool::class);
        $web->shouldReceive('definitions')->andReturn([['type' => 'function', 'function' => ['name' => 'web_search']], ['type' => 'function', 'function' => ['name' => 'web_fetch']]]);
        $web->shouldReceive('execute')->with('web_search', ['query' => 'docs'], \Mockery::any())->times(3)->andReturn(['results' => [['url' => 'https://docs.test/page']]]);
        $web->shouldReceive('execute')->with('web_fetch', \Mockery::any(), \Mockery::any())->once()->andReturn(['body' => 'A verified explanation', 'url' => 'https://docs.test/page']);
        Http::preventStrayRequests();
        $sequence = Http::sequence()->push($this->streamBody('<tool_call><function=web_search><parameter=query>docs</parameter></function></tool_call>'));
        foreach (['web_search', 'web_search', 'web_search', 'web_fetch'] as $index => $name) {
            $args = $name === 'web_search' ? ['query' => 'docs'] : ['url' => 'https://docs.test/page'.$index];
            $sequence->push('data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_'.$index, 'function' => ['name' => $name, 'arguments' => json_encode($args)]]]], 'finish_reason' => 'tool_calls']]])."\n\ndata: [DONE]\n\n");
        }
        $sequence->push($this->streamBody('The explanation follows from the pages read.'));
        Http::fake(['https://model.test/v1/chat/completions' => $sequence]);
        $this->runReply($reply);
        $this->assertSame('completed', $reply->fresh()->status, $reply->fresh()->error ?? '');
        $this->assertSame('The explanation follows from the pages read.', trim($reply->fresh()->content));
        Http::assertSentCount(6);
        $afterSearch = Http::recorded()[4][0];
        $names = array_column(array_column($afterSearch['tools'], 'function'), 'name');
        $this->assertNotContains('web_search', $names);
        $this->assertContains('web_fetch', $names);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('system', $request['messages'][0]['role']);
            $this->assertSame([0], array_keys(array_filter($request['messages'], fn ($m) => $m['role'] === 'system')));
        }
        Http::assertSent(fn ($request) => count(array_filter($request['messages'], fn ($m) => $m['role'] === 'tool')) === 4);
    }

    public function test_streamed_kat_xml_search_and_read_use_normal_tools_then_produce_final_answer(): void
    {
        [, , $group, $topic] = $this->workspace();
        $group->update(['web_enabled' => true]);
        $question = $topic->messages()->create(['role' => 'user', 'content' => 'Find and explain']);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued', 'reply_to' => $question->id]);
        $web = $this->mock(ChatWebTool::class);
        $web->shouldReceive('definitions')->andReturn([
            ['type' => 'function', 'function' => ['name' => 'web_search', 'parameters' => ['properties' => ['query' => ['type' => 'string']], 'required' => ['query']]]],
            ['type' => 'function', 'function' => ['name' => 'web_fetch', 'parameters' => ['properties' => ['url' => ['type' => 'string']], 'required' => ['url']]]],
        ]);
        $web->shouldReceive('execute')->with('web_search', ['query' => 'PHP docs'], \Mockery::any())->once()->andReturn(['results' => [['url' => 'https://docs.test/page']]]);
        $web->shouldReceive('execute')->with('web_fetch', ['url' => 'https://docs.test/page'], \Mockery::any())->once()->andReturn(['body' => 'Verified content']);
        $xml = '<tool_call><function=web_search><parameter=query>PHP docs</parameter></function></tool_call>';
        $first = '';
        foreach (str_split($xml, 7) as $delta) {
            $first .= 'data: '.json_encode(['choices' => [['delta' => ['content' => $delta]]]])."\n\n";
        }
        $first .= 'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]])."\n\ndata: [DONE]\n\n";
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::sequence()->push($first)->push($this->streamBody('<tool_call><function=web_fetch><parameter=url>https://docs.test/page</parameter></function></tool_call>'))->push($this->streamBody('Explanation based on the verified content.'))]);
        $this->runReply($reply);
        $this->assertSame('completed', $reply->fresh()->status, $reply->fresh()->error ?? '');
        $this->assertSame('Explanation based on the verified content.', trim($reply->fresh()->content));
        $this->assertStringNotContainsString('<tool_call>', $reply->fresh()->content);
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => count(array_filter($request['messages'], fn ($m) => $m['role'] === 'tool')) === 2);
    }

    public function test_tool_budget_reserves_a_final_answer_without_tools(): void
    {
        [, , $group, $topic] = $this->workspace();
        $group->update(['web_enabled' => true]);
        config(['chat.max_tool_calls' => 1]);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued']);
        $web = $this->mock(ChatWebTool::class);
        $web->shouldReceive('definitions')->andReturn([['type' => 'function', 'function' => ['name' => 'web_search']]]);
        $web->shouldReceive('execute')->once()->andReturn(['results' => []]);
        $first = 'data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_1', 'function' => ['name' => 'web_search', 'arguments' => '{"query":"docs"}']]]], 'finish_reason' => 'tool_calls']]])."\n\ndata: [DONE]\n\n";
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::sequence()->push($first)->push($this->streamBody('No matching sources found.'))]);
        $this->runReply($reply);
        $this->assertSame('completed', $reply->fresh()->status, $reply->fresh()->error ?? '');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => ! isset($request['tools']) && collect($request['messages'])->contains(fn ($m) => $m['role'] === 'tool')
            && array_keys(array_filter($request['messages'], fn ($m) => $m['role'] === 'system')) === [0]
            && str_contains($request['messages'][0]['content'], 'Инструменты больше недоступны'));
    }

    public function test_old_tool_payloads_shrink_without_changing_user_messages(): void
    {
        $messages = [['role' => 'user', 'content' => 'Keep this'], ['role' => 'tool', 'content' => json_encode(['body' => str_repeat('text ', 2000), 'url' => 'https://docs.test'])]];
        $result = app(ChatContextService::class)->fitToolResults($messages, 3000);
        $this->assertSame($messages[0], $result[0]);
        $this->assertTrue(json_decode($result[1]['content'], true)['context_truncated']);
        $this->assertSame('https://docs.test', json_decode($result[1]['content'], true)['url']);
        $this->assertLessThan(3000, app(ChatContextService::class)->estimate($result));
    }

    public function test_visible_text_preserves_fenced_examples_and_holds_split_protocol_tags(): void
    {
        $example = "```xml\n<tool_call>example</tool_call>\n```";
        $this->assertSame(['text' => $example, 'invalid' => false], ChatVisibleText::filter($example, true));
        $this->assertSame('Текст ', ChatVisibleText::filter('Текст <tool_ca')['text']);
        $this->assertSame('Текст <', ChatVisibleText::filter('Текст <', true)['text']);
    }

    public function test_neutral_mode_preserves_context_and_permissions_and_changes_model_instructions(): void
    {
        [, , $group, $topic, $url] = $this->workspace();
        $original = $topic->messages()->create(['role' => 'user', 'content' => 'Важное условие: бюджет 500.']);
        $this->patchJson("$url/groups/{$group->id}", ['revision' => 1, 'bo_enabled' => false])
            ->assertOk()->assertJsonPath('data.bo_enabled', false);
        $this->assertSame(0, $topic->fresh()->context_start_id);
        $this->assertSame('Важное условие: бюджет 500.', $original->fresh()->content);
        $this->assertSame($group->sources, $group->fresh()->sources);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued']);
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::response($this->streamBody('Учту бюджет.'))]);
        $this->runReply($reply);
        $this->assertSame('completed', $reply->fresh()->status, $reply->fresh()->error ?? '');
        Http::assertSent(fn ($request) => str_contains($request['messages'][0]['content'], 'Ты нейтральный помощник')
            && ! str_contains($request['messages'][0]['content'], 'Тебя зовут БО')
            && str_contains($request['messages'][0]['content'], 'Не меняй данные Zuratax')
            && $request['messages'][1]['content'] === 'Важное условие: бюджет 500.');
        $this->patchJson("$url/groups/{$group->id}", ['revision' => 2, 'bo_enabled' => true])->assertOk()->assertJsonPath('data.bo_enabled', true);
    }

    public function test_moving_to_neutral_group_inherits_its_rules_and_preserves_history(): void
    {
        [$user, $scope, , $topic, $url] = $this->workspace();
        $target = ChatGroup::factory()->create(['scope_id' => $scope->id, 'user_id' => $user->id, 'bo_enabled' => false, 'web_enabled' => false, 'sources' => ['books']]);
        $old = $topic->messages()->create(['role' => 'user', 'content' => 'Переписка']);
        $this->patchJson("$url/topics/{$topic->id}", ['chat_group_id' => $target->id])->assertOk()->assertJsonPath('data.chat_group_id', $target->id);
        $this->assertSame($old->id + 1, $topic->fresh()->context_start_id);
        $this->assertSame(1, $topic->messages()->count());
        $this->assertFalse($topic->fresh()->group->bo_enabled);
        $this->assertFalse($topic->fresh()->group->web_enabled);
        $this->getJson("$url/topics?group_id={$target->id}")->assertOk()->assertJsonPath('data.0.id', $topic->id);
        $topic->messages()->create(['role' => 'assistant', 'status' => 'running']);
        $this->patchJson("$url/topics/{$topic->id}", ['chat_group_id' => $old->topic->chat_group_id])->assertConflict();
    }

    public function test_bo_identity_is_independent_of_model_and_public_profile_excludes_prompt(): void
    {
        [, , , $topic, $url] = $this->workspace();
        $this->getJson("$url/options")->assertOk()
            ->assertJsonPath('data.assistant.name', 'БО')
            ->assertJsonPath('data.assistant.memory_enabled', false)
            ->assertJsonMissingPath('data.assistant.system_prompt');
        $topic->update(['model' => 'replacement-model']);
        $topic->messages()->create(['role' => 'user', 'content' => 'Как тебя зовут?']);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued']);
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::response($this->streamBody('Я БО.'))]);
        $this->runReply($reply);
        $this->assertSame('completed', $reply->fresh()->status, $reply->fresh()->error ?? '');
        Http::assertSent(fn ($request) => $request['model'] === 'replacement-model'
            && str_contains($request['messages'][0]['content'], 'Тебя зовут БО')
            && str_contains($request['messages'][0]['content'], 'replacement-model')
            && str_contains($request['messages'][0]['content'], 'Не меняй данные Zuratax'));
    }

    public function test_private_groups_and_topics_are_hidden_even_from_scope_owner(): void
    {
        [$owner, $scope, , , $url] = $this->workspace();
        $member = User::factory()->create();
        ScopeMember::factory()->create(['scope_id' => $scope->id, 'user_id' => $member->id]);
        $private = ChatGroup::factory()->create(['scope_id' => $scope->id, 'user_id' => $member->id]);
        $topic = ChatTopic::factory()->create(['chat_group_id' => $private->id]);
        $this->getJson("$url/topics/{$topic->id}")->assertNotFound();
        $this->patchJson("$url/groups/{$private->id}", ['title' => 'stolen', 'revision' => 1])->assertNotFound();
        $this->getJson("$url/options")->assertOk()->assertJsonMissing(['id' => $private->id]);
    }

    public function test_inbox_is_idempotent_and_cross_scope_topic_is_not_found(): void
    {
        [$user, $scope, , $topic, $url] = $this->workspace();
        $this->getJson("$url/options")->assertOk()->assertJsonPath('data.tools_enabled', false);
        $this->getJson("$url/options")->assertOk();
        $this->assertSame(1, ChatGroup::where('scope_id', $scope->id)->where('is_inbox', true)->count());
        $other = Scope::factory()->create(['owner_id' => $user->id]);
        $this->getJson("/api/scopes/{$other->id}/chat/topics/{$topic->id}")->assertNotFound();
    }

    public function test_disabled_module_and_non_members_cannot_use_chat(): void
    {
        [$user, $scope, , $topic, $url] = $this->workspace();
        $scope->update(['settings' => ['modules' => ['enabled' => ['chat' => false]]]]);
        $this->getJson("$url/options")->assertForbidden();
        $scope->update(['settings' => []]);
        $this->actingAs(User::factory()->create())->getJson("$url/topics/{$topic->id}")->assertForbidden();
    }

    public function test_sending_is_idempotent_and_prevents_parallel_replies(): void
    {
        Queue::fake([GenerateChatReply::class]);
        [, , , $topic, $url] = $this->workspace();
        $payload = ['content' => 'Привет', 'client_id' => (string) Str::uuid()];
        $id = $this->postJson("$url/topics/{$topic->id}/messages", $payload)->assertAccepted()->json('data.id');
        $this->postJson("$url/topics/{$topic->id}/messages", $payload)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->postJson("$url/topics/{$topic->id}/messages", [...$payload, 'content' => 'другое'])->assertConflict();
        $this->postJson("$url/topics/{$topic->id}/messages", ['content' => 'ещё', 'client_id' => (string) Str::uuid()])->assertConflict();
        $this->assertSame(2, $topic->messages()->count());
        Queue::assertPushed(GenerateChatReply::class, 1);
    }

    public function test_reply_is_streamed_persisted_and_survives_duplicate_worker_delivery(): void
    {
        Queue::fake([GenerateChatReply::class]);
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::response($this->streamBody('Привет, бро!'), 200, ['Content-Type' => 'text/event-stream'])]);
        [, , , $topic, $url] = $this->workspace();
        $id = $this->postJson("$url/topics/{$topic->id}/messages", ['content' => 'Привет', 'client_id' => (string) Str::uuid()])->assertAccepted()->json('data.id');
        $reply = ChatMessage::findOrFail($id);
        $this->runReply($reply);
        $this->runReply($reply);
        $this->assertSame('completed', $reply->fresh()->status, $reply->fresh()->error ?? '');
        $this->assertSame('Привет, бро!', $reply->fresh()->content);
        $this->get("$url/topics/{$topic->id}/messages/$id/stream")->assertOk()->assertStreamedContent('data: '.json_encode($reply->fresh('toolRuns'))."\n\n");
        Http::assertSentCount(1);
        Queue::assertPushed(GenerateChatReply::class);
    }

    public function test_cancelled_reply_is_not_generated_and_can_be_retried(): void
    {
        Queue::fake([GenerateChatReply::class]);
        Http::preventStrayRequests();
        [, , , $topic, $url] = $this->workspace();
        $id = $this->postJson("$url/topics/{$topic->id}/messages", ['content' => 'Hi', 'client_id' => (string) Str::uuid()])->json('data.id');
        $this->postJson("$url/topics/{$topic->id}/stop")->assertOk();
        $this->runReply(ChatMessage::findOrFail($id));
        $this->assertSame('cancelled', ChatMessage::findOrFail($id)->status);
        $this->postJson("$url/topics/{$topic->id}/retry")->assertAccepted();
        Http::assertNothingSent();
        Queue::assertPushed(GenerateChatReply::class, 2);
    }

    public function test_truncated_provider_stream_is_failed_not_completed(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::response('data: '.json_encode(['choices' => [['delta' => ['content' => 'partial']]]])."\n\n")]);
        [, , , $topic] = $this->workspace();
        $topic->messages()->create(['role' => 'user', 'content' => 'Hi']);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued']);
        $this->runReply($reply);
        $this->assertSame('failed', $reply->fresh()->status);
        $this->assertSame('partial', $reply->fresh()->content);
        Http::assertSentCount(1);
    }

    public function test_revoked_access_stops_queued_work_without_contacting_model(): void
    {
        Http::preventStrayRequests();
        [$user, , , $topic] = $this->workspace();
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued']);
        $user->update(['is_active' => false]);
        $this->runReply($reply);
        $this->assertSame('failed', $reply->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_compaction_preserves_originals_and_sends_summary_with_recent_messages(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::response($this->streamBody('Цель: собрать модуль чата. Решение: сохранять оригиналы.'))]);
        [, , , $topic] = $this->workspace();
        config(['chat.context_tokens' => 16000, 'chat.output_tokens' => 1000]);
        for ($i = 0; $i < 10; $i++) {
            $topic->messages()->create(['role' => $i % 2 ? 'assistant' : 'user', 'content' => str_repeat('x', 1000).$i]);
        }
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'running']);
        $packed = app(ChatContextService::class)->build($topic, $reply->id, fn (string $status) => null);
        $this->assertSame(11, $topic->messages()->count());
        $this->assertSame(1, $topic->summaries()->count());
        $this->assertStringContainsString('Цель: собрать', $packed[1]['content']);
        $this->assertStringEndsWith('9', end($packed)['content']);
        $this->assertLessThan(12952, app(ChatContextService::class)->estimate($packed));
        Http::assertSentCount(1);
    }

    public function test_failed_compaction_keeps_history_and_does_not_save_partial_summary(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::response($this->streamBody('обрезанное', 'length'))]);
        [, , , $topic] = $this->workspace();
        config(['chat.context_tokens' => 16000, 'chat.output_tokens' => 1000]);
        for ($i = 0; $i < 10; $i++) {
            $topic->messages()->create(['role' => 'user', 'content' => str_repeat('x', 1000)]);
        }
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued']);
        $this->runReply($reply);
        $this->assertSame('failed', $reply->fresh()->status);
        $this->assertSame(0, $topic->summaries()->count());
        $this->assertSame(11, $topic->messages()->count());
        Http::assertSentCount(1);
    }

    public function test_moving_a_topic_inherits_restrictions_and_resets_context_without_deleting_history(): void
    {
        [$user, $scope, , $topic, $url] = $this->workspace();
        $project = Project::factory()->create(['scope_id' => $scope->id, 'created_by' => $user->id]);
        $target = $this->postJson("$url/groups", ['title' => 'Книги проекта', 'project_id' => $project->id, 'sources' => ['books']])->assertCreated()->json('data');
        $old = $topic->messages()->create(['role' => 'user', 'content' => 'старый секрет']);
        $this->patchJson("$url/topics/{$topic->id}", ['chat_group_id' => $target['id']])->assertOk()->assertJsonPath('data.context_start_id', $old->id + 1);
        $this->assertSame(1, $topic->messages()->count());
        $context = app(ChatToolRegistry::class)->context($user, $scope, ChatGroup::find($target['id']));
        $this->assertSame(['books'], $context['sources']);
        $this->assertSame($project->id, $context['project_id']);
        $this->assertTrue($context['read_only']);
        $packed = app(ChatContextService::class)->build($topic->fresh(), $old->id + 10, fn (string $s) => null);
        $this->assertStringNotContainsString('старый секрет', json_encode($packed, JSON_UNESCAPED_UNICODE));
    }

    public function test_group_changes_are_revision_checked_and_unknown_sources_are_rejected(): void
    {
        [, , $group, $topic, $url] = $this->workspace();
        $this->patchJson("$url/groups/{$group->id}", ['revision' => 1, 'sources' => ['shell']])->assertUnprocessable();
        $this->patchJson("$url/groups/{$group->id}", ['revision' => 1, 'sources' => ['books']])->assertOk()->assertJsonPath('data.revision', 2);
        $this->patchJson("$url/groups/{$group->id}", ['revision' => 1, 'title' => 'stale'])->assertConflict();
        $topic->messages()->create(['role' => 'assistant', 'status' => 'running']);
        $this->patchJson("$url/groups/{$group->id}", ['revision' => 2, 'title' => 'busy'])->assertConflict();
    }

    public function test_group_project_must_belong_to_current_scope(): void
    {
        [, , , , $url] = $this->workspace();
        $project = Project::factory()->create();
        $this->postJson("$url/groups", ['title' => 'Other', 'project_id' => $project->id])->assertNotFound();
    }

    public function test_stale_worker_can_be_retried_and_history_is_paginated(): void
    {
        [, , , $topic, $url] = $this->workspace();
        for ($i = 0; $i < 55; $i++) {
            $topic->messages()->create(['role' => 'user', 'content' => "message $i"]);
        }
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'running']);
        $this->travel(17)->minutes();
        $response = $this->getJson("$url/topics/{$topic->id}")->assertOk()->assertJsonCount(50, 'data.messages')->assertJsonPath('data.has_more', true);
        $this->assertSame('failed', $reply->fresh()->status);
        $before = $response->json('data.messages.0.id');
        $this->getJson("$url/topics/{$topic->id}?before=$before")->assertOk()->assertJsonCount(6, 'data.messages')->assertJsonPath('data.has_more', false);
    }

    public function test_long_recent_messages_can_be_compacted_without_waiting_for_five_messages(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::response($this->streamBody('Краткое резюме.'))]);
        [, , , $topic] = $this->workspace();
        config(['chat.context_tokens' => 16000, 'chat.output_tokens' => 1000]);
        $topic->messages()->create(['role' => 'user', 'content' => str_repeat('a', 5000)]);
        $topic->messages()->create(['role' => 'assistant', 'content' => str_repeat('b', 5000)]);
        $topic->messages()->create(['role' => 'user', 'content' => 'Продолжай']);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'running']);
        $packed = app(ChatContextService::class)->build($topic, $reply->id, fn (string $status) => null);
        $this->assertSame('Продолжай', end($packed)['content']);
        $this->assertSame(4, $topic->messages()->count());
        $this->assertGreaterThan(0, $topic->summaries()->count());
        Http::assertSentCount(1);
    }

    public function test_short_messages_compact_before_history_limit_and_remain_retrievable(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::response($this->streamBody('Резюме коротких сообщений.'))]);
        [, , , $topic] = $this->workspace();
        for ($i = 0; $i < 100; $i++) {
            $topic->messages()->create(['role' => $i % 2 ? 'assistant' : 'user', 'content' => "Запись $i"]);
        }
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'running']);
        $packed = app(ChatContextService::class)->build($topic, $reply->id, fn (string $status) => null);
        $this->assertSame('Запись 99', end($packed)['content']);
        $this->assertSame(101, $topic->messages()->count());
        $this->assertSame(1, $topic->summaries()->count());
        Http::assertSentCount(1);
    }

    public function test_provider_errors_do_not_expose_keys_or_provider_payloads(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::response(['error' => 'SECRET_PROVIDER_TEXT'], 401)]);
        [, , , $topic] = $this->workspace();
        $topic->messages()->create(['role' => 'user', 'content' => 'Hi']);
        $reply = $topic->messages()->create(['role' => 'assistant', 'status' => 'queued']);
        $this->runReply($reply);
        $this->assertSame('failed', $reply->fresh()->status);
        $this->assertStringNotContainsString('SECRET_PROVIDER_TEXT', $reply->fresh()->error);
        Http::assertSentCount(1);
    }

    public function test_all_sources_remains_bounded_by_current_permissions_and_disabled_modules(): void
    {
        [, $scope, , , $url] = $this->workspace();
        $member = User::factory()->create();
        ScopeMember::factory()->create(['scope_id' => $scope->id, 'user_id' => $member->id, 'project_access_mode' => 'all']);
        $group = ChatGroup::factory()->create(['scope_id' => $scope->id, 'user_id' => $member->id]);
        $scope->update(['settings' => ['modules' => ['enabled' => ['eventor' => false]]]]);
        $registry = app(ChatToolRegistry::class);
        $context = $registry->context($member, $scope, $group);
        $this->assertContains('tasks', $context['sources']);
        $this->assertNotContains('ledger', $context['sources']);
        $this->assertNotContains('events', $context['sources']);
        $this->assertSame([], $registry->definitions());
        $this->expectException(\LogicException::class);
        $registry->execute('delete_task', [], $context);
    }
}
