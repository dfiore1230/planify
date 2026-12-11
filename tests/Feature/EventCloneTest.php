<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventNotificationSetting;
use App\Models\Sale;
use App\Models\SaleTicket;
use App\Models\SaleTicketEntry;
use App\Models\Ticket;
use App\Models\User;
use App\Utils\UrlUtils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventCloneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
    }

    public function test_clone_copies_configuration_but_resets_transaction_and_external_state()
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'published_at' => now(),
            'google_event_id' => 'google-calendar-id',
            'registration_url' => 'https://example.test/register',
            'event_password_hash' => bcrypt('old-secret'),
        ]);
        $ticket = Ticket::factory()->create([
            'event_id' => $event->id,
            'sold' => json_encode(['2026-12-10' => 3]),
        ]);
        $sale = Sale::factory()->create([
            'event_id' => $event->id,
            'secret' => 'order-secret',
        ]);
        $saleTicket = SaleTicket::factory()->create([
            'sale_id' => $sale->id,
            'ticket_id' => $ticket->id,
            'quantity' => 3,
        ]);
        SaleTicketEntry::factory()->create([
            'sale_ticket_id' => $saleTicket->id,
            'secret' => 'entry-secret',
            'scanned_at' => now(),
        ]);
        EventNotificationSetting::create([
            'event_id' => $event->id,
            'settings' => ['channels' => ['email']],
        ]);

        $clone = $event->cloneForUser($owner);

        $this->assertNotSame($event->id, $clone->id);
        $this->assertSame($owner->id, $clone->user_id);
        $this->assertNull($clone->published_at);
        $this->assertNull($clone->google_event_id);
        $this->assertNull($clone->registration_url);
        $this->assertNull($clone->event_password_hash);
        $this->assertNotSame($event->slug, $clone->slug);
        $this->assertSame($event->roles()->count(), $clone->roles()->count());
        $this->assertSame(0, $clone->sales()->count());
        $this->assertSame(0, $clone->invites()->count());
        $this->assertSame(0, $clone->comments()->count());
        $this->assertSame(1, $clone->tickets()->count());
        $this->assertNull($clone->tickets()->first()->sold);
        $this->assertNotNull($clone->notificationSetting);
        $this->assertSame(['channels' => ['email']], $clone->notificationSetting->settings);
    }

    public function test_api_clone_requires_edit_permission()
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->postJson('/api/events/' . UrlUtils::encodeId($event->id) . '/clone')
            ->assertForbidden();

        $this->assertSame(1, Event::whereKey($event->id)->count());
    }

    public function test_owner_can_clone_through_api_and_owner_is_initiator()
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);

        $response = $this->actingAs($owner)
            ->postJson('/api/events/' . UrlUtils::encodeId($event->id) . '/clone');

        $response->assertCreated()->assertJsonStructure(['data', 'meta']);
        $cloneId = $response->json('data.id');
        $this->assertNotSame(UrlUtils::encodeId($event->id), $cloneId);

        $clone = Event::find(UrlUtils::decodeId($cloneId));
        $this->assertNotNull($clone);
        $this->assertSame($owner->id, $clone->user_id);
        $this->assertNull($clone->published_at);
        $this->assertSame(2, Event::count());
    }

    public function test_web_clone_is_idempotent_only_per_confirmation_request()
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $hash = UrlUtils::encodeId($event->id);

        $first = $this->actingAs($owner)
            ->post(route('events.clone', ['hash' => $hash]));
        $first->assertRedirect();

        $second = $this->actingAs($owner)
            ->post(route('events.clone', ['hash' => $hash]));
        $second->assertRedirect();

        $this->assertSame(3, Event::count());
    }
}
