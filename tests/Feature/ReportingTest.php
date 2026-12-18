<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Sale;
use App\Models\SaleTicket;
use App\Models\SaleTicketEntry;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Models\SaleRefund;
use App\Services\Reporting\ReportingService;
use App\Services\Reporting\SaleRefundService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_report_uses_event_timezone_and_keeps_attendance_sources_separate(): void
    {
        $event = Event::factory()->create([
            'ticket_currency_code' => 'USD',
            'timezone' => 'America/Los_Angeles',
        ]);
        $sale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
            'payment_amount' => '10.000',
            'created_at' => '2026-03-01 08:30:00',
        ]);
        Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
            'payment_amount' => '100.000',
            'created_at' => '2026-03-01 07:30:00',
        ]);

        $ticket = Ticket::factory()->create([
            'event_id' => $event->id,
            'quantity' => 100,
            'sold' => json_encode([]),
        ]);
        $saleTicket = SaleTicket::create([
            'sale_id' => $sale->id,
            'ticket_id' => $ticket->id,
            'quantity' => 2,
        ]);
        SaleTicketEntry::create([
            'sale_ticket_id' => $saleTicket->id,
            'secret' => 'reporting-entry-secret',
            'seat_number' => 1,
            'scanned_at' => '2026-03-02 02:30:00',
        ]);
        CheckIn::create([
            'event_id' => $event->id,
            'attendee_name' => 'Guest',
            'checked_in_at' => '2026-03-02 03:30:00',
        ]);
        app(SaleRefundService::class)->recordManual(
            $sale,
            User::factory()->create(),
            '1.500',
            '2026-03-01 18:00:00'
        );

        $from = Carbon::createFromFormat('!Y-m-d', '2026-03-01', 'America/Los_Angeles');
        $report = app(ReportingService::class)->build(
            [$event->id],
            $from,
            $from->copy(),
            'America/Los_Angeles',
            $event
        );

        $currencyReport = $report['currencies']['USD'];
        $this->assertSame(1, $currencyReport['metrics']['paid_orders']);
        $this->assertSame(10.0, $currencyReport['metrics']['gross_paid']);
        $this->assertSame(1.5, $currencyReport['metrics']['actual_refunds_for_order_cohort']);
        $this->assertSame(8.5, $currencyReport['metrics']['net_after_known_refunds']);
        $this->assertSame(1, $currencyReport['daily'][0]['paid_orders']);
        $this->assertSame(1.5, $currencyReport['daily'][0]['refunds']);
        $this->assertSame(1, $currencyReport['daily'][0]['scans']);
        $this->assertSame(1, $currencyReport['daily'][0]['manual_check_ins']);
        $this->assertSame(100, $currencyReport['capacity']['capacity']);
        $this->assertSame(2, $currencyReport['capacity']['sold']);
    }

    public function test_report_keeps_totals_separate_by_currency(): void
    {
        $usdEvent = Event::factory()->create(['ticket_currency_code' => 'USD']);
        $eurEvent = Event::factory()->create(['ticket_currency_code' => 'EUR']);
        Sale::factory()->create([
            'event_id' => $usdEvent->id,
            'status' => 'paid',
            'payment_amount' => '12.000',
            'created_at' => '2026-04-15 12:00:00',
        ]);
        Sale::factory()->create([
            'event_id' => $eurEvent->id,
            'status' => 'paid',
            'payment_amount' => '8.000',
            'created_at' => '2026-04-15 12:00:00',
        ]);
        $from = Carbon::createFromFormat('!Y-m-d', '2026-04-15', 'UTC');

        $report = app(ReportingService::class)->build(
            [$usdEvent->id, $eurEvent->id],
            $from,
            $from->copy(),
            'UTC'
        );

        $this->assertSame(12.0, $report['currencies']['USD']['metrics']['gross_paid']);
        $this->assertSame(8.0, $report['currencies']['EUR']['metrics']['gross_paid']);
    }

    public function test_refunded_orders_contribute_gross_and_refunds_use_recorded_currency(): void
    {
        $event = Event::factory()->create(['ticket_currency_code' => 'USD']);
        $sale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'refunded',
            'payment_amount' => '25.000',
            'created_at' => '2026-05-10 12:00:00',
        ]);
        SaleRefund::create([
            'sale_id' => $sale->id,
            'amount' => '7.000',
            'currency' => 'usd',
            'source' => 'manual',
            'refunded_at' => '2026-05-10 15:00:00',
        ]);

        $from = Carbon::createFromFormat('!Y-m-d', '2026-05-10', 'UTC');
        $report = app(ReportingService::class)->build(
            [$event->id],
            $from,
            $from->copy(),
            'UTC',
            $event
        );

        $this->assertSame(25.0, $report['currencies']['USD']['metrics']['gross_paid']);
        $this->assertSame(7.0, $report['currencies']['USD']['metrics']['actual_refunds_for_order_cohort']);
        $this->assertSame(18.0, $report['currencies']['USD']['metrics']['net_after_known_refunds']);
        $this->assertSame(7.0, $report['currencies']['USD']['daily'][0]['refunds']);
    }

    public function test_refunds_combine_normalized_and_fallback_currencies_without_losing_daily_amounts(): void
    {
        $eventIds = [];
        foreach ([
            ['USD', 'usd', '2.000'],
            ['USD', '', '3.000'],
            ['USD', null, '4.000'],
            ['EUR', 'usd', '5.000'],
            ['EUR', 'EUR', '6.000'],
        ] as [$eventCurrency, $refundCurrency, $amount]) {
            $event = Event::factory()->create(['ticket_currency_code' => $eventCurrency]);
            $eventIds[] = $event->id;
            $sale = Sale::factory()->create([
                'event_id' => $event->id,
                'status' => 'paid',
                'created_at' => '2026-05-10 12:00:00',
            ]);
            SaleRefund::create([
                'sale_id' => $sale->id,
                'amount' => $amount,
                'currency' => $refundCurrency,
                'source' => 'manual',
                'refunded_at' => '2026-05-11 12:00:00',
            ]);
        }

        $report = app(ReportingService::class)->build(
            $eventIds,
            Carbon::parse('2026-05-10', 'UTC'),
            Carbon::parse('2026-05-11', 'UTC'),
            'UTC'
        );

        foreach (['USD' => 14.0, 'EUR' => 6.0] as $currency => $amount) {
            $this->assertSame($amount, $report['currencies'][$currency]['metrics']['actual_refunds_for_order_cohort']);
            $this->assertSame(0.0, $report['currencies'][$currency]['daily'][0]['refunds']);
            $this->assertSame($amount, $report['currencies'][$currency]['daily'][1]['refunds']);
        }
    }

    public function test_combined_capacity_uses_shared_capacity_not_the_sum_of_ticket_types(): void
    {
        $event = Event::factory()->create([
            'ticket_currency_code' => 'USD',
            'total_tickets_mode' => 'combined',
        ]);
        Ticket::factory()->create([
            'event_id' => $event->id,
            'type' => 'General',
            'quantity' => 50,
            'sold' => json_encode(['2026-05-10' => 4]),
        ]);
        Ticket::factory()->create([
            'event_id' => $event->id,
            'type' => 'VIP',
            'quantity' => 50,
            'sold' => json_encode(['2026-05-10' => 2]),
        ]);

        $from = Carbon::createFromFormat('!Y-m-d', '2026-05-10', 'UTC');
        $report = app(ReportingService::class)->build(
            [$event->id],
            $from,
            $from->copy(),
            'UTC',
            $event
        );

        $this->assertSame(50, $report['currencies']['USD']['capacity']['capacity']);
        $this->assertSame(6, $report['currencies']['USD']['capacity']['sold']);
    }

    public function test_report_groups_order_and_quantity_breakdown_by_ticket_type_and_status(): void
    {
        $event = Event::factory()->create(['ticket_currency_code' => 'USD']);
        $generalTicket = Ticket::factory()->create([
            'event_id' => $event->id,
            'type' => 'General',
            'quantity' => 100,
            'sold' => json_encode([]),
        ]);
        $vipTicket = Ticket::factory()->create([
            'event_id' => $event->id,
            'type' => 'VIP',
            'quantity' => 20,
            'sold' => json_encode([]),
        ]);
        $paidSale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
            'created_at' => '2026-04-15 12:00:00',
        ]);
        $refundedSale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'refunded',
            'created_at' => '2026-04-15 13:00:00',
        ]);
        SaleTicket::create(['sale_id' => $paidSale->id, 'ticket_id' => $generalTicket->id, 'quantity' => 2]);
        SaleTicket::create(['sale_id' => $refundedSale->id, 'ticket_id' => $vipTicket->id, 'quantity' => 1]);
        $from = Carbon::createFromFormat('!Y-m-d', '2026-04-15', 'UTC');

        $report = app(ReportingService::class)->build(
            [$event->id],
            $from,
            $from->copy(),
            'UTC',
            $event
        );

        $ticketTypes = collect($report['currencies']['USD']['ticket_types']);
        $this->assertSame(
            ['type' => 'General', 'status' => 'paid', 'orders' => 1, 'quantity' => 2],
            $ticketTypes->firstWhere('type', 'General')
        );
        $this->assertSame(
            ['type' => 'VIP', 'status' => 'refunded', 'orders' => 1, 'quantity' => 1],
            $ticketTypes->firstWhere('type', 'VIP')
        );
    }

    public function test_report_filters_ticket_status_refunds_and_attendance_consistently(): void
    {
        $event = Event::factory()->create(['ticket_currency_code' => 'USD']);
        $vip = Ticket::factory()->create([
            'event_id' => $event->id,
            'type' => 'VIP',
            'quantity' => 100,
            'sold' => json_encode([]),
        ]);
        $general = Ticket::factory()->create([
            'event_id' => $event->id,
            'type' => 'General',
            'quantity' => 100,
            'sold' => json_encode([]),
        ]);
        $vipSale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
            'payment_amount' => '20.000',
            'created_at' => '2026-04-15 12:00:00',
        ]);
        $generalSale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
            'payment_amount' => '10.000',
            'created_at' => '2026-04-15 12:00:00',
        ]);
        $unpaidVipSale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'unpaid',
            'payment_amount' => '30.000',
            'created_at' => '2026-04-15 12:00:00',
        ]);
        $vipSaleTicket = SaleTicket::create(['sale_id' => $vipSale->id, 'ticket_id' => $vip->id, 'quantity' => 1]);
        $generalSaleTicket = SaleTicket::create(['sale_id' => $generalSale->id, 'ticket_id' => $general->id, 'quantity' => 1]);
        $unpaidVipSaleTicket = SaleTicket::create(['sale_id' => $unpaidVipSale->id, 'ticket_id' => $vip->id, 'quantity' => 1]);
        SaleTicketEntry::create([
            'sale_ticket_id' => $vipSaleTicket->id,
            'secret' => 'vip-entry-secret',
            'seat_number' => 1,
            'scanned_at' => '2026-04-15 13:00:00',
        ]);
        SaleTicketEntry::create([
            'sale_ticket_id' => $generalSaleTicket->id,
            'secret' => 'general-entry-secret',
            'seat_number' => 1,
            'scanned_at' => '2026-04-15 13:00:00',
        ]);
        SaleTicketEntry::create([
            'sale_ticket_id' => $unpaidVipSaleTicket->id,
            'secret' => 'unpaid-vip-entry-secret',
            'seat_number' => 1,
            'scanned_at' => '2026-04-15 13:00:00',
        ]);
        CheckIn::create([
            'event_id' => $event->id,
            'attendee_name' => 'Manual guest',
            'checked_in_at' => '2026-04-15 14:00:00',
        ]);
        app(SaleRefundService::class)->recordManual(
            $generalSale,
            User::factory()->create(),
            '2.000',
            '2026-04-15 15:00:00'
        );

        $from = Carbon::createFromFormat('!Y-m-d', '2026-04-15', 'UTC');
        $service = app(ReportingService::class);
        $filters = [
            'ticket_type' => 'VIP',
            'status' => 'paid',
            'attendance_source' => 'scans',
        ];
        $report = $service->build([$event->id], $from, $from->copy(), 'UTC', $event, $filters);
        $currencyReport = $report['currencies']['USD'];

        $this->assertSame(1, $currencyReport['metrics']['paid_orders']);
        $this->assertSame(20.0, $currencyReport['metrics']['gross_paid']);
        $this->assertSame(0.0, $currencyReport['metrics']['actual_refunds_for_order_cohort']);
        $this->assertSame(100, $currencyReport['capacity']['capacity']);
        $this->assertSame(1, $currencyReport['daily'][0]['scans']);
        $this->assertSame(0, $currencyReport['daily'][0]['manual_check_ins']);
        $this->assertCount(1, $currencyReport['ticket_types']);
        $this->assertSame(1, $service->orders([$event->id], $from, $from->copy(), $filters)->count());

        $manualReport = $service->build(
            [$event->id],
            $from,
            $from->copy(),
            'UTC',
            $event,
            array_merge($filters, ['attendance_source' => 'manual_check_ins'])
        );
        $this->assertSame(0, $manualReport['currencies']['USD']['daily'][0]['scans']);
        $this->assertSame(1, $manualReport['currencies']['USD']['daily'][0]['manual_check_ins']);
    }

    public function test_report_api_limits_event_data_to_events_the_user_can_manage(): void
    {
        $owner = User::factory()->create(['api_key' => Str::random(40)]);
        $viewer = User::factory()->create(['api_key' => Str::random(40)]);
        $follower = User::factory()->create(['api_key' => Str::random(40)]);
        $hostRole = Role::factory()->ofType('curator')->create();
        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'ticket_currency_code' => 'USD',
        ]);
        Event::factory()->create(['user_id' => $owner->id]);
        $event->roles()->attach($hostRole->id, ['is_accepted' => true]);
        $viewer->roles()->attach($hostRole->id, ['level' => 'viewer']);
        $follower->roles()->attach($hostRole->id, ['level' => 'follower']);
        $sale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
            'payment_amount' => '10.000',
            'created_at' => '2026-04-15 12:00:00',
        ]);
        $query = http_build_query([
            'event_id' => $event->id,
            'from' => '2026-04-15',
            'to' => '2026-04-15',
        ]);

        $this->actingAs($owner)
            ->withHeaders(['X-API-Key' => $owner->api_key])
            ->getJson('/api/reports?' . $query)
            ->assertOk()
            ->assertJsonPath('data.currencies.USD.metrics.gross_paid', 10)
            ->assertJsonCount(2, 'data.events');

        $this->actingAs($viewer)
            ->withHeaders(['X-API-Key' => $viewer->api_key])
            ->getJson('/api/reports?' . $query)
            ->assertOk();

        $this->actingAs($follower)
            ->withHeaders(['X-API-Key' => $follower->api_key])
            ->getJson('/api/reports?' . $query)
            ->assertForbidden();

        $this->actingAs($owner)
            ->withHeaders(['X-API-Key' => $owner->api_key])
            ->getJson('/api/reports/orders?' . $query)
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $sale->id);

        $this->actingAs($follower)
            ->withHeaders(['X-API-Key' => $follower->api_key])
            ->getJson('/api/reports/orders?' . $query)
            ->assertForbidden();

        $this->actingAs($owner)
            ->withHeaders(['X-API-Key' => $owner->api_key])
            ->get('/api/reports/export/csv?' . $query)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->actingAs($follower)
            ->withHeaders(['X-API-Key' => $follower->api_key])
            ->get('/api/reports/export/csv?' . $query)
            ->assertForbidden();
    }
}
