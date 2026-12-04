<?php

namespace Tests\Feature;

use App\Jobs\GenerateChatReply;
use App\Models\ChatGroup;
use App\Models\ChatMessage;
use App\Models\ChatTopic;
use App\Models\Scope;
use App\Models\User;
use App\Services\ChatHttpPolicy;
use App\Services\ChatHttpTool;
use App\Services\ChatHttpTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class ChatHttpToolTest extends TestCase
{
    use RefreshDatabase;

    private function reply(): ChatMessage
    {
        config(['chat.api_key' => 'fake', 'chat.base_url' => 'https://model.test/v1']);
        $user = User::factory()->create();
        $scope = Scope::factory()->create(['owner_id' => $user->id]);
        $group = ChatGroup::factory()->create(['scope_id' => $scope->id, 'user_id' => $user->id,
            'http_rules' => [['url' => 'https://dev.example/api', 'methods' => ['GET', 'HEAD', 'POST']]]]);
        $topic = ChatTopic::factory()->create(['chat_group_id' => $group->id]);
        $request = $topic->messages()->create(['role' => 'user', 'content' => 'Проверь API']);

        return $topic->messages()->create(['role' => 'assistant', 'status' => 'running', 'reply_to' => $request->id]);
    }

    private function dns(array $addresses = ['93.184.215.14']): void
    {
        $this->partialMock(ChatHttpPolicy::class, function ($mock) use ($addresses) {
            $mock->shouldReceive('resolve')->andReturnUsing(fn ($host) => $host === 'dev.example' ? $addresses : ['31.192.111.158']);
        });
    }

    public function test_origin_method_and_path_are_checked_before_network(): void
    {
        $policy = new ChatHttpPolicy;
        $rules = [['url' => 'https://dev.example/api', 'methods' => ['GET']]];
        $this->assertSame('/api/test', $policy->authorize('https://dev.example/api/test?q=1', 'GET', $rules)['path']);
        foreach (['http://dev.example/api', 'https://dev.example:444/api', 'https://other.example/api', 'https://dev.example/apix', 'https://dev.example/api/../admin', 'https://dev.example/api/%2e%2e/admin', 'https://dev.example/api%2fadmin', 'https://dev.example/api/%252e', 'https://a@dev.example/api', 'file:///etc/passwd', 'https://zuratax.com/api/tasks'] as $url) {
            try {
                $policy->authorize($url, 'GET', $rules);
                $this->fail("Allowed $url");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(RuntimeException::class);
        $policy->authorize('https://dev.example/api', 'POST', $rules);
    }

    public function test_internal_metadata_mapped_and_protected_dns_addresses_are_rejected(): void
    {
        foreach (['127.0.0.1', '10.0.0.1', '172.16.0.1', '192.168.50.230', '169.254.169.254', '100.100.100.200', '0.0.0.0', '224.0.0.1', '::1', '::ffff:127.0.0.1', '31.192.111.158'] as $ip) {
            $policy = new class($ip) extends ChatHttpPolicy
            {
                public function __construct(private string $ip) {}

                public function resolve(string $host): array
                {
                    return $host === 'target.example' ? [$this->ip] : ['31.192.111.158'];
                }
            };
            try {
                $policy->publicAddresses('target.example');
                $this->fail("Allowed $ip");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_post_is_persisted_and_never_resent_on_retry(): void
    {
        $reply = $this->reply();
        $this->dns();
        $this->mock(ChatHttpTransport::class)->shouldReceive('request')->once()->andReturn(['status_code' => 201, 'body' => 'created']);
        $tool = app(ChatHttpTool::class);
        $args = ['method' => 'POST', 'url' => 'https://dev.example/api', 'body' => '{"test":true}'];
        $this->assertSame(201, $tool->execute($args, $reply)['status_code']);
        $retry = $reply->topic->messages()->create(['role' => 'assistant', 'status' => 'running', 'reply_to' => $reply->reply_to]);
        $this->assertTrue($tool->execute($args, $retry)['reused']);
        $this->assertSame('reused', $retry->toolRuns()->first()->status);
    }

    public function test_unknown_post_outcome_is_not_retried(): void
    {
        $reply = $this->reply();
        $this->dns();
        $this->mock(ChatHttpTransport::class)->shouldReceive('request')->once()->andThrow(new RuntimeException('Timeout'));
        $tool = app(ChatHttpTool::class);
        $args = ['method' => 'POST', 'url' => 'https://dev.example/api'];
        $this->assertTrue($tool->execute($args, $reply)['outcome_unknown']);
        $this->assertTrue($tool->execute($args, $reply)['reused']);
    }

    public function test_authentication_headers_and_cancelled_replies_cannot_send_requests(): void
    {
        $reply = $this->reply();
        $this->mock(ChatHttpTransport::class)->shouldNotReceive('request');
        try {
            app(ChatHttpTool::class)->execute(['method' => 'GET', 'url' => 'https://dev.example/api', 'headers' => ['Authorization' => 'secret']], $reply);
            $this->fail('Authorization header accepted');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        $reply->update(['status' => 'cancelled']);
        $this->expectException(RuntimeException::class);
        app(ChatHttpTool::class)->execute(['method' => 'GET', 'url' => 'https://dev.example/api'], $reply);
    }

    public function test_current_group_rules_are_revalidated(): void
    {
        $reply = $this->reply();
        $reply->topic->group->update(['http_rules' => []]);
        $this->mock(ChatHttpTransport::class)->shouldNotReceive('request');
        $this->expectException(RuntimeException::class);
        app(ChatHttpTool::class)->execute(['method' => 'GET', 'url' => 'https://dev.example/api'], $reply);
    }

    public function test_streamed_tool_call_executes_and_returns_result_to_model_and_chat(): void
    {
        $reply = $this->reply();
        $reply->update(['status' => 'queued']);
        $this->dns();
        $this->mock(ChatHttpTransport::class)->shouldReceive('request')->once()->withArgs(fn ($url, $method, $target, $addresses) => $method === 'HEAD' && $addresses === ['93.184.215.14'])->andReturn(['status_code' => 200, 'body' => '', 'headers' => ['content-type' => 'application/json']]);
        $first = 'data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_1', 'function' => ['name' => 'http_request', 'arguments' => '{"method":"HEAD",']]]]]]])."\n\n";
        $first .= 'data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'function' => ['arguments' => '"url":"https://dev.example/api"}']]]], 'finish_reason' => 'tool_calls']]])."\n\ndata: [DONE]\n\n";
        $second = 'data: '.json_encode(['choices' => [['delta' => ['content' => 'HTTP 200'], 'finish_reason' => 'stop']]])."\n\ndata: [DONE]\n\n";
        Http::preventStrayRequests();
        Http::fake(['https://model.test/v1/chat/completions' => Http::sequence()->push($first)->push($second)]);
        app()->call([new GenerateChatReply($reply->id), 'handle']);
        $this->assertSame('completed', $reply->fresh()->status);
        $this->assertSame('HTTP 200', $reply->fresh()->content);
        $this->assertSame(200, $reply->toolRuns()->first()->result['status_code']);
        Http::assertSent(fn ($request) => collect($request['messages'])->contains(fn ($message) => $message['role'] === 'tool' && str_contains($message['content'], '200')));
        $group = $reply->topic->group;
        $this->actingAs($group->user)->withHeaders(['X-App-Request' => 'Zuratax'])->getJson("/api/scopes/{$group->scope_id}/chat/topics/{$reply->chat_topic_id}")
            ->assertOk()->assertJsonPath('data.messages.1.tool_runs.0.result.status_code', 200);
    }

    public function test_rules_can_be_saved_by_group_owner_and_validate_urls(): void
    {
        $reply = $this->reply();
        $reply->update(['status' => 'completed']);
        $group = $reply->topic->group;
        $this->actingAs($group->user)->withHeaders(['X-App-Request' => 'Zuratax']);
        $url = "/api/scopes/{$group->scope_id}/chat/groups/{$group->id}";
        $this->patchJson($url, ['revision' => 1, 'http_rules' => [['url' => 'https://dev.example/health', 'methods' => ['HEAD']]]])->assertOk()->assertJsonPath('data.http_rules.0.methods.0', 'HEAD');
        $this->patchJson($url, ['revision' => 2, 'http_rules' => [['url' => 'https://zuratax.com/api', 'methods' => ['POST']]]])->assertUnprocessable();
        $this->actingAs(User::factory()->create())->patchJson($url, ['revision' => 2, 'http_rules' => []])->assertForbidden();
    }
}
