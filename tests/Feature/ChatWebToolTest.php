<?php

namespace Tests\Feature;

use App\Jobs\GenerateChatReply;
use App\Models\ChatGroup;
use App\Models\ChatMessage;
use App\Models\ChatTopic;
use App\Models\Scope;
use App\Models\User;
use App\Services\ChatHttpPolicy;
use App\Services\ChatHttpTransport;
use App\Services\ChatWebTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ChatWebToolTest extends TestCase
{
    use RefreshDatabase;

    private function reply(bool $enabled = true): ChatMessage
    {
        config(['chat.search_base_url' => 'https://search.test', 'chat.search_api_key' => 'private-search-key', 'chat.base_url' => 'https://model.test/v1', 'chat.api_key' => 'model-key']);
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $scope = Scope::factory()->create(['owner_id' => $user->id]);
        $group = ChatGroup::factory()->create(['scope_id' => $scope->id, 'user_id' => $user->id, 'web_enabled' => $enabled]);
        $topic = ChatTopic::factory()->create(['chat_group_id' => $group->id]);
        $userMessage = $topic->messages()->create(['role' => 'user', 'content' => 'Поищи документацию']);

        return $topic->messages()->create(['role' => 'assistant', 'status' => 'running', 'reply_to' => $userMessage->id]);
    }

    public function test_search_returns_citable_sources_and_partial_status_without_exposing_credentials(): void
    {
        $reply = $this->reply();
        Http::fake(['https://search.test/api/search' => Http::response(['success' => true, 'results' => [
            ['title' => '<b>Docs</b>', 'url' => 'https://docs.example/page', 'content' => 'Snippet'],
            ['title' => 'Bad', 'url' => 'javascript:alert(1)'],
            ['title' => 'Private', 'url' => 'https://zuratax.com/api'],
        ], 'unresponsive_engines' => [['google', 'captcha']]])]);
        $result = app(ChatWebTool::class)->execute('web_search', ['query' => 'Test docs'], $reply);
        $this->assertCount(1, $result['results']);
        $this->assertSame('Docs', $result['results'][0]['title']);
        $this->assertTrue($result['partial']);
        $this->assertStringNotContainsString('private-search-key', json_encode($reply->toolRuns()->first()));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer private-search-key') && $request['q'] === 'Test docs');
    }

    public function test_search_service_failure_is_a_visible_failed_run_not_empty_success(): void
    {
        $reply = $this->reply();
        Http::fake(['https://search.test/api/search' => Http::response(['error' => 'private-search-key'], 503)]);
        $result = app(ChatWebTool::class)->execute('web_search', ['query' => 'Test'], $reply);
        $this->assertSame('Поисковый сервис вернул HTTP 503', $result['error']);
        $this->assertSame('failed', $reply->toolRuns()->first()->status);
    }

    public function test_disabled_group_and_cancelled_reply_never_search(): void
    {
        $reply = $this->reply(false);
        try {
            app(ChatWebTool::class)->execute('web_search', ['query' => 'Test'], $reply);
            $this->fail('Disabled group searched');
        } catch (RuntimeException) {
            Http::assertNothingSent();
        }
        $reply->topic->group->update(['web_enabled' => true]);
        $reply->update(['status' => 'cancelled']);
        $this->expectException(RuntimeException::class);
        app(ChatWebTool::class)->execute('web_search', ['query' => 'Test'], $reply);
    }

    public function test_search_always_uses_all_languages_even_with_obsolete_model_argument(): void
    {
        $reply = $this->reply();
        Http::fake(['https://search.test/api/search' => Http::response(['success' => true, 'results' => []])]);
        $result = app(ChatWebTool::class)->execute('web_search', ['query' => 'Документация PHP', 'language' => 'ru'], $reply);
        $this->assertSame([], $result['results']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['lang'] === 'all' && $request['q'] === 'Документация PHP');
        $definition = collect(app(ChatWebTool::class)->definitions())->firstWhere('function.name', 'web_search');
        $this->assertArrayNotHasKey('language', $definition['function']['parameters']['properties']);
    }

    public function test_search_does_not_retry_service_errors(): void
    {
        $reply = $this->reply();
        foreach ([401, 403, 429, 503] as $status) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['https://search.test/api/search' => Http::response([], $status)]);
            $result = app(ChatWebTool::class)->execute('web_search', ['query' => 'Test'], $reply);
            $this->assertSame('Поисковый сервис вернул HTTP '.$status, $result['error']);
            Http::assertSentCount(1);
        }
    }

    public function test_fetch_revalidates_redirect_destination_and_never_reaches_internal_host(): void
    {
        $reply = $this->reply();
        $this->partialMock(ChatHttpPolicy::class)->shouldReceive('resolve')->andReturnUsing(fn ($host) => $host === 'docs.example' ? ['93.184.215.14'] : ['31.192.111.158']);
        $this->mock(ChatHttpTransport::class)->shouldReceive('request')->once()->andReturn(['status_code' => 302, 'headers' => ['location' => 'https://127.0.0.1/admin']]);
        $result = app(ChatWebTool::class)->execute('web_fetch', ['url' => 'https://docs.example/page'], $reply);
        $this->assertArrayHasKey('error', $result);
        $this->assertSame('failed', $reply->toolRuns()->first()->status);
    }

    public function test_fetch_follows_relative_redirect_with_get_only_and_pinned_addresses(): void
    {
        $reply = $this->reply();
        $this->partialMock(ChatHttpPolicy::class)->shouldReceive('resolve')->andReturnUsing(fn ($host) => $host === 'docs.example' ? ['93.184.215.14'] : ['31.192.111.158']);
        $transport = $this->mock(ChatHttpTransport::class);
        $transport->shouldReceive('request')->once()->withArgs(fn ($url, $method, $target, $addresses, $headers, $body) => $url === 'https://docs.example/old' && $method === 'GET' && $addresses === ['93.184.215.14'] && ! isset($headers['Authorization']) && $body === null)->andReturn(['status_code' => 301, 'headers' => ['location' => '/new']]);
        $transport->shouldReceive('request')->once()->withArgs(fn ($url, $method) => $url === 'https://docs.example/new' && $method === 'GET')->andReturn(['status_code' => 200, 'body' => 'Documentation', 'headers' => []]);
        $result = app(ChatWebTool::class)->execute('web_fetch', ['url' => 'https://docs.example/old'], $reply);
        $this->assertSame('https://docs.example/new', $result['url']);
        $this->assertTrue($result['redirect_followed']);
    }

    public function test_model_can_search_and_receive_actual_sources(): void
    {
        $reply = $this->reply();
        $reply->update(['status' => 'queued']);
        $call = ['index' => 0, 'id' => 'search_1', 'function' => ['name' => 'web_search', 'arguments' => '{"query":"Test docs"}']];
        $request = 'data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [$call]], 'finish_reason' => 'tool_calls']]])."\n\ndata: [DONE]\n\n";
        $answer = 'data: '.json_encode(['choices' => [['delta' => ['content' => '[Docs](https://docs.example/page)'], 'finish_reason' => 'stop']]])."\n\ndata: [DONE]\n\n";
        Http::fake([
            'https://model.test/v1/chat/completions' => Http::sequence()->push($request)->push($answer),
            'https://search.test/api/search' => Http::response(['success' => true, 'results' => [['title' => 'Docs', 'url' => 'https://docs.example/page', 'content' => 'Snippet']]]),
        ]);
        app()->call([new GenerateChatReply($reply->id), 'handle']);
        $this->assertSame('completed', $reply->fresh()->status);
        $this->assertSame('SEARCH', $reply->toolRuns()->first()->method);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'model.test') && collect($request['messages'])->contains(fn ($message) => $message['role'] === 'tool' && str_contains($message['content'], 'docs.example')));
    }

    public function test_inbox_web_access_can_be_disabled_without_changing_other_fields(): void
    {
        $reply = $this->reply();
        $group = $reply->topic->group;
        $group->update(['is_inbox' => true]);
        $reply->update(['status' => 'completed']);
        $this->actingAs($group->user)->withHeaders(['X-App-Request' => 'Zuratax']);
        $url = "/api/scopes/{$group->scope_id}/chat/groups/{$group->id}";
        $this->patchJson($url, ['web_enabled' => false, 'revision' => 1])->assertOk()->assertJsonPath('data.web_enabled', false);
        $this->patchJson($url, ['title' => 'Changed', 'revision' => 2])->assertUnprocessable();
        $this->assertGreaterThan($reply->id, $reply->topic->fresh()->context_start_id);
    }
}
