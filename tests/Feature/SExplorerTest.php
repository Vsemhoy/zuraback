<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SExplorerTest extends TestCase
{
    use RefreshDatabase;

    private function login(): void
    {
        $this->actingAs(User::factory()->create())->withHeaders(['X-App-Request' => 'Zuratax', 'Accept' => 'application/json']);
        config(['sexplorer.base_url' => 'https://catalog.test', 'sexplorer.api_key' => 'private-test-key', 'sexplorer.proxy' => null]);
        Http::preventStrayRequests();
    }

    public function test_catalog_requires_login(): void
    {
        Http::preventStrayRequests();
        $this->withHeaders(['X-App-Request' => 'Zuratax'])->getJson('/api/sexplorer/topics')->assertUnauthorized();
        $this->postJson('/api/sexplorer/topics/1/download-link')->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_topics_forward_only_supported_filters_and_hide_internal_fields(): void
    {
        $this->login();
        Http::fake(['catalog.test/*' => Http::response(['items' => [['id' => 7, 'title' => 'Film', 'error' => 'private debug', 'path' => '/secret', 'torrent_available' => true]], 'next_cursor' => 7])]);
        $this->getJson('/api/sexplorer/topics?category=movies&status=ready&after=3&url=https://evil.test')->assertOk()->assertJsonPath('next_cursor', 7)->assertJsonMissingPath('items.0.error')->assertJsonMissingPath('items.0.path');
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer private-test-key') && $request['after'] == 3 && $request['category'] === 'movies' && $request['limit'] === 50 && ! isset($request['url']));
    }

    public function test_status_exposes_progress_without_raw_errors(): void
    {
        $this->login();
        Http::fake(['catalog.test/*' => Http::response(['sources' => [['id' => 'rutracker', 'state' => ['status' => 'partial', 'error' => 'secret'], 'sections' => [['section' => '4', 'last_complete' => 123, 'last_error' => null]], 'discovered_sections' => [['section' => '4', 'name' => 'Animation', 'last_visit' => 123]]]], 'counts' => [], 'latest_scan' => null])]);
        $this->getJson('/api/sexplorer/status')->assertOk()->assertJsonPath('sources.0.sections.0.last_complete', 123)->assertJsonPath('sources.0.has_error', true)->assertJsonMissingPath('sources.0.state.error');
    }

    public function test_links_are_temporary_and_restricted_to_configured_service(): void
    {
        $this->login();
        Http::fakeSequence()->push(['url' => 'https://catalog.test/d/abc', 'expires_at' => 123, 'size' => 42])->push(['url' => 'https://evil.test/d/abc']);
        $this->postJson('/api/sexplorer/topics/7/download-link')->assertOk()->assertJsonPath('url', 'https://catalog.test/d/abc')->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/sexplorer/topics/7/download-link')->assertStatus(502);
    }

    public function test_invalid_filters_and_service_failures_are_safe(): void
    {
        $this->login();
        $this->getJson('/api/sexplorer/topics?after=-1&status=invalid')->assertUnprocessable();
        Http::assertNothingSent();
        Http::fake(['catalog.test/*' => Http::response(['error' => 'secret'], 401)]);
        $this->getJson('/api/sexplorer/status')->assertStatus(503)->assertDontSee('secret');
        config(['sexplorer.api_key' => null]);
        $this->getJson('/api/sexplorer/status')->assertStatus(503);
    }
}
