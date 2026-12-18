<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Models\SystemRole;
use App\Models\Sale;
use App\Models\Ticket;
use App\Models\SaleTicket;
use App\Models\SaleTicketEntry;
use App\Services\Authorization\AuthorizationService;
use App\Utils\UrlUtils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
    }

    public function test_real_api_middleware_preserves_event_level_rights_without_global_admin()
    {
        $this->withMiddleware();
        Notification::fake();
        $viewerRole = SystemRole::where('slug', 'viewer')->sole();
        $users = collect(range(1, 4))->map(function () use ($viewerRole) {
            $user = User::factory()->create(['api_key' => Str::random(40)]);
            $user->systemRoles()->sync([$viewerRole->id]);
            app(AuthorizationService::class)->forgetUserPermissions($user);
            return $user;
        });
        [$owner, $collaborator, $follower, $outsider] = $users->all();
        $role = Role::factory()->ofType('curator')->create();
        $role->members()->attach($owner, ['level' => 'owner']);
        $role->members()->attach($collaborator, ['level' => 'admin']);
        $role->followers()->attach($follower, ['level' => 'follower']);
        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'creator_role_id' => $role->id,
            'event_url' => 'https://example.test/event',
            'timezone' => 'UTC',
        ]);
        $event->roles()->attach($role, ['is_accepted' => true]);
        $eventId = UrlUtils::encodeId($event->id);
        $ticket = Ticket::factory()->create(['event_id' => $event->id]);
        $sale = Sale::factory()->create(['event_id' => $event->id, 'event_date' => now('UTC')->toDateString()]);
        $saleTicket = SaleTicket::factory()->create(['sale_id' => $sale->id, 'ticket_id' => $ticket->id]);

        foreach ([$owner, $collaborator] as $user) {
            $this->assertFalse($user->isAdmin());
            $this->withHeader('X-API-Key', $user->api_key)
                ->getJson('/api/events')->assertOk()->assertJsonPath('data.0.id', $eventId)
                ->assertJsonPath('data.0.permissions.can_edit', true)
                ->assertJsonPath('data.0.permissions.can_scan', true)
                ->assertJsonPath('data.0.permissions.can_transfer_owner', $user->id === $owner->id);
            $edit = $this->patchJson('/api/events/' . $eventId, [
                'name' => 'Event-level edit',
                'event_url' => 'https://example.test/event',
            ]);
            $this->assertSame(200, $edit->status(), $edit->getContent());
            $clone = $this->postJson('/api/events/' . $eventId . '/clone')->assertCreated();
            $this->deleteJson('/api/events/' . $clone->json('data.id'))->assertOk();
            $entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
            $this->postJson('/api/tickets/scan', [
                'code' => $entry->secret,
                'event_id' => $eventId,
            ])->assertCreated();
        }

        $this->postJson('/api/events/' . $eventId . '/owner', [
            'owner_id' => UrlUtils::encodeId($collaborator->id),
        ])->assertForbidden();

        foreach ([$follower, $outsider] as $user) {
            $this->withHeader('X-API-Key', $user->api_key)->getJson('/api/events')
                ->assertOk()->assertJsonCount(0, 'data');
            $this->patchJson('/api/events/' . $eventId, ['name' => 'Denied'])->assertForbidden();
            $this->postJson('/api/events/' . $eventId . '/clone')->assertForbidden();
            $this->postJson('/api/events/' . $eventId . '/owner', [
                'owner_id' => UrlUtils::encodeId($collaborator->id),
            ])->assertForbidden();
            $this->deleteJson('/api/events/' . $eventId)->assertForbidden();
            $entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
            $this->postJson('/api/tickets/scan', ['code' => $entry->secret])->assertForbidden();
            $this->assertNull($entry->fresh()->scanned_at);
        }

        $this->withHeader('X-API-Key', $owner->api_key)
            ->postJson('/api/events/' . $eventId . '/owner', [
                'owner_id' => UrlUtils::encodeId($collaborator->id),
            ])->assertOk();
        $this->assertSame($collaborator->id, $event->fresh()->user_id);
        $this->postJson('/api/events/' . $eventId . '/owner', [
            'owner_id' => UrlUtils::encodeId($owner->id),
        ])->assertForbidden();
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

    public function test_api_partial_update_preserves_online_location_and_rejects_removing_last_location()
    {
        Notification::fake();
        $owner = User::factory()->create();
        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'is_in_person' => false,
            'is_online' => true,
            'event_url' => 'https://example.test/stream',
        ]);
        $url = '/api/events/' . UrlUtils::encodeId($event->id);
        $this->actingAs($owner)->patchJson($url, ['name' => 'Updated online event'])->assertOk();
        $this->assertSame('https://example.test/stream', $event->fresh()->event_url);
        $this->assertTrue($event->fresh()->is_online);
        $this->patchJson($url, ['event_url' => null])->assertStatus(422);
        $this->assertSame('https://example.test/stream', $event->fresh()->event_url);
    }

    public function test_api_partial_updates_preserve_and_transition_hybrid_locations()
    {
        Notification::fake();
        $owner = User::factory()->create();
        $venue = Role::factory()->ofType('venue')->create();
        $host = Role::factory()->ofType('curator')->create();
        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'is_in_person' => true,
            'is_online' => true,
            'event_url' => 'https://example.test/stream',
        ]);
        $event->roles()->attach([$venue->id => ['is_accepted' => true], $host->id => ['is_accepted' => true]]);
        $url = '/api/events/' . UrlUtils::encodeId($event->id);

        $this->actingAs($owner)->patchJson($url, ['name' => 'Hybrid'])->assertOk();
        $this->assertSame($venue->id, $event->fresh()->venue->id);
        $this->assertSame('https://example.test/stream', $event->fresh()->event_url);
        $this->assertTrue($event->fresh()->roles->contains('id', $host->id));

        $this->patchJson($url, ['event_url' => null])->assertOk();
        $this->assertNull($event->fresh()->event_url);
        $this->assertFalse($event->fresh()->is_online);
        $this->assertSame($venue->id, $event->fresh()->venue->id);

        $this->patchJson($url, [
            'venue_id' => null,
            'event_url' => 'https://example.test/new-stream',
        ])->assertOk();
        $this->assertFalse($event->fresh()->is_in_person);
        $this->assertTrue($event->fresh()->is_online);
        $this->assertSame('https://example.test/new-stream', $event->fresh()->event_url);
        $this->assertTrue($event->fresh()->roles->contains('id', $host->id));
        $this->assertFalse($event->fresh()->roles->contains('id', $venue->id));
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
            'is_in_person' => true,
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
