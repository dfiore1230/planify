<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Sale;
use App\Utils\UrlUtils;
use Closure;
use Illuminate\Support\Facades\DB;

class TicketInventory
{
    public function reserve(Event $event, array $requested, string $date, Closure $createSale): ?Sale
    {
        return DB::transaction(function () use ($event, $requested, $date, $createSale) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $tickets = $event->tickets()->orderBy('id')->lockForUpdate()->get();
            $event->setRelation('tickets', $tickets);

            $quantities = [];
            foreach ($requested as $hash => $quantity) {
                if ($quantity <= 0) {
                    continue;
                }
                $id = UrlUtils::decodeId($hash);
                abort_unless($tickets->contains('id', $id), 404);
                $quantities[$id] = ($quantities[$id] ?? 0) + (int) $quantity;
            }

            if ($event->total_tickets_mode === 'combined' && $event->hasSameTicketQuantities()) {
                $capacity = $event->getSameTicketQuantity();
                $totalSold = $tickets->sum(fn ($ticket) => $this->soldForDate($ticket->sold, $date));
                if ($capacity > 0 && array_sum($quantities) > $capacity - $totalSold) {
                    return null;
                }
            } else {
                foreach ($quantities as $id => $quantity) {
                    $ticket = $tickets->firstWhere('id', $id);
                    if ($ticket->quantity > 0 && $quantity > $ticket->quantity - $this->soldForDate($ticket->sold, $date)) {
                        return null;
                    }
                }
            }

            return $createSale($event, $quantities);
        }, 3);
    }

    private function soldForDate(?string $encoded, string $date): int
    {
        $sold = $encoded ? json_decode($encoded, true, 512, JSON_THROW_ON_ERROR) : [];
        if (! is_array($sold) || (isset($sold[$date]) && (! is_numeric($sold[$date]) || $sold[$date] < 0))) {
            throw new \UnexpectedValueException('Invalid ticket inventory.');
        }

        return (int) ($sold[$date] ?? 0);
    }
}
