<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Role;
use App\Utils\UrlUtils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_feed_is_disabled_until_instance_opts_in(): void
    {
        config(['event_discovery.publishing_enabled' => false]);

        $this->getJson('/api/discovery/events')->assertNotFound();
    }

    public function test_feed_only_exposes_eligible_events_and_minimal_fields(): void
    {
        config(['event_discovery.publishing_enabled' => true]);
        $host = Role::factory()->ofType('curator')->create([
            'is_deleted' => false,
            'is_unlisted' => false,
        ]);
        $public = $this->eventFor($host);
        $this->eventFor($host, ['discovery_enabled' => false]);
        $this->eventFor($host, ['event_password_hash' => 'protected']);
        $this->eventFor($host, ['event_password' => 'legacy-password']);
        $this->eventFor($host, ['starts_at' => now()->subDay()]);
        $this->eventFor($host, ['days_of_week' => '1000000', 'event_password_hash' => 'protected']);
        $hiddenHost = Role::factory()->ofType('curator')->create(['is_unlisted' => true]);
        $this->eventFor($hiddenHost);

        $response = $this->getJson('/api/discovery/events')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', UrlUtils::encodeId($public->id))
            ->assertJsonMissingPath('data.0.event_password')
            ->assertJsonMissingPath('data.0.event_password_hash')
            ->assertJsonMissingPath('data.0.user_id');
        $response->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_event_owner_can_opt_out_without_other_edits_reenabling_discovery(): void
    {
        config(['event_discovery.publishing_enabled' => true]);
        $host = Role::factory()->ofType('curator')->create([
            'is_deleted' => false,
            'is_unlisted' => false,
        ]);
        $event = $this->eventFor($host, ['is_in_person' => true]);
        $venue = Role::factory()->ofType('venue')->create();
        $event->roles()->attach($venue->id, ['is_accepted' => true]);
        $event->user->update(['api_key' => Str::random(40)]);
        $url = '/api/events/'.UrlUtils::encodeId($event->id);

        $this->withHeaders(['X-API-Key' => $event->user->api_key])
            ->patchJson($url, ['discovery_enabled' => false])->assertOk();
        $this->assertFalse($event->fresh()->discovery_enabled);
        $this->patchJson($url, ['name' => 'Updated event'])->assertOk();
        $this->assertFalse($event->fresh()->discovery_enabled);
        $this->getJson('/api/discovery/events')->assertJsonCount(0, 'data');
    }

    public function test_feed_includes_public_venue_location_without_street_address(): void
    {
        config(['event_discovery.publishing_enabled' => true]);
        $host = Role::factory()->ofType('curator')->create([
            'is_deleted' => false,
            'is_unlisted' => false,
        ]);
        $event = $this->eventFor($host, ['is_in_person' => true]);
        $venue = Role::factory()->ofType('venue')->create([
            'is_deleted' => false,
            'is_unlisted' => false,
            'city' => 'Albany',
            'geo_lat' => '42.6526',
            'geo_lon' => '-73.7562',
        ]);
        $event->roles()->attach($venue->id, ['is_accepted' => true]);

        $this->getJson('/api/discovery/events')->assertOk()
            ->assertJsonPath('data.0.city', 'Albany')
            ->assertJsonPath('data.0.latitude', 42.6526)
            ->assertJsonPath('data.0.longitude', -73.7562)
            ->assertJsonMissingPath('data.0.address1');
    }

    public function test_recurring_events_publish_the_next_local_occurrence(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-03-08 13:30:00', 'UTC'));
        config(['event_discovery.publishing_enabled' => true]);
        $host = Role::factory()->ofType('curator')->create(['is_deleted' => false, 'is_unlisted' => false]);
        $event = $this->eventFor($host, [
            'starts_at' => '2026-02-22 14:00:00',
            'timezone' => 'America/New_York',
            'days_of_week' => '1000000',
        ]);
        $future = $this->eventFor($host, [
            'starts_at' => '2026-03-22 13:00:00',
            'timezone' => 'America/New_York',
            'days_of_week' => '1000000',
        ]);
        $this->eventFor($host, ['days_of_week' => '0000000']);
        $this->eventFor($host, ['days_of_week' => 'invalid']);

        $data = collect($this->getJson('/api/discovery/events')->assertOk()->json('data'))->keyBy('id');
        $this->assertCount(2, $data);
        $this->assertSame('2026-03-15T13:00:00+00:00', $data[UrlUtils::encodeId($event->id)]['starts_at']);
        $this->assertSame('2026-03-22T13:00:00+00:00', $data[UrlUtils::encodeId($future->id)]['starts_at']);
        $this->assertStringContainsString('date=2026-03-15', $data[UrlUtils::encodeId($event->id)]['url']);
    }

    private function eventFor(Role $host, array $attributes = []): Event
    {
        $event = Event::factory()->create(array_merge([
            'creator_role_id' => $host->id,
            'starts_at' => now()->addDay(),
            'event_password' => null,
            'event_password_hash' => null,
        ], $attributes));
        $event->roles()->attach($host->id, ['is_accepted' => true]);

        return $event;
    }
}
