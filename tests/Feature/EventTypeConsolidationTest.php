<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventType;
use App\Models\Scope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventTypeConsolidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_consolidation_preserves_english_ids_and_all_event_links_without_recreating_duplicates(): void
    {
        $owner = User::factory()->create();
        $scope = Scope::factory()->create(['owner_id' => $owner->id]);
        $russian = EventType::create(['scope_id' => $scope->id, 'name' => 'Заявка', 'code' => 'request']);
        $english = EventType::create(['scope_id' => $scope->id, 'name' => 'Task', 'code' => 'old_task']);
        $info = EventType::create(['scope_id' => $scope->id, 'name' => 'Info', 'code' => 'old_info']);
        $event = Event::factory()->create(['scope_id' => $scope->id, 'created_by' => $owner->id, 'type_id' => $russian->id]);
        $event->delete();
        $migration = require database_path('migrations/2026_11_29_231108_consolidate_eventor_default_types.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseMissing('event_types', ['id' => $russian->id]);
        $this->assertDatabaseHas('event_types', ['id' => $english->id, 'name' => 'Task', 'code' => 'request']);
        $this->assertDatabaseHas('events', ['id' => $event->id, 'type_id' => $english->id]);
        $this->assertDatabaseHas('event_types', ['id' => $info->id, 'name' => 'Info']);
        $this->actingAs($owner)->withHeaders(['X-App-Request' => 'Zuratax']);
        $this->getJson("/api/scopes/{$scope->id}/event-types")->assertOk();
        $this->getJson("/api/scopes/{$scope->id}/event-types")->assertOk();
        $this->assertSame(1, EventType::where('scope_id', $scope->id)->where('name', 'Task')->count());
        $this->assertSame(0, EventType::where('scope_id', $scope->id)->where('name', 'Заявка')->count());
    }
}
