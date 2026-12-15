<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleTicket;
use App\Models\SaleTicketEntry;
use App\Models\SystemRole;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Utils\UrlUtils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventScannerAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $scanner;
    private Event $event;
    private Event $otherEvent;
    private Sale $sale;
    private SaleTicketEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->owner->systemRoles()->sync([SystemRole::where('slug', 'viewer')->sole()->id]);
        app(AuthorizationService::class)->forgetUserPermissions($this->owner);
        $this->scanner = User::factory()->create(['api_key' => Str::random(40)]);
        $this->scanner->systemRoles()->attach(SystemRole::where('slug', 'scanner')->sole());
        $this->event = Event::factory()->create(['user_id' => $this->owner->id, 'timezone' => 'UTC']);
        $this->otherEvent = Event::factory()->create(['user_id' => $this->owner->id, 'timezone' => 'UTC']);
        $this->event->scanners()->attach($this->scanner);
        $this->sale = Sale::factory()->create([
            'event_id' => $this->event->id,
            'event_date' => now('UTC')->toDateString(),
            'status' => 'paid',
        ]);
        $ticket = Ticket::factory()->create(['event_id' => $this->event->id]);
        $saleTicket = SaleTicket::factory()->create(['sale_id' => $this->sale->id, 'ticket_id' => $ticket->id]);
        $this->entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
    }

    public function test_event_actions_and_scanning_still_require_api_authentication()
    {
        $eventId = UrlUtils::encodeId($this->event->id);
        $this->getJson('/api/events')->assertUnauthorized();
        $this->postJson('/api/events/' . $eventId . '/clone')->assertUnauthorized();
        $this->patchJson('/api/events/' . $eventId, ['name' => 'Forbidden edit'])->assertUnauthorized();
        $this->postJson('/api/events/' . $eventId . '/owner', [
            'owner_id' => UrlUtils::encodeId($this->scanner->id),
        ])->assertUnauthorized();
        $this->deleteJson('/api/events/' . $eventId)->assertUnauthorized();
        $this->postJson('/api/tickets/scan', ['code' => $this->entry->secret])->assertUnauthorized();
        $this->assertNull($this->entry->fresh()->scanned_at);
    }

    public function test_api_lists_only_assigned_events_with_scan_only_actions_and_revokes_access()
    {
        $this->event->cloneForUser($this->owner);
        $this->withHeader('X-API-Key', $this->scanner->api_key);
        $this->getJson('/api/events')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', UrlUtils::encodeId($this->event->id))
            ->assertJsonPath('data.0.permissions', [
                'can_edit' => false,
                'can_clone' => false,
                'can_delete' => false,
                'can_transfer_owner' => false,
                'can_scan' => true,
            ]);

        $this->event->scanners()->detach($this->scanner);
        $this->getJson('/api/events')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/tickets/scan', ['code' => $this->entry->secret])->assertForbidden();
        $this->assertNull($this->entry->fresh()->scanned_at);
    }

    public function test_api_scanner_admits_once_and_rejects_wrong_or_unassigned_events()
    {
        $this->withHeader('X-API-Key', $this->scanner->api_key);
        $this->postJson('/api/tickets/scan', [
            'code' => $this->entry->secret,
            'event_id' => UrlUtils::encodeId($this->otherEvent->id),
        ])->assertStatus(409)->assertJsonPath('code', 'wrong_event');
        $this->assertNull($this->entry->fresh()->scanned_at);

        $this->postJson('/api/tickets/scan', [
            'code' => $this->entry->secret,
            'event_id' => UrlUtils::encodeId($this->event->id),
        ])->assertCreated();
        $this->postJson('/api/tickets/scan', ['code' => $this->entry->secret])
            ->assertStatus(409)->assertJsonPath('code', 'already_used');

        $this->event->scanners()->detach($this->scanner);
        $this->postJson('/api/tickets/scan', ['code' => $this->entry->secret])->assertForbidden();
    }

    public function test_scanner_cannot_edit_clone_transfer_delete_or_manage_purchasers()
    {
        $this->withHeader('X-API-Key', $this->scanner->api_key);
        $eventId = UrlUtils::encodeId($this->event->id);
        $this->patchJson('/api/events/' . $eventId, ['name' => 'Forbidden edit'])->assertForbidden();
        $this->postJson('/api/events/' . $eventId . '/clone')->assertForbidden();
        $this->postJson('/api/events/' . $eventId . '/owner', [
            'owner_id' => UrlUtils::encodeId($this->scanner->id),
        ])->assertForbidden();
        $this->deleteJson('/api/events/' . $eventId)->assertForbidden();
        $this->patchJson('/api/tickets/' . UrlUtils::encodeId($this->sale->id), [
            'action' => 'cancel',
        ])->assertForbidden();
        $this->getJson('/api/tickets')->assertForbidden();
        $this->assertSame($this->owner->id, $this->event->fresh()->user_id);
        $this->assertSame('paid', $this->sale->fresh()->status);
        $this->assertNull($this->entry->fresh()->scanned_at);
    }

    public function test_web_scanning_is_scoped_and_purchaser_exports_are_denied()
    {
        $this->actingAs($this->scanner);
        $this->get(route('ticket.scan'))->assertOk();
        $this->get(route('events.sales.export', [
            'hash' => UrlUtils::encodeId($this->event->id), 'format' => 'csv',
        ]))->assertForbidden();
        $this->postJson(route('ticket.scanned', [
            UrlUtils::encodeId($this->event->id), $this->entry->secret,
        ]))->assertOk()->assertJsonMissingPath('error');
        $this->assertNotNull($this->entry->fresh()->scanned_at);

        $this->event->scanners()->detach($this->scanner);
        $this->postJson(route('ticket.scanned', [
            UrlUtils::encodeId($this->event->id), $this->entry->secret,
        ]))->assertJsonPath('error', __('messages.you_are_not_authorized_to_scan_this_ticket'));
        $this->putJson(route('events.scanners.update', [
            'hash' => UrlUtils::encodeId($this->event->id),
        ]), ['scanner_ids' => [$this->scanner->id]])->assertForbidden();
    }

    public function test_web_navigation_hides_unavailable_resource_sections_but_keeps_personal_tickets()
    {
        config(['app.hosted' => true]);
        $this->actingAs($this->scanner)->get(route('home'))->assertOk()
            ->assertSee(route('ticket.scan'), false)
            ->assertSee(route('tickets'), false)
            ->assertDontSee(route('role.venues'), false)
            ->assertDontSee(route('role.curators'), false)
            ->assertDontSee(route('media.index'), false)
            ->assertDontSee(route('sales'), false);

        $this->actingAs($this->owner)->get(route('home'))->assertOk()
            ->assertSee(route('role.venues'), false)
            ->assertSee(route('sales'), false);

        $venue = Role::factory()->ofType('venue')->create();
        $venue->members()->attach($this->scanner, ['level' => 'admin']);
        $this->actingAs($this->scanner)->get(route('home'))->assertOk()
            ->assertSee(route('role.venues'), false)
            ->assertDontSee(route('role.curators'), false);
    }

    public function test_only_owner_can_assign_active_scanners_and_transfer_ownership()
    {
        $collaborator = User::factory()->create();
        $collaborator->systemRoles()->attach(SystemRole::where('slug', 'viewer')->sole());
        $role = Role::factory()->ofType('curator')->create();
        $role->members()->attach($collaborator, ['level' => 'admin']);
        $this->event->roles()->attach($role, ['is_accepted' => true]);
        $route = route('events.scanners.update', ['hash' => UrlUtils::encodeId($this->event->id)]);

        $this->actingAs($collaborator)->putJson($route, ['scanner_ids' => []])->assertForbidden();
        $this->actingAs($this->owner)->put($route, ['scanner_ids' => []])->assertRedirect();
        $this->assertSame(0, $this->event->scanners()->count());
        $this->put($route, ['scanner_ids' => [$this->scanner->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->event->scanners()->count());
        $this->putJson($route, ['scanner_ids' => [$collaborator->id]])->assertUnprocessable();
        $this->assertSame(1, $this->event->scanners()->count());

        foreach (['inactive', 'deleted'] as $state) {
            $invalidScanner = User::factory()->create(['status' => $state === 'inactive' ? 'inactive' : 'active']);
            $invalidScanner->systemRoles()->attach(SystemRole::where('slug', 'scanner')->sole());
            if ($state === 'deleted') {
                $invalidScanner->delete();
            }
            $this->putJson($route, ['scanner_ids' => [$invalidScanner->id]])->assertUnprocessable();
            $this->assertSame(1, $this->event->scanners()->count());
        }

        $transfer = route('events.owner.transfer', ['hash' => UrlUtils::encodeId($this->event->id)]);
        $this->actingAs($collaborator)->post($transfer, [
            'owner_id' => UrlUtils::encodeId($collaborator->id),
        ])->assertSessionHas('error');
        $this->assertSame($this->owner->id, $this->event->fresh()->user_id);
        $this->actingAs($this->owner)->post($transfer, [
            'owner_id' => UrlUtils::encodeId($collaborator->id),
        ])->assertSessionHas('message', __('messages.event_owner_changed'));
        $this->assertSame($collaborator->id, $this->event->fresh()->user_id);
        $this->putJson($route, ['scanner_ids' => []])->assertForbidden();
        $this->actingAs($collaborator)->put($route, ['scanner_ids' => []])->assertRedirect();
        $this->assertSame(0, $this->event->scanners()->count());
    }

    public function test_inactive_accounts_and_removed_scanner_roles_cannot_scan()
    {
        $this->withHeader('X-API-Key', $this->scanner->api_key);
        $this->scanner->update(['status' => 'inactive']);
        $this->postJson('/api/tickets/scan', ['code' => $this->entry->secret])->assertForbidden();
        $this->scanner->update(['status' => 'active']);
        $this->scanner->systemRoles()->detach();
        app(AuthorizationService::class)->forgetUserPermissions($this->scanner);
        $this->postJson('/api/tickets/scan', ['code' => $this->entry->secret])->assertForbidden();
        $this->assertNull($this->entry->fresh()->scanned_at);
    }

    public function test_system_admin_retains_the_event_override()
    {
        $admin = User::factory()->create(['api_key' => Str::random(40)]);
        $admin->systemRoles()->attach(SystemRole::where('slug', 'superadmin')->sole());
        $this->actingAs($admin)->get(route('event.view', [
            'hash' => UrlUtils::encodeId($this->event->id),
        ]))->assertOk();
        $this->withHeader('X-API-Key', $admin->api_key)
            ->postJson('/api/tickets/scan', ['code' => $this->entry->secret])->assertCreated();
    }
}
