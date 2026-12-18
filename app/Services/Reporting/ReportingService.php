<?php

namespace App\Services\Reporting;

use App\Models\Event;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ReportingService
{
    public function build(
        array $eventIds,
        Carbon $from,
        Carbon $to,
        string $timezone,
        ?Event $event = null,
        array $filters = []
    ): array
    {
        $startUtc = $from->copy()->utc()->toDateTimeString();
        $endUtc = $to->copy()->addDay()->utc()->toDateTimeString();
        $dateCase = $this->dateBucketCase('sales.created_at', $from, $to, $timezone);
        $baseSales = DB::table('sales')
            ->join('events', 'events.id', '=', 'sales.event_id')
            ->whereIn('sales.event_id', $eventIds)
            ->where('sales.is_deleted', false);
        $this->applySalesFilters($baseSales, $filters);
        $eligibleSaleIds = (clone $baseSales)->select('sales.id');

        $totals = (clone $baseSales)
            ->where('sales.created_at', '>=', $startUtc)
            ->where('sales.created_at', '<', $endUtc)
            ->selectRaw("UPPER(COALESCE(events.ticket_currency_code, 'unknown')) AS currency")
            ->selectRaw('COUNT(*) AS order_count')
            ->selectRaw("SUM(CASE WHEN sales.status = 'paid' THEN 1 ELSE 0 END) AS paid_orders")
            ->selectRaw("SUM(CASE WHEN sales.status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid_orders")
            ->selectRaw("SUM(CASE WHEN sales.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_orders")
            ->selectRaw("SUM(CASE WHEN sales.status = 'expired' THEN 1 ELSE 0 END) AS expired_orders")
            ->selectRaw("SUM(CASE WHEN sales.status = 'refunded' THEN 1 ELSE 0 END) AS refunded_orders")
            ->selectRaw("SUM(CASE WHEN sales.status IN ('paid', 'refunded') THEN sales.payment_amount ELSE 0 END) AS gross_paid")
            ->groupBy('events.ticket_currency_code')
            ->get()
            ->keyBy(fn ($row) => $row->currency ?: 'unknown');

        $cohortRefunds = DB::table('sale_refunds')
            ->join('sales', 'sales.id', '=', 'sale_refunds.sale_id')
            ->join('events', 'events.id', '=', 'sales.event_id')
            ->whereIn('sales.id', $eligibleSaleIds)
            ->where('sales.created_at', '>=', $startUtc)
            ->where('sales.created_at', '<', $endUtc)
            ->selectRaw("UPPER(COALESCE(NULLIF(sale_refunds.currency, ''), events.ticket_currency_code, 'unknown')) AS currency")
            ->selectRaw('SUM(sale_refunds.amount) AS amount')
            ->groupByRaw("UPPER(COALESCE(NULLIF(sale_refunds.currency, ''), events.ticket_currency_code, 'unknown'))")
            ->get()
            ->keyBy('currency');

        $unknownRefunds = (clone $baseSales)
            ->where('sales.created_at', '>=', $startUtc)
            ->where('sales.created_at', '<', $endUtc)
            ->where('sales.status', 'refunded')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('sale_refunds')
                    ->whereColumn('sale_refunds.sale_id', 'sales.id');
            })
            ->selectRaw("UPPER(COALESCE(events.ticket_currency_code, 'unknown')) AS currency, COUNT(*) AS order_count")
            ->groupBy('events.ticket_currency_code')
            ->get()
            ->keyBy('currency');

        $dailySales = (clone $baseSales)
            ->where('sales.created_at', '>=', $startUtc)
            ->where('sales.created_at', '<', $endUtc)
            ->selectRaw($dateCase . ' AS report_day')
            ->selectRaw("UPPER(COALESCE(events.ticket_currency_code, 'unknown')) AS currency")
            ->selectRaw("SUM(CASE WHEN sales.status = 'paid' THEN 1 ELSE 0 END) AS paid_orders")
            ->selectRaw("SUM(CASE WHEN sales.status IN ('paid', 'refunded') THEN sales.payment_amount ELSE 0 END) AS gross_paid")
            ->groupBy('report_day', 'events.ticket_currency_code')
            ->get();

        $refundCase = $this->dateBucketCase('sale_refunds.refunded_at', $from, $to, $timezone);
        $dailyRefunds = DB::table('sale_refunds')
            ->join('sales', 'sales.id', '=', 'sale_refunds.sale_id')
            ->join('events', 'events.id', '=', 'sales.event_id')
            ->whereIn('sales.id', $eligibleSaleIds)
            ->where('sale_refunds.refunded_at', '>=', $startUtc)
            ->where('sale_refunds.refunded_at', '<', $endUtc)
            ->selectRaw($refundCase . ' AS report_day')
            ->selectRaw("UPPER(COALESCE(NULLIF(sale_refunds.currency, ''), events.ticket_currency_code, 'unknown')) AS currency")
            ->selectRaw('SUM(sale_refunds.amount) AS refunded')
            ->groupBy('report_day')
            ->groupByRaw("UPPER(COALESCE(NULLIF(sale_refunds.currency, ''), events.ticket_currency_code, 'unknown'))")
            ->get();

        $dailyScans = collect();
        if (($filters['attendance_source'] ?? 'all') !== 'manual_check_ins') {
            $scanQuery = DB::table('sale_ticket_entries')
                ->join('sale_tickets', 'sale_tickets.id', '=', 'sale_ticket_entries.sale_ticket_id')
                ->join('tickets', 'tickets.id', '=', 'sale_tickets.ticket_id')
                ->join('sales', 'sales.id', '=', 'sale_tickets.sale_id')
                ->join('events', 'events.id', '=', 'sales.event_id')
                ->whereIn('sales.id', $eligibleSaleIds)
                ->whereNotNull('sale_ticket_entries.scanned_at')
                ->where('sale_ticket_entries.scanned_at', '>=', $startUtc)
                ->where('sale_ticket_entries.scanned_at', '<', $endUtc);
            $this->applyTicketTypeFilter($scanQuery, 'tickets.type', $filters['ticket_type'] ?? null);
            $dailyScans = $scanQuery
                ->selectRaw($this->dateBucketCase('sale_ticket_entries.scanned_at', $from, $to, $timezone) . ' AS report_day')
                ->selectRaw("UPPER(COALESCE(events.ticket_currency_code, 'unknown')) AS currency")
                ->selectRaw('COUNT(*) AS scan_count')
                ->groupBy('report_day', 'events.ticket_currency_code')
                ->get();
        }

        $dailyCheckIns = collect();
        if (($filters['attendance_source'] ?? 'all') !== 'scans') {
            $dailyCheckIns = DB::table('check_ins')
                ->join('events', 'events.id', '=', 'check_ins.event_id')
                ->whereIn('check_ins.event_id', $eventIds)
                ->where('check_ins.checked_in_at', '>=', $startUtc)
                ->where('check_ins.checked_in_at', '<', $endUtc)
                ->selectRaw($this->dateBucketCase('check_ins.checked_in_at', $from, $to, $timezone) . ' AS report_day')
                ->selectRaw("UPPER(COALESCE(events.ticket_currency_code, 'unknown')) AS currency")
                ->selectRaw('COUNT(*) AS check_in_count')
                ->groupBy('report_day', 'events.ticket_currency_code')
                ->get();
        }

        $ticketTypeQuery = DB::table('sale_tickets')
            ->join('sales', 'sales.id', '=', 'sale_tickets.sale_id')
            ->join('tickets', 'tickets.id', '=', 'sale_tickets.ticket_id')
            ->join('events', 'events.id', '=', 'sales.event_id')
            ->whereIn('sales.id', $eligibleSaleIds)
            ->where('sales.created_at', '>=', $startUtc)
            ->where('sales.created_at', '<', $endUtc);
        $this->applyTicketTypeFilter($ticketTypeQuery, 'tickets.type', $filters['ticket_type'] ?? null);
        $ticketTypes = $ticketTypeQuery
            ->selectRaw("UPPER(COALESCE(events.ticket_currency_code, 'unknown')) AS currency")
            ->selectRaw("COALESCE(tickets.type, ?) AS ticket_type", ['Ticket'])
            ->selectRaw('sales.status')
            ->selectRaw('COUNT(DISTINCT sales.id) AS orders')
            ->selectRaw('SUM(sale_tickets.quantity) AS quantity')
            ->groupBy('events.ticket_currency_code', 'tickets.type', 'sales.status')
            ->orderBy('ticket_type')
            ->get();

        $currencies = collect()
            ->merge($totals->keys())
            ->merge($cohortRefunds->keys())
            ->merge($unknownRefunds->keys())
            ->merge($dailySales->pluck('currency'))
            ->merge($dailyRefunds->pluck('currency'))
            ->merge($dailyScans->pluck('currency'))
            ->merge($dailyCheckIns->pluck('currency'))
            ->merge($ticketTypes->pluck('currency'))
            ->unique()
            ->values();

        $capacityByCurrency = $this->currentCapacity($eventIds, $filters['ticket_type'] ?? null);
        $currencies = $currencies->merge(array_keys($capacityByCurrency))->unique()->values();
        $reports = [];
        $dates = $this->datesBetween($from, $to, $timezone);

        foreach ($currencies as $currency) {
            $totalsRow = $totals->get($currency);
            $refundAmount = (float) ($cohortRefunds->get($currency)->amount ?? 0);
            $unknownRefundCount = (int) ($unknownRefunds->get($currency)->order_count ?? 0);
            $series = collect($dates)->map(fn (string $date) => [
                'date' => $date,
                'paid_orders' => 0,
                'gross_paid' => 0.0,
                'refunds' => 0.0,
                'scans' => 0,
                'manual_check_ins' => 0,
            ])->keyBy('date');
            $putDaily = function ($row, array $values) use ($series): void {
                if (! $series->has($row->report_day)) {
                    throw new \LogicException('A report aggregate fell outside its requested local date range.');
                }

                $series->put($row->report_day, array_merge($series->get($row->report_day), $values));
            };

            foreach ($dailySales->where('currency', $currency) as $row) {
                $putDaily($row, [
                    'paid_orders' => (int) $row->paid_orders,
                    'gross_paid' => (float) $row->gross_paid,
                ]);
            }
            foreach ($dailyRefunds->where('currency', $currency) as $row) {
                $putDaily($row, [
                    'refunds' => (float) $row->refunded,
                ]);
            }
            foreach ($dailyScans->where('currency', $currency) as $row) {
                $putDaily($row, [
                    'scans' => (int) $row->scan_count,
                ]);
            }
            foreach ($dailyCheckIns->where('currency', $currency) as $row) {
                $putDaily($row, [
                    'manual_check_ins' => (int) $row->check_in_count,
                ]);
            }

            $capacity = $capacityByCurrency[$currency] ?? [
                'capacity' => null,
                'sold' => 0,
            ];
            $capacity['sell_through_percent'] = $capacity['capacity'] > 0
                ? round(($capacity['sold'] / $capacity['capacity']) * 100, 1)
                : null;

            $reports[$currency] = [
                'metrics' => [
                    'order_count' => (int) ($totalsRow->order_count ?? 0),
                    'paid_orders' => (int) ($totalsRow->paid_orders ?? 0),
                    'unpaid_orders' => (int) ($totalsRow->unpaid_orders ?? 0),
                    'cancelled_orders' => (int) ($totalsRow->cancelled_orders ?? 0),
                    'expired_orders' => (int) ($totalsRow->expired_orders ?? 0),
                    'refunded_orders' => (int) ($totalsRow->refunded_orders ?? 0),
                    'gross_paid' => (float) ($totalsRow->gross_paid ?? 0),
                    'actual_refunds_for_order_cohort' => $refundAmount,
                    'net_after_known_refunds' => (float) ($totalsRow->gross_paid ?? 0) - $refundAmount,
                    'unknown_historical_refund_orders' => $unknownRefundCount,
                ],
                'ticket_types' => $ticketTypes
                    ->where('currency', $currency)
                    ->values()
                    ->map(fn ($row) => [
                        'type' => $row->ticket_type,
                        'status' => $row->status,
                        'orders' => (int) $row->orders,
                        'quantity' => (int) $row->quantity,
                    ]),
                'capacity' => $capacity,
                'daily' => $series->values(),
            ];
        }

        return [
            'filters' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'timezone' => $timezone,
                'time_basis' => 'order_date_for_sales; refund_date_for_refund_activity; event_date_for_capacity',
                'event_id' => $event?->id,
                'ticket_type' => $filters['ticket_type'] ?? null,
                'status' => $filters['status'] ?? 'all',
                'attendance_source' => $filters['attendance_source'] ?? 'all',
                'period' => $filters['period'] ?? 'last_30_days',
            ],
            'currencies' => $reports,
        ];
    }

    public function orders(array $eventIds, Carbon $from, Carbon $to, array $filters = []): Builder
    {
        $query = Sale::query()
            ->with(['event:id,name,ticket_currency_code', 'saleTickets.ticket:id,type'])
            ->whereIn('sales.event_id', $eventIds)
            ->where('sales.is_deleted', false)
            ->where('sales.created_at', '>=', $from->copy()->utc()->toDateTimeString())
            ->where('sales.created_at', '<', $to->copy()->addDay()->utc()->toDateTimeString());

        if (($filters['status'] ?? 'all') !== 'all') {
            $query->where('sales.status', $filters['status']);
        }
        if (! empty($filters['ticket_type'])) {
            $query->whereHas('saleTickets.ticket', function (Builder $tickets) use ($filters) {
                $this->applyTicketTypeFilter($tickets->getQuery(), 'tickets.type', $filters['ticket_type']);
            });
        }
        return $query->orderByDesc('sales.created_at')->orderByDesc('sales.id');
    }

    private function applySalesFilters($query, array $filters): void
    {
        if (($filters['status'] ?? 'all') !== 'all') {
            $query->where('sales.status', $filters['status']);
        }

        $this->applyTicketTypeFilter($query, 'tickets.type', $filters['ticket_type'] ?? null, true);
    }

    private function applyTicketTypeFilter($query, string $column, ?string $ticketType, bool $useExists = false): void
    {
        if ($ticketType === null || $ticketType === '') {
            return;
        }

        if ($useExists) {
            $query->whereExists(function ($tickets) use ($ticketType) {
                $tickets->selectRaw('1')
                    ->from('sale_tickets')
                    ->join('tickets', 'tickets.id', '=', 'sale_tickets.ticket_id')
                    ->whereColumn('sale_tickets.sale_id', 'sales.id');
                $this->whereTicketType($tickets, 'tickets.type', $ticketType);
            });

            return;
        }

        $this->whereTicketType($query, $column, $ticketType);
    }

    private function whereTicketType($query, string $column, string $ticketType): void
    {
        $query->where(function ($types) use ($column, $ticketType) {
            if ($ticketType === 'Ticket') {
                $types->whereNull($column)->orWhere($column, $ticketType);
            } else {
                $types->where($column, $ticketType);
            }
        });
    }

    private function currentCapacity(array $eventIds, ?string $ticketType = null): array
    {
        $events = Event::query()->with(['tickets'])->whereIn('id', $eventIds)->get();
        $capacityByCurrency = [];

        foreach ($events as $event) {
            $currency = strtoupper($event->ticket_currency_code ?: 'unknown');
            $tickets = $event->tickets
                ->where('is_deleted', false)
                ->filter(function ($ticket) use ($ticketType) {
                    if ($ticketType === null || $ticketType === '') {
                        return true;
                    }
                    if ($ticketType === 'Ticket') {
                        return $ticket->type === null || $ticket->type === 'Ticket';
                    }
                    return $ticket->type === $ticketType;
                });
            $sold = $tickets->sum(function ($ticket) {
                $byDate = json_decode((string) $ticket->sold, true);

                return is_array($byDate) ? array_sum(array_map('intval', $byDate)) : 0;
            });
            $capacity = null;
            if ($event->total_tickets_mode === 'combined' && $event->hasSameTicketQuantities()) {
                $capacity = $event->getSameTicketQuantity();
            } else {
                $unlimited = $tickets->contains(fn ($ticket) => (int) $ticket->quantity <= 0);
                $capacity = $unlimited ? null : $tickets->sum(fn ($ticket) => (int) $ticket->quantity);
            }

            if (! array_key_exists($currency, $capacityByCurrency)) {
                $capacityByCurrency[$currency] = ['capacity' => 0, 'sold' => 0];
            }
            if ($capacity === null) {
                $capacityByCurrency[$currency]['capacity'] = null;
            } elseif ($capacityByCurrency[$currency]['capacity'] !== null) {
                $capacityByCurrency[$currency]['capacity'] += $capacity;
            }
            $capacityByCurrency[$currency]['sold'] += $sold;
        }

        return $capacityByCurrency;
    }

    private function datesBetween(Carbon $from, Carbon $to, string $timezone): array
    {
        $dates = [];
        $date = $from->copy()->setTimezone($timezone)->startOfDay();
        $lastDate = $to->copy()->setTimezone($timezone)->startOfDay();

        while ($date->lte($lastDate)) {
            $dates[] = $date->toDateString();
            $date->addDay();
        }

        return $dates;
    }

    private function dateBucketCase(string $column, Carbon $from, Carbon $to, string $timezone): string
    {
        $pdo = DB::connection()->getPdo();
        $date = $from->copy()->setTimezone($timezone)->startOfDay();
        $lastDate = $to->copy()->setTimezone($timezone)->startOfDay();
        $parts = ['CASE'];

        while ($date->lte($lastDate)) {
            $dayStart = $date->copy();
            $dayEnd = $dayStart->copy()->addDay();
            $parts[] = 'WHEN ' . $column . ' >= ' . $pdo->quote($dayStart->copy()->utc()->toDateTimeString())
                . ' AND ' . $column . ' < ' . $pdo->quote($dayEnd->copy()->utc()->toDateTimeString())
                . ' THEN ' . $pdo->quote($date->toDateString());
            $date->addDay();
        }

        $parts[] = 'ELSE NULL END';

        return implode(' ', $parts);
    }
}
