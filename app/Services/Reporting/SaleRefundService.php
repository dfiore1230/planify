<?php

namespace App\Services\Reporting;

use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleRefundService
{
    public function recordManual(Sale $sale, User $actor, string $amount, string $refundedAt): SaleRefund
    {
        return DB::transaction(function () use ($sale, $actor, $amount, $refundedAt) {
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            $lockedSale->loadMissing('event');
            $amountUnits = $this->toThousandths($amount);
            $paidUnits = $this->toThousandths((string) $lockedSale->payment_amount);
            $refundedUnits = $this->sumRefundUnits($lockedSale);

            if ($amountUnits <= 0 || ! in_array($lockedSale->status, ['paid', 'refunded'], true)) {
                throw ValidationException::withMessages([
                    'refund_amount' => 'Only paid orders can be refunded, and the refund amount must be greater than zero.',
                ]);
            }

            if ($refundedUnits + $amountUnits > $paidUnits) {
                throw ValidationException::withMessages([
                    'refund_amount' => 'The refund amount exceeds the remaining amount paid.',
                ]);
            }

            if ($lockedSale->status === 'refunded' && $refundedUnits === 0) {
                throw ValidationException::withMessages([
                    'refund_amount' => 'This historical refund has no recorded amount. Reconcile it before adding another refund.',
                ]);
            }

            $currency = $lockedSale->event?->ticket_currency_code;
            $refund = $lockedSale->refunds()->create([
                'amount' => $this->fromThousandths($amountUnits),
                'currency' => $currency ? strtoupper((string) $currency) : null,
                'source' => 'manual',
                'refunded_at' => Carbon::parse(
                    $refundedAt,
                    $lockedSale->event?->getEventTimezone() ?? config('app.timezone', 'UTC')
                )->utc(),
                'actor_id' => $actor->id,
            ]);

            $this->updateStatusIfFullyRefunded($lockedSale, $refundedUnits + $amountUnits, $paidUnits);

            return $refund;
        }, 3);
    }

    public function recordStripe(
        Sale $sale,
        string $providerReference,
        string $amount,
        string $currency,
        string $refundedAt
    ): SaleRefund {
        return DB::transaction(function () use ($sale, $providerReference, $amount, $currency, $refundedAt) {
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            $lockedSale->loadMissing('event');
            $amountUnits = $this->toThousandths($amount);
            $eventCurrency = strtoupper((string) $lockedSale->event?->ticket_currency_code);
            $currency = strtoupper($currency);

            if ($amountUnits <= 0 || $providerReference === '') {
                throw ValidationException::withMessages([
                    'refund_amount' => 'The provider reported an invalid refund amount.',
                ]);
            }

            if ($eventCurrency !== '' && $eventCurrency !== $currency) {
                throw ValidationException::withMessages([
                    'refund_amount' => 'The provider refund currency does not match the event currency.',
                ]);
            }

            $refund = $lockedSale->refunds()->firstOrNew([
                'source' => 'stripe',
                'provider_reference' => $providerReference,
            ]);
            $refund->fill([
                'amount' => $this->fromThousandths($amountUnits),
                'currency' => strtoupper($currency),
                'refunded_at' => Carbon::parse($refundedAt, 'UTC')->utc(),
            ]);
            $refund->save();

            $refundedUnits = $this->sumRefundUnits($lockedSale);
            $paidUnits = $this->toThousandths((string) $lockedSale->payment_amount);
            $this->updateStatusIfFullyRefunded($lockedSale, $refundedUnits, $paidUnits);

            return $refund;
        }, 3);
    }

    public function formatStripeMinorAmount(int $amount): string
    {
        return intdiv($amount, 100) . '.' . str_pad((string) (($amount % 100) * 10), 3, '0', STR_PAD_LEFT);
    }

    private function sumRefundUnits(Sale $sale): int
    {
        return $sale->refunds()->pluck('amount')->reduce(function (int $total, $amount): int {
            return $total + $this->toThousandths((string) $amount);
        }, 0);
    }

    private function updateStatusIfFullyRefunded(Sale $sale, int $refundedUnits, int $paidUnits): void
    {
        if ($paidUnits > 0 && $refundedUnits >= $paidUnits && $sale->status !== 'refunded') {
            $sale->status = 'refunded';
            $sale->save();
        }
    }

    private function toThousandths(string $amount): int
    {
        if (! preg_match('/^\d{1,10}(?:\.\d{1,3})?$/', $amount)) {
            throw ValidationException::withMessages([
                'refund_amount' => 'The refund amount must be a non-negative amount with up to three decimal places.',
            ]);
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 1000) + (int) str_pad($fraction, 3, '0');
    }

    private function fromThousandths(int $amount): string
    {
        return intdiv($amount, 1000) . '.' . str_pad((string) ($amount % 1000), 3, '0', STR_PAD_LEFT);
    }
}
