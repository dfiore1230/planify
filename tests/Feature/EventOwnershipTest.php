<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Utils\UrlUtils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
    }

    public function test_owner_and_admin_collaborator_can_edit_but_follower_cannot()
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $follower = User::factory()->create();
        $role = Role::factory()->ofType('curator')->create();
        $role->members()->attach($owner->id, ['level' => 'owner']);
        $role->members()->attach($admin->id, ['level' => 'admin']);
        $role->followers()->attach($follower->id, ['level' => 'follower']);

        $event = Event::factory()->create(['user_id' => $owner->id]);
        $event->roles()->attach($role->id, ['is_accepted' => true]);

        $this->assertTrue($owner->canEditEvent($event));
        $this->assertTrue($admin->fresh()->canEditEvent($event));
        $this->assertFalse($follower->fresh()->canEditEvent($event));
    }

    public function test_updating_event_tickets_saves_and_redirects_to_event_view()
    {
        $owner = User::factory()->create();
        $venue = Role::factory()->ofType('venue')->create(['user_id' => $owner->id]);
        $venue->members()->attach($owner->id, ['level' => 'owner']);
        $event = Event::factory()->create(['user_id' => $owner->id, 'tickets_enabled' => false]);
        $event->roles()->attach($venue->id, ['is_accepted' => true]);
        $hash = UrlUtils::encodeId($event->id);

        $response = $this->actingAs($owner)->put(route('event.update', [
            'subdomain' => $venue->subdomain,
            'hash' => $hash,
        ]), [
            'name' => $event->name,
            'slug' => $event->slug,
            'timezone' => 'UTC',
            'venue_id' => UrlUtils::encodeId($venue->id),
            'schedule_type' => 'one_time',
            'starts_at' => $event->starts_at,
            'tickets_enabled' => '1',
            'ticket_currency_code' => 'USD',
            'tickets' => [['type' => 'General', 'price' => '0', 'quantity' => '10']],
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('event.view', ['hash' => $hash]));
        $this->assertTrue((bool) $event->fresh()->tickets_enabled);
        $this->assertSame(1, $event->fresh()->tickets()->count());
    }

    public function test_owner_can_transfer_to_admin_collaborator()
    {
        $owner = User::factory()->create();
        $collaborator = User::factory()->create();
        $role = Role::factory()->ofType('curator')->create();
        $role->members()->attach($owner->id, ['level' => 'owner']);
        $role->members()->attach($collaborator->id, ['level' => 'admin']);

        $event = Event::factory()->create(['user_id' => $owner->id]);
        $event->roles()->attach($role->id, ['is_accepted' => true]);

        $event->transferOwnership($collaborator);

        $this->assertSame($collaborator->id, $event->fresh()->user_id);
        $this->assertTrue($collaborator->fresh()->canEditEvent($event->fresh()));
    }

    public function test_transfer_rejects_unrelated_user()
    {
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);

        $this->expectException(\InvalidArgumentException::class);
        $event->transferOwnership($outsider);
    }

    public function test_api_transfer_requires_owner_and_rejects_unrelated_new_owner()
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $outsider = User::factory()->create();
        $role = Role::factory()->ofType('curator')->create();
        $role->members()->attach($owner->id, ['level' => 'owner']);
        $role->members()->attach($admin->id, ['level' => 'admin']);

        $event = Event::factory()->create(['user_id' => $owner->id]);
        $event->roles()->attach($role->id, ['is_accepted' => true]);

        $this->actingAs($owner)
            ->postJson('/api/events/' . UrlUtils::encodeId($event->id) . '/owner', [
                'owner_id' => UrlUtils::encodeId($outsider->id),
            ])
            ->assertUnprocessable();

        $response = $this->actingAs($owner)
            ->postJson('/api/events/' . UrlUtils::encodeId($event->id) . '/owner', [
                'owner_id' => UrlUtils::encodeId($admin->id),
            ]);

        $response->assertOk();
        $this->assertSame($admin->id, $event->fresh()->user_id);
    }

    public function test_api_edit_and_delete_treat_owner_and_admin_collaborator_consistently()
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $follower = User::factory()->create();
        $role = Role::factory()->ofType('curator')->create();
        $role->members()->attach($owner->id, ['level' => 'owner']);
        $role->members()->attach($admin->id, ['level' => 'admin']);
        $role->followers()->attach($follower->id, ['level' => 'follower']);
        $venue = Role::factory()->ofType('venue')->create();

        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'name' => 'Original',
            'venue_id' => $venue->id,
        ]);
        $event->roles()->attach($role->id, ['is_accepted' => true]);
        $event->roles()->attach($venue->id, ['is_accepted' => true]);
        $encodedId = UrlUtils::encodeId($event->id);

        $this->actingAs($admin)
            ->patchJson('/api/events/' . $encodedId, ['name' => 'Collaborator edit'])
            ->assertOk();
        $this->assertSame('Collaborator edit', $event->fresh()->name);

        $this->actingAs($follower)
            ->patchJson('/api/events/' . $encodedId, ['name' => 'Follower edit'])
            ->assertForbidden();
        $this->assertSame('Collaborator edit', $event->fresh()->name);

        $this->actingAs($follower)
            ->deleteJson('/api/events/' . $encodedId)
            ->assertForbidden();
    }

    public function test_event_api_payload_includes_role_permissions()
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $role = Role::factory()->ofType('curator')->create();
        $role->members()->attach($owner->id, ['level' => 'owner']);
        $role->members()->attach($admin->id, ['level' => 'admin']);

        $event = Event::factory()->create(['user_id' => $owner->id]);
        $event->roles()->attach($role->id, ['is_accepted' => true]);

        $this->actingAs($owner);
        $ownerPayload = $event->fresh()->toApiData();
        $this->assertTrue($ownerPayload->permissions['can_edit']);
        $this->assertTrue($ownerPayload->permissions['can_delete']);
        $this->assertTrue($ownerPayload->permissions['can_transfer_owner']);

        $this->actingAs($admin);
        $adminPayload = $event->fresh()->toApiData();
        $this->assertTrue($adminPayload->permissions['can_edit']);
        $this->assertTrue($adminPayload->permissions['can_clone']);
        $this->assertTrue($adminPayload->permissions['can_delete']);
        $this->assertFalse($adminPayload->permissions['can_transfer_owner']);
    }
}
