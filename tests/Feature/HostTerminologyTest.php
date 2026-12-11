<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostTerminologyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
    }

    public function test_event_resources_expose_hosts_and_legacy_curators()
    {
        $user = User::factory()->create();
        Role::factory()->ofType('host')->create(['user_id' => $user->id]);
        $curator = Role::factory()->ofType('curator')->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)->getJson('/api/events/resources');

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [
                'hosts',
                'curators',
            ],
        ]);
        $hostIds = collect($response->json('data.hosts'))->pluck('id');
        $curatorIds = collect($response->json('data.curators'))->pluck('id');
        $this->assertContains($curator->encodeId(), $hostIds);
        $this->assertContains($curator->encodeId(), $curatorIds);
    }

    public function test_event_api_exposes_host_aliases_while_curator_alias_remains()
    {
        $event = \App\Models\Event::factory()->create();
        $host = $event->creatorRole ?: Role::factory()->ofType('curator')->create();
        $event->creator_role_id = $host->id;
        $event->save();

        $api = $event->fresh()->toApiData();

        $this->assertObjectHasProperty('host_role', $api);
        $this->assertObjectHasProperty('hosted_by', $api);
        $this->assertObjectHasProperty('curator_role', $api);
        $this->assertEquals($api->host_role, $api->curator_role);
    }

    public function test_user_facing_messages_use_host_term_in_english()
    {
        app()->setLocale('en');

        $this->assertSame('Hosts', __('messages.curators'));
        $this->assertSame('Host', __('messages.curator'));
        $this->assertStringNotContainsString('curator', __('messages.create_first_page_prompt'));
    }
}
