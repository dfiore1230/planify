<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use App\Models\Sale;
use App\Models\SaleTicketEntry;
use App\Models\Event;
use App\Models\User;
use App\Utils\UrlUtils;

class ScanTicketApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Disable middleware to keep API requests unauthenticated for these tests
        $this->withoutMiddleware();
    }

    public function test_uses_the_selected_test_database()
    {
        $expectedDriver = getenv('PLANIFY_TEST_MYSQL') === '1' ? 'mysql' : 'sqlite';
        $this->assertSame($expectedDriver, DB::connection()->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $this->assertSame(getenv('DB_DATABASE'), DB::connection()->getDatabaseName());
    }

    public function test_scans_entry_secret_successfully()
    {
        \Illuminate\Support\Facades\Log::spy();

        $event = Event::factory()->create(['starts_at' => now()->addDays(1)]);
        $sale = Sale::factory()->create(['secret' => 'sale-ABC', 'event_id' => $event->id]);
        $saleTicket = \App\Models\SaleTicket::factory()->create(['sale_id' => $sale->id]);
        $entry = SaleTicketEntry::factory()->create(['secret' => 'entry-123', 'sale_ticket_id' => $saleTicket->id]);

        $response = $this->postJson('/api/tickets/scan', ['code' => 'entry-123', 'location' => 'door-1']);

        $response->assertStatus(201);
        $response->assertJsonStructure(['data']);
    }

    public function test_rejects_order_codes_without_creating_entries()
    {
        \Illuminate\Support\Facades\Log::spy();

        $event = Event::factory()->create(['starts_at' => now()->addDays(1)]);
        $sale = Sale::factory()->create(['secret' => 'sale-ABC', 'event_id' => $event->id]);
        // Create a ticket for this sale
        $ticket = \App\Models\Ticket::factory()->create(['event_id' => $event->id]);
        $saleTicket = \App\Models\SaleTicket::factory()->create(['sale_id' => $sale->id, 'ticket_id' => $ticket->id]);

        $response = $this->postJson('/api/tickets/scan', ['code' => 'sale-ABC', 'location' => 'door-1']);

        $response->assertStatus(422)->assertJson(['code' => 'individual_ticket_required']);
        $this->assertSame(0, $saleTicket->entries()->count());
        $this->postJson("/api/tickets/{$sale->id}/scan", ['sale_ticket_id' => $saleTicket->id])
            ->assertStatus(410)->assertJson(['code' => 'individual_ticket_required']);
        $this->assertSame(0, $saleTicket->entries()->count());
    }

    public function test_rejects_scan_outside_event_time_based_on_event_timezone()
    {
        \Illuminate\Support\Facades\Log::spy();

        $event = Event::factory()->create(['starts_at' => now()->subDays(10)]);
        $sale = Sale::factory()->create([
            'secret' => 'old-sale',
            'event_id' => $event->id,
            'event_date' => now()->subDays(10)->format('Y-m-d'), // Set to the same date as event
        ]);
        // Create a ticket for this sale
        $ticket = \App\Models\Ticket::factory()->create(['event_id' => $event->id]);
        $saleTicket = \App\Models\SaleTicket::factory()->create(['sale_id' => $sale->id, 'ticket_id' => $ticket->id]);
        $entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);

        $response = $this->postJson('/api/tickets/scan', ['code' => $entry->secret, 'location' => 'door-1']);

        $response->assertStatus(400);
        $this->assertArrayHasKey('error', $response->json());
        $this->assertNull($entry->fresh()->scanned_at);
    }

    public function test_logs_not_found_for_invalid_code()
    {
        \Illuminate\Support\Facades\Log::spy();

        $response = $this->postJson('/api/tickets/scan', ['code' => 'invalid-xyz', 'location' => 'door']);

        $response->assertStatus(404);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->withArgs(function ($message, $context) {
            return $message === 'scan_by_code: attempt' && ! array_key_exists('code', $context);
        });
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->withArgs(function ($message, $context) {
            return $message === 'scan_by_code: not_found' && ! array_key_exists('code', $context);
        });
    }

    public function test_web_and_api_scan_use_the_event_calendar_date()
    {
        foreach ([
            ['America/New_York', '2026-12-15 01:00:00', '2026-12-14'],
            ['Asia/Tokyo', '2026-12-14 16:00:00', '2026-12-15'],
        ] as [$timezone, $instant, $date]) {
            $this->travelTo(\Carbon\Carbon::parse($instant, 'UTC'));
            $event = Event::factory()->create(['timezone' => $timezone]);
            $this->actingAs($event->user);
            $sale = Sale::factory()->create(['event_id' => $event->id, 'event_date' => $date]);
            $ticket = \App\Models\Ticket::factory()->create(['event_id' => $event->id]);
            $saleTicket = \App\Models\SaleTicket::factory()->create([
                'sale_id' => $sale->id,
                'ticket_id' => $ticket->id,
            ]);

            foreach (['web', 'api'] as $path) {
                $entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
                $url = $path === 'web'
                    ? route('ticket.scanned', [UrlUtils::encodeId($event->id), $entry->secret])
                    : '/api/tickets/scan';
                $response = $this->postJson($url, ['code' => $entry->secret]);
                $response->assertStatus($path === 'web' ? 200 : 201)->assertJsonMissingPath('error');
                $this->assertNotNull($entry->fresh()->scanned_at);

                $sale->update(['event_date' => \Carbon\Carbon::parse($date)->subDay()->toDateString()]);
                $wrongDateEntry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
                $wrongDateUrl = $path === 'web'
                    ? route('ticket.scanned', [UrlUtils::encodeId($event->id), $wrongDateEntry->secret])
                    : '/api/tickets/scan';
                $denied = $this->postJson($wrongDateUrl, ['code' => $wrongDateEntry->secret]);
                $denied->assertStatus($path === 'web' ? 200 : 400)->assertJsonStructure(['error']);
                $this->assertNull($wrongDateEntry->fresh()->scanned_at);
                $sale->update(['event_date' => $date]);
            }
        }
        $this->travelBack();
    }

    public function test_event_scanner_rejects_tickets_from_a_different_event()
    {
        $event = Event::factory()->create();
        $otherEvent = Event::factory()->create();
        $sale = Sale::factory()->create(['event_id' => $event->id, 'secret' => 'sale-secret']);
        $ticket = \App\Models\Ticket::factory()->create(['event_id' => $event->id]);
        $saleTicket = \App\Models\SaleTicket::factory()->create([
            'sale_id' => $sale->id,
            'ticket_id' => $ticket->id,
            'quantity' => 1,
        ]);
        $entry = SaleTicketEntry::factory()->create([
            'sale_ticket_id' => $saleTicket->id,
            'secret' => 'entry-secret',
        ]);

        foreach (['entry-secret', 'sale-secret'] as $code) {
            $this->postJson('/api/tickets/scan', [
                'code' => $code,
                'event_id' => UrlUtils::encodeId($otherEvent->id),
            ])->assertStatus(409)->assertJson(['code' => 'wrong_event']);
        }

        $this->assertNull($entry->fresh()->scanned_at);
        $this->assertSame(1, $saleTicket->entries()->count());

        $this->postJson('/api/tickets/scan', [
            'code' => 'entry-secret',
            'event_id' => UrlUtils::encodeId($event->id),
        ])->assertStatus(201);
        $this->assertNotNull($entry->fresh()->scanned_at);
    }

    public function test_event_filter_cannot_be_empty()
    {
        $this->postJson('/api/tickets/scan', [
            'code' => 'entry-secret',
            'event_id' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors(['event_id']);
    }

    public function test_duplicate_scans_are_rejected_across_web_and_api()
    {
        $event = Event::factory()->create();
        $sale = Sale::factory()->create(['event_id' => $event->id, 'secret' => 'order-secret']);
        $ticket = \App\Models\Ticket::factory()->create(['event_id' => $event->id]);
        $saleTicket = \App\Models\SaleTicket::factory()->create(['sale_id' => $sale->id, 'ticket_id' => $ticket->id]);
        $webEntry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id, 'secret' => 'web-entry']);
        $apiEntry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id, 'secret' => 'api-entry']);
        $eventId = UrlUtils::encodeId($event->id);
        $this->actingAs($event->user);

        $this->postJson(route('ticket.scanned', [$eventId, 'order-secret']))
            ->assertOk()->assertJson(['error' => __('messages.this_ticket_is_not_valid')]);
        $this->assertNull($webEntry->fresh()->scanned_at);

        $this->postJson(route('ticket.scanned', [$eventId, 'web-entry']))->assertOk()->assertJsonMissingPath('error');
        $scannedAt = $webEntry->fresh()->scanned_at->toIsoString();
        $this->postJson('/api/tickets/scan', ['code' => 'web-entry'])
            ->assertStatus(409)->assertJson(['code' => 'already_used']);
        $this->assertSame($scannedAt, $webEntry->fresh()->scanned_at->toIsoString());

        $this->postJson('/api/tickets/scan', ['code' => 'api-entry'])->assertStatus(201);
        $this->postJson(route('ticket.scanned', [$eventId, 'api-entry']))
            ->assertOk()->assertJson(['error' => __('messages.already_marked_as_used')]);
        $this->assertNotNull($apiEntry->fresh()->scanned_at);
        $this->assertSame(2, $saleTicket->entries()->count());
    }

    public function test_single_entry_order_code_is_not_a_ticket_code()
    {
        $event = Event::factory()->create();
        $sale = Sale::factory()->create(['event_id' => $event->id, 'secret' => 'single-order']);
        $saleTicket = \App\Models\SaleTicket::factory()->create(['sale_id' => $sale->id]);
        $entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
        $this->actingAs($event->user);

        $this->postJson(route('ticket.scanned', [UrlUtils::encodeId($event->id), 'single-order']))
            ->assertOk()->assertJson(['error' => __('messages.this_ticket_is_not_valid')]);
        $this->assertNull($entry->fresh()->scanned_at);
        $this->assertSame(1, $saleTicket->entries()->count());
    }

    public function test_stale_ticket_reads_do_not_allow_two_admissions_across_web_and_api()
    {
        $event = Event::factory()->create();
        $sale = Sale::factory()->create(['event_id' => $event->id]);
        $saleTicket = \App\Models\SaleTicket::factory()->create(['sale_id' => $sale->id]);
        $eventId = UrlUtils::encodeId($event->id);
        $this->actingAs($event->user);

        foreach (['api', 'web'] as $outerPath) {
            $entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
            $payload = ['code' => $entry->secret];
            $webUrl = route('ticket.scanned', [$eventId, $entry->secret]);
            $outerUrl = $outerPath === 'api' ? '/api/tickets/scan' : $webUrl;
            $innerUrl = $outerPath === 'api' ? $webUrl : '/api/tickets/scan';
            $interleaved = null;
            $triggered = false;

            DB::listen(function (QueryExecuted $query) use ($entry, $payload, $innerUrl, &$triggered, &$interleaved) {
                if (! $triggered
                    && str_starts_with(strtolower(ltrim($query->sql)), 'select')
                    && str_contains($query->sql, 'sale_ticket_entries')
                    && in_array($entry->secret, $query->bindings, true)) {
                    $triggered = true;
                    $interleaved = $this->postJson($innerUrl, $payload);
                }
            });

            $outer = $this->postJson($outerUrl, $payload);
            $this->assertTrue($triggered, 'The competing scan must occur after the first entry read.');
            $this->assertNotNull($interleaved);

            if ($outerPath === 'api') {
                $interleaved->assertOk()->assertJsonMissingPath('error');
                $outer->assertStatus(409)->assertJson(['code' => 'already_used']);
            } else {
                $interleaved->assertStatus(201);
                $outer->assertOk()->assertJson(['error' => __('messages.already_marked_as_used')]);
            }
            $this->assertNotNull($entry->fresh()->scanned_at);
        }

        $this->assertSame(2, $saleTicket->entries()->count());
    }

    public function test_unauthorized_user_cannot_scan_an_individual_ticket()
    {
        $event = Event::factory()->create();
        $sale = Sale::factory()->create(['event_id' => $event->id]);
        $saleTicket = \App\Models\SaleTicket::factory()->create(['sale_id' => $sale->id]);
        $entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
        $this->actingAs(User::factory()->create());

        $this->postJson('/api/tickets/scan', ['code' => $entry->secret])->assertForbidden();
        $this->postJson(route('ticket.scanned', [UrlUtils::encodeId($event->id), $entry->secret]))
            ->assertOk()->assertJson(['error' => __('messages.you_are_not_authorized_to_scan_this_ticket')]);
        $this->assertNull($entry->fresh()->scanned_at);
    }

    public function test_api_scan_requires_authentication()
    {
        $event = Event::factory()->create();
        $sale = Sale::factory()->create(['event_id' => $event->id]);
        $saleTicket = \App\Models\SaleTicket::factory()->create(['sale_id' => $sale->id]);
        $entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
        $this->withMiddleware();

        $this->postJson('/api/tickets/scan', ['code' => $entry->secret])->assertUnauthorized();
        $this->assertNull($entry->fresh()->scanned_at);
    }
}
