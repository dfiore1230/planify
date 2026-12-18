<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\User;
use App\Services\Reporting\SaleRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SaleRefundTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_partial_refunds_are_recorded_and_full_refund_updates_status(): void
    {
        $event = Event::factory()->create(['ticket_currency_code' => 'USD']);
        $sale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
            'payment_amount' => '10.000',
        ]);
        $actor = User::factory()->create();
        $service = app(SaleRefundService::class);

        $first = $service->recordManual($sale, $actor, '3.250', '2026-12-01 10:00:00');
        $this->assertSame('3.250', $first->amount);
        $this->assertSame('USD', $first->currency);
        $this->assertSame('paid', $sale->fresh()->status);

        $second = $service->recordManual($sale, $actor, '6.750', '2026-12-02 10:00:00');

        $this->assertSame('6.750', $second->amount);
        $this->assertSame('refunded', $sale->fresh()->status);
        $this->assertSame(2, SaleRefund::where('sale_id', $sale->id)->count());
    }

    public function test_refund_amount_cannot_exceed_paid_amount(): void
    {
        $event = Event::factory()->create();
        $sale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
            'payment_amount' => '10.000',
        ]);

        try {
            app(SaleRefundService::class)->recordManual(
                $sale,
                User::factory()->create(),
                '10.001',
                '2026-12-01 10:00:00'
            );
            $this->fail('The service should reject over-refunding.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('refund_amount', $exception->errors());
        }

        $this->assertSame(0, $sale->refunds()->count());
        $this->assertSame('paid', $sale->fresh()->status);
    }

    public function test_historical_refund_without_amount_cannot_be_extended(): void
    {
        $event = Event::factory()->create();
        $sale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'refunded',
            'payment_amount' => '10.000',
        ]);

        try {
            app(SaleRefundService::class)->recordManual(
                $sale,
                User::factory()->create(),
                '1.000',
                '2026-12-01 10:00:00'
            );
            $this->fail('A historical refund with unknown amount must be reconciled first.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('refund_amount', $exception->errors());
        }

        $this->assertSame(0, $sale->refunds()->count());
    }

    public function test_stripe_refund_records_are_idempotent_by_provider_reference(): void
    {
        $event = Event::factory()->create(['ticket_currency_code' => 'USD']);
        $sale = Sale::factory()->create([
            'event_id' => $event->id,
            'status' => 'paid',
            'payment_amount' => '10.000',
        ]);
        $service = app(SaleRefundService::class);

        $first = $service->recordStripe($sale, 're_test_123', '3.250', 'usd', '2026-12-01 10:00:00');
        $again = $service->recordStripe($sale, 're_test_123', '3.250', 'usd', '2026-12-01 10:00:00');

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, $sale->refunds()->count());
        $this->assertSame('paid', $sale->fresh()->status);
    }

    public function test_stripe_minor_units_are_formatted_without_float_rounding(): void
    {
        $this->assertSame(
            '123.450',
            app(SaleRefundService::class)->formatStripeMinorAmount(12345)
        );
    }
}
