<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Sale;
use App\Models\SaleTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Services\StripePaymentService;
use App\Utils\UrlUtils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DirectPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
    }

    public function test_host_account_must_be_connected_and_ready()
    {
        $host = User::factory()->create([
            'stripe_account_id' => null,
            'stripe_completed_at' => null,
        ]);
        $this->assertFalse(app(StripePaymentService::class)->isReady($host));

        $host->stripe_account_id = 'acct_test';
        $host->stripe_completed_at = now();
        $host->stripe_charges_enabled = true;
        $host->stripe_payouts_enabled = true;
        $this->assertTrue(app(StripePaymentService::class)->isReady($host));

        $host->stripe_payouts_enabled = false;
        $this->assertFalse(app(StripePaymentService::class)->isReady($host));
    }

    public function test_api_checkout_rejects_host_without_ready_account()
    {
        $host = User::factory()->create([
            'stripe_account_id' => null,
            'stripe_completed_at' => null,
        ]);
        $event = Event::factory()->create(['user_id' => $host->id]);
        $sale = Sale::factory()->create(['event_id' => $event->id]);
        $ticket = Ticket::factory()->create(['event_id' => $event->id, 'price' => 12.50]);
        SaleTicket::factory()->create([
            'sale_id' => $sale->id,
            'ticket_id' => $ticket->id,
            'quantity' => 2,
        ]);

        $this->actingAs($host)
            ->postJson('/api/tickets/' . UrlUtils::encodeId($sale->id) . '/checkout')
            ->assertStatus(422)
            ->assertJson(['error' => 'The host has not completed Stripe account setup']);
    }

    public function test_cancel_redirect_does_not_cancel_paid_or_refunded_sale()
    {
        $host = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $host->id]);

        $paid = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
        ]);
        $refunded = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'refunded',
        ]);

        app(\App\Http\Controllers\TicketController::class)->cancel(
            $event->creatorRole?->subdomain ?: 'test',
            UrlUtils::encodeId($paid->id)
        );
        app(\App\Http\Controllers\TicketController::class)->cancel(
            $event->creatorRole?->subdomain ?: 'test',
            UrlUtils::encodeId($refunded->id)
        );

        $this->assertSame('paid', $paid->fresh()->status);
        $this->assertSame('refunded', $refunded->fresh()->status);
    }
}
