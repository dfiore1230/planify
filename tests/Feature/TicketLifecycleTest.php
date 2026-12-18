<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleTicket;
use App\Models\SaleTicketEntry;
use App\Models\Ticket;
use App\Utils\UrlUtils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TicketLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_form_uses_local_occurrence_inventory_without_a_date_query()
    {
        config(['app.hosted' => false]);

        foreach ([
            ['America/New_York', '2026-12-15 01:00:00', '2026-12-14'],
            ['Asia/Tokyo', '2026-12-14 16:00:00', '2026-12-15'],
        ] as [$timezone, $startsAt, $date]) {
            $event = Event::factory()->create([
                'starts_at' => $startsAt,
                'timezone' => $timezone,
                'tickets_enabled' => true,
                'ticket_currency_code' => 'USD',
            ]);
            $venue = Role::factory()->ofType('venue')->create(['email_verified_at' => now()]);
            $event->roles()->attach($venue->id, ['is_accepted' => true]);
            Ticket::factory()->create([
                'event_id' => $event->id,
                'quantity' => 5,
                'sold' => json_encode([$date => 2, '2026-12-01' => 1]),
            ]);

            $response = $this->get(route('event.view_guest', [
                'subdomain' => $venue->subdomain,
                'slug' => $event->slug,
                'tickets' => 'true',
            ]));

            $response->assertOk()
                ->assertSee('name="event_date" value="' . $date . '"', false)
                ->assertSee('remainingTicketCapacity: 3', false);
            $this->assertSame(1, preg_match('/tickets:\s*(\[.*\]),/', $response->getContent(), $matches));
            $tickets = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(3, $tickets[0]['quantity']);
            $this->assertSame(3, $event->getTotalTicketsSold());
            $this->assertSame(2, $event->getRemainingTicketQuantity());
        }
    }

    public function test_checkout_checks_default_occurrence_before_creating_a_sale()
    {
        Mail::fake();
        Notification::fake();

        foreach (['individual', 'combined'] as $mode) {
            $event = Event::factory()->create([
                'starts_at' => '2026-12-15 01:00:00',
                'timezone' => 'America/New_York',
                'total_tickets_mode' => $mode,
            ]);
            $ticket = Ticket::factory()->create([
                'event_id' => $event->id,
                'quantity' => 5,
                'sold' => json_encode(['2026-12-14' => 2]),
            ]);
            $requestedTickets = [UrlUtils::encodeId($ticket->id) => 4];
            if ($mode === 'combined') {
                $secondTicket = Ticket::factory()->create([
                    'event_id' => $event->id,
                    'quantity' => 5,
                    'sold' => json_encode(['2026-12-14' => 1]),
                ]);
                $requestedTickets = [
                    UrlUtils::encodeId($ticket->id) => 2,
                    UrlUtils::encodeId($secondTicket->id) => 1,
                ];
            }

            $this->post(route('event.checkout', ['subdomain' => 'test']), [
                'event_id' => UrlUtils::encodeId($event->id),
                'subdomain' => 'test',
                'name' => 'Inventory QA',
                'email' => 'inventory@example.test',
                'event_date' => '',
                'tickets' => $requestedTickets,
            ])->assertRedirect()->assertSessionHas('error', __('messages.tickets_not_available'));

            $this->assertSame(0, $event->sales()->count());
            $this->assertSame(['2026-12-14' => 2], json_decode($ticket->fresh()->sold, true));

            $this->post(route('event.checkout', ['subdomain' => 'test']), [
                'event_id' => UrlUtils::encodeId($event->id),
                'subdomain' => 'test',
                'name' => 'Inventory QA',
                'email' => 'inventory@example.test',
                'event_date' => 'not-a-date',
                'tickets' => [UrlUtils::encodeId($ticket->id) => 1],
            ])->assertSessionHasErrors('event_date');
            $this->assertSame(0, $event->sales()->count());
        }
    }

    public function test_checkout_records_the_local_or_explicit_occurrence_date()
    {
        Mail::fake();
        Notification::fake();

        foreach ([
            ['America/New_York', '2026-12-15 01:00:00', null, '2026-12-14'],
            ['Asia/Tokyo', '2026-12-14 16:00:00', null, '2026-12-15'],
            ['America/New_York', '2026-12-15 01:00:00', '2026-12-21', '2026-12-21'],
        ] as [$timezone, $startsAt, $requestedDate, $expectedDate]) {
            $event = Event::factory()->create([
                'starts_at' => $startsAt,
                'timezone' => $timezone,
                'days_of_week' => $requestedDate ? '0100000' : null,
            ]);
            $ticket = Ticket::factory()->create([
                'event_id' => $event->id,
                'quantity' => 5,
                'price' => 0,
            ]);

            $this->post(route('event.checkout', ['subdomain' => 'test']), [
                'event_id' => UrlUtils::encodeId($event->id),
                'subdomain' => 'test',
                'name' => 'Inventory QA',
                'email' => 'inventory@example.test',
                'event_date' => $requestedDate,
                'tickets' => [UrlUtils::encodeId($ticket->id) => 1],
            ])->assertRedirect()->assertSessionHasNoErrors();

            $sale = $event->sales()->sole();
            $this->assertSame($expectedDate, $sale->event_date);
            $this->assertSame('paid', $sale->status);
            $this->assertSame(1, json_decode($ticket->fresh()->sold, true)[$expectedDate]);
        }
    }

    public function test_only_paid_sales_with_tickets_receive_ticket_delivery()
    {
        $event = Event::factory()->create();
        $ticket = Ticket::factory()->create(['event_id' => $event->id]);

        $paid = Sale::factory()->create(['event_id' => $event->id, 'status' => 'paid']);
        SaleTicket::factory()->create(['sale_id' => $paid->id, 'ticket_id' => $ticket->id]);
        $this->assertTrue($paid->fresh()->canReceiveTicketDelivery());

        foreach (['unpaid', 'cancelled', 'refunded', 'expired'] as $status) {
            $sale = Sale::factory()->create(['event_id' => $event->id, 'status' => $status]);
            SaleTicket::factory()->create(['sale_id' => $sale->id, 'ticket_id' => $ticket->id]);
            $this->assertFalse($sale->fresh()->canReceiveTicketDelivery());
        }

        $empty = Sale::factory()->create(['event_id' => $event->id, 'status' => 'paid']);
        $this->assertFalse($empty->canReceiveTicketDelivery());
    }

    public function test_bulk_usage_modal_keeps_inputs_inside_its_form_and_table_cell()
    {
        $event = Event::factory()->create(['tickets_enabled' => true]);
        $ticket = Ticket::factory()->create(['event_id' => $event->id]);
        $sale = Sale::factory()->create(['event_id' => $event->id, 'status' => 'paid']);
        $saleTicket = SaleTicket::factory()->create([
            'sale_id' => $sale->id,
            'ticket_id' => $ticket->id,
            'quantity' => 2,
        ]);
        SaleTicketEntry::factory()->count(2)->create(['sale_ticket_id' => $saleTicket->id]);

        $response = $this->actingAs($event->user)->get(route('event.view', [
            'hash' => UrlUtils::encodeId($event->id),
        ]))->assertOk();

        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $action = route('sales.mark_used', ['sale_id' => UrlUtils::encodeId($sale->id)]);
        $forms = $xpath->query('//td//form[@action="' . $action . '"]');
        $this->assertSame(1, $forms->length);
        $this->assertSame(2, $xpath->query('.//input[@name="mode"]', $forms->item(0))->length);
        $this->assertSame(2, $xpath->query('.//input[@name="entries[]"]', $forms->item(0))->length);
    }

    public function test_refund_or_cancellation_restores_inventory_once()
    {
        $event = Event::factory()->create();
        $ticket = Ticket::factory()->create([
            'event_id' => $event->id,
            'sold' => json_encode([]),
            'quantity' => 10,
        ]);
        $sale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'unpaid',
            'event_date' => now()->format('Y-m-d'),
        ]);
        $saleTicket = SaleTicket::factory()->create([
            'sale_id' => $sale->id,
            'ticket_id' => $ticket->id,
            'quantity' => 2,
        ]);
        SaleTicketEntry::factory()->create([
            'sale_ticket_id' => $saleTicket->id,
            'secret' => 'lifecycle-entry',
        ]);
        $sale->update(['status' => 'paid']);
        $sale->update(['status' => 'refunded']);
        $sale->update(['status' => 'refunded']);

        $this->assertSame(0, (int) ($ticket->fresh()->sold ? array_sum(json_decode($ticket->fresh()->sold, true)) : 0));
        $this->assertSame(1, $saleTicket->entries()->count());
    }

    public function test_scanned_entry_is_still_represented_as_individual_ticket()
    {
        $event = Event::factory()->create();
        $sale = Sale::factory()->create(['event_id' => $event->id, 'status' => 'paid']);
        $ticket = Ticket::factory()->create(['event_id' => $event->id]);
        $saleTicket = SaleTicket::factory()->create([
            'sale_id' => $sale->id,
            'ticket_id' => $ticket->id,
            'quantity' => 1,
        ]);
        $entry = SaleTicketEntry::factory()->create([
            'sale_ticket_id' => $saleTicket->id,
            'scanned_at' => now(),
        ]);

        $this->assertTrue($sale->canReceiveTicketDelivery());
        $this->assertTrue($saleTicket->hasBeenScanned());
        $this->assertNotNull($entry->fresh()->scanned_at);
    }

    public function test_partial_usage_is_displayed_without_changing_api_usage_status()
    {
        $event = Event::factory()->create(['tickets_enabled' => true]);
        $ticket = Ticket::factory()->create(['event_id' => $event->id]);
        $sale = Sale::factory()->create(['event_id' => $event->id, 'status' => 'paid']);
        $saleTicket = SaleTicket::factory()->create([
            'sale_id' => $sale->id, 'ticket_id' => $ticket->id, 'quantity' => 2,
        ]);
        $first = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
        $second = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
        $this->assertSame('unused', $sale->fresh()->display_usage_status);
        $first->update(['scanned_at' => now()]);
        $this->assertSame('partially_used', $sale->fresh()->display_usage_status);
        $this->assertSame('partially_used', $saleTicket->fresh()->display_usage_status);
        $this->assertSame('used', $sale->fresh()->usage_status);
        $this->assertSame('used', $saleTicket->fresh()->usage_status);
        $this->actingAs($event->user)->get(route('event.view', [
            'hash' => UrlUtils::encodeId($event->id),
        ]))->assertOk()->assertSee(__('messages.ticket_status_partially_used'));
        $second->update(['scanned_at' => now()]);
        $this->assertSame('used', $sale->fresh()->display_usage_status);
        $this->assertSame('used', $saleTicket->fresh()->display_usage_status);
    }

    public function test_api_checkout_enforces_combined_capacity_and_event_ownership_of_tickets()
    {
        Notification::fake();
        $this->withoutMiddleware();
        $event = Event::factory()->create(['total_tickets_mode' => 'combined']);
        $first = Ticket::factory()->create(['event_id' => $event->id, 'quantity' => 2, 'sold' => '{}']);
        $second = Ticket::factory()->create(['event_id' => $event->id, 'quantity' => 2, 'sold' => '{}']);
        $foreign = Ticket::factory()->create(['quantity' => 2]);
        $payload = ['name' => 'Test', 'email' => 'test@example.test', 'event_date' => '2026-12-16'];
        $url = '/api/events/' . UrlUtils::encodeId($event->id) . '/checkout';

        $this->actingAs($event->user)->postJson($url, $payload + [
            'tickets' => [UrlUtils::encodeId($first->id) => 2, UrlUtils::encodeId($second->id) => 1],
        ])->assertStatus(422);
        $this->assertSame(0, $event->sales()->count());
        $this->postJson($url, $payload + [
            'tickets' => [UrlUtils::encodeId($foreign->id) => 1],
        ])->assertNotFound();
        $response = $this->postJson($url, $payload + [
            'tickets' => [UrlUtils::encodeId($first->id) => 1, UrlUtils::encodeId($second->id) => 1],
        ]);
        $this->assertSame(201, $response->status(), $response->getContent());
        $this->postJson($url, $payload + [
            'tickets' => [UrlUtils::encodeId($second->id) => 1],
        ])->assertStatus(422);
        $this->assertSame(1, $event->sales()->count());
        $this->assertSame($event->getGuestUrlData()['subdomain'], $event->sales()->first()->subdomain);
    }

    public function test_hosted_paywall_uses_encoded_ticket_ids_for_web_and_api_reservations()
    {
        config(['app.hosted' => true, 'licensing.enforce_event_payment' => true]);
        Notification::fake();
        Mail::fake();
        $this->withoutMiddleware();
        $role = Role::factory()->create();
        $event = Event::factory()->create(['creator_role_id' => $role->id, 'payment_method' => 'stripe']);
        $paid = Ticket::factory()->create(['event_id' => $event->id, 'price' => 12, 'quantity' => 10]);
        $free = Ticket::factory()->create(['event_id' => $event->id, 'price' => 0, 'quantity' => 10]);
        $foreign = Ticket::factory()->create(['price' => 5]);
        $payload = [
            'event_id' => UrlUtils::encodeId($event->id),
            'name' => 'Test',
            'email' => 'buyer@example.test',
            'event_date' => '2026-12-16',
        ];
        $web = route('event.checkout', ['subdomain' => 'test']);
        $api = '/api/events/' . UrlUtils::encodeId($event->id) . '/checkout';
        $selection = [UrlUtils::encodeId($paid->id) => 1, UrlUtils::encodeId($free->id) => 1];

        $this->post($web, $payload + ['tickets' => $selection])
            ->assertRedirect()->assertSessionHas('error', 'Payment collection is not enabled for this organization.');
        $this->actingAs($event->user)->postJson($api, $payload + ['tickets' => $selection])
            ->assertStatus(402)->assertJsonPath('code', 'payment_entitlement_required');
        $this->assertSame(0, $event->sales()->count());
        $this->assertSame([], json_decode($paid->fresh()->sold, true));

        $this->postJson($api, $payload + ['tickets' => [UrlUtils::encodeId($foreign->id) => 1]])->assertNotFound();
        $this->post($web, $payload + ['tickets' => [UrlUtils::encodeId($foreign->id) => 1]])->assertNotFound();

        $this->post($web, $payload + ['tickets' => [UrlUtils::encodeId($free->id) => 1]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($api, $payload + ['tickets' => [UrlUtils::encodeId($free->id) => 1]])->assertCreated();
        $event->update(['payment_method' => 'cash']);
        $this->post($web, $payload + ['tickets' => [UrlUtils::encodeId($paid->id) => 1]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($api, $payload + ['tickets' => [UrlUtils::encodeId($paid->id) => 1]])->assertCreated();
        $this->assertSame(4, $event->sales()->count());

        $event->user->update(['payment_url' => 'https://example.test/pay']);
        $event->update(['payment_method' => 'payment_url']);
        \App\Models\OrganizationSubscription::create([
            'role_id' => $role->id,
            'provider' => 'stripe',
            'provider_subscription_id' => 'sub_checkout_entitled',
            'status' => 'active',
            'plan_key' => 'management',
            'billing_term' => 'year',
        ]);
        app(\App\Services\OrganizationEntitlementService::class)
            ->grant($role, 'payment_collection', 'stripe', now()->addYear());

        $this->post($web, $payload + ['tickets' => [UrlUtils::encodeId($paid->id) => 1]])
            ->assertRedirect('https://example.test/pay');
        $this->postJson($api, $payload + ['tickets' => [UrlUtils::encodeId($paid->id) => 1]])->assertCreated();
        $this->assertSame(6, $event->sales()->count());
    }

    public function test_combined_inventory_handles_unlimited_first_ticket_and_rejects_corrupt_counts()
    {
        $event = Event::factory()->create(['total_tickets_mode' => 'combined']);
        $unlimited = Ticket::factory()->create(['event_id' => $event->id, 'quantity' => 0, 'sold' => '{}']);
        $limited = Ticket::factory()->create(['event_id' => $event->id, 'quantity' => 1, 'sold' => '{}']);
        $inventory = app(\App\Services\TicketInventory::class);
        $this->assertNull($inventory->reserve($event, [
            UrlUtils::encodeId($unlimited->id) => 1,
            UrlUtils::encodeId($limited->id) => 1,
        ], '2026-12-16', fn () => throw new \LogicException('Reservation should not succeed')));

        $limited->update(['sold' => '{bad json']);
        $this->expectException(\JsonException::class);
        $inventory->reserve($event, [UrlUtils::encodeId($unlimited->id) => 1], '2026-12-16', fn () => null);
    }

    public function test_inventory_changes_reload_the_current_counter()
    {
        $ticket = Ticket::factory()->create(['sold' => '{}']);
        $first = $ticket->fresh();
        $second = $ticket->fresh();
        $first->updateSold('2026-12-16', 2);
        $second->updateSold('2026-12-16', -1);
        $this->assertSame(1, json_decode($ticket->fresh()->sold, true)['2026-12-16']);
    }
}
