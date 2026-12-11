<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Sale;
use App\Models\SaleTicket;
use App\Models\SaleTicketEntry;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TicketLifecycleTest extends TestCase
{
    use RefreshDatabase;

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
}
