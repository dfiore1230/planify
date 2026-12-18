<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Sale;
use App\Models\User;
use App\Services\Reporting\ReportingAuthorization;
use App\Services\Reporting\ReportingService;
use App\Utils\SimpleSpreadsheetExporter;
use App\Utils\UrlUtils;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportingController extends Controller
{
    private const ORDER_STATUSES = ['paid', 'unpaid', 'cancelled', 'refunded', 'expired'];

    private const PERIODS = ['today', 'last_7_days', 'last_30_days', 'last_90_days', 'this_month', 'last_month', 'custom'];

    public function index(
        Request $request,
        ReportingService $reportingService,
        ReportingAuthorization $reportingAuthorization
    ) {
        [$report, $events, $context] = $this->makeReport($request, $reportingService, $reportingAuthorization);
        $orders = $reportingService->orders(
            $context['event_ids'],
            $context['from'],
            $context['to'],
            $context['filters']
        )->paginate(25)->withQueryString();

        return view('reports.index', compact('report', 'events', 'orders'));
    }

    public function api(
        Request $request,
        ReportingService $reportingService,
        ReportingAuthorization $reportingAuthorization
    ) {
        [$report, $events, $context] = $this->makeReport($request, $reportingService, $reportingAuthorization);
        $report['events'] = $events->map(fn (Event $event) => [
            'id' => $event->id,
            'name' => $event->name,
            'currency' => $event->ticket_currency_code,
        ])->values();
        return response()->json(['data' => $report])->header('Cache-Control', 'no-store');
    }

    public function apiOrders(
        Request $request,
        ReportingService $reportingService,
        ReportingAuthorization $reportingAuthorization
    ) {
        $context = $this->reportContext($request, $reportingAuthorization);
        $orders = $reportingService->orders(
            $context['event_ids'],
            $context['from'],
            $context['to'],
            $context['filters']
        )->paginate(50)->withQueryString();
        $orders->through(fn (Sale $sale) => $this->orderData($sale, $context['timezone']));

        return response()->json(['data' => $orders])->header('Cache-Control', 'no-store');
    }

    public function export(
        Request $request,
        string $format,
        ReportingService $reportingService,
        ReportingAuthorization $reportingAuthorization
    ) {
        abort_unless(in_array($format, ['csv', 'xlsx'], true), 404);
        $context = $this->reportContext($request, $reportingAuthorization);
        $query = $reportingService->orders(
            $context['event_ids'],
            $context['from'],
            $context['to'],
            $context['filters']
        );
        $filename = 'planify-report-orders-' . now()->format('Ymd-His');

        if ($format === 'csv') {
            return $this->streamCsv($query, $context['timezone'], $filename . '.csv');
        }

        if ((clone $query)->count() > 5000) {
            abort(422, 'XLSX exports are limited to 5,000 orders. Use CSV for larger reports.');
        }

        $rows = [$this->orderHeaders()];
        foreach ($query->reorder()->orderBy('sales.id')->get() as $sale) {
            $rows[] = $this->orderRow($sale, $context['timezone']);
        }

        $response = SimpleSpreadsheetExporter::downloadXlsx($rows, $filename . '.xlsx', 'Report orders');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function streamCsv($query, string $timezone, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($query, $timezone) {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                throw new RuntimeException('Unable to open the report export stream.');
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $this->orderHeaders());
            $query->reorder()->orderBy('sales.id')->chunkById(
                500,
                function ($sales) use ($handle, $timezone) {
                    foreach ($sales as $sale) {
                        fputcsv($handle, array_map(
                            fn ($value) => $this->spreadsheetSafeCell($value),
                            $this->orderRow($sale, $timezone)
                        ));
                    }
                },
                'sales.id',
                'id'
            );
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function orderHeaders(): array
    {
        return ['Event', 'Order ID', 'Order date', 'Event date', 'Buyer name', 'Buyer email', 'Status', 'Ticket types', 'Quantity', 'Amount', 'Currency', 'Payment method', 'Transaction reference'];
    }

    private function orderRow(Sale $sale, string $timezone): array
    {
        $ticketTypes = $sale->saleTickets
            ->map(fn ($saleTicket) => trim((string) ($saleTicket->ticket?->type ?: 'Ticket')) . ' x ' . (int) $saleTicket->quantity)
            ->implode('; ');

        return [
            $sale->event?->name,
            $sale->id,
            $sale->created_at?->copy()->setTimezone($timezone)->format('Y-m-d H:i:s'),
            $sale->event_date,
            $sale->name,
            $sale->email,
            $sale->status,
            $ticketTypes,
            $sale->saleTickets->sum('quantity'),
            $sale->payment_amount,
            strtoupper((string) ($sale->event?->ticket_currency_code ?: 'unknown')),
            $sale->payment_method,
            $sale->transaction_reference,
        ];
    }

    private function spreadsheetSafeCell(mixed $value): string|int|float|null
    {
        if (! is_string($value)) {
            return $value;
        }

        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1
            ? "'" . $value
            : $value;
    }

    private function orderData(Sale $sale, string $timezone): array
    {
        return [
            'event' => $sale->event?->name,
            'id' => $sale->id,
            'order_date' => $sale->created_at?->copy()->setTimezone($timezone)->toIso8601String(),
            'event_date' => $sale->event_date,
            'buyer_name' => $sale->name,
            'buyer_email' => $sale->email,
            'status' => $sale->status,
            'tickets' => $sale->saleTickets->map(fn ($saleTicket) => [
                'type' => $saleTicket->ticket?->type ?: 'Ticket',
                'quantity' => (int) $saleTicket->quantity,
            ])->values(),
            'quantity' => (int) $sale->saleTickets->sum('quantity'),
            'amount' => (float) $sale->payment_amount,
            'currency' => strtoupper((string) ($sale->event?->ticket_currency_code ?: 'unknown')),
            'payment_method' => $sale->payment_method,
            'transaction_reference' => $sale->transaction_reference,
        ];
    }

    private function makeReport(
        Request $request,
        ReportingService $reportingService,
        ReportingAuthorization $reportingAuthorization
    ): array {
        $context = $this->reportContext($request, $reportingAuthorization);
        $report = $reportingService->build(
            $context['event_ids'],
            $context['from'],
            $context['to'],
            $context['timezone'],
            $context['selected_event'],
            $context['filters']
        );
        $report['options'] = $this->reportOptions($context['event_ids']);
        $report['events'] = $context['events']->map(fn (Event $event) => [
            'id' => $event->id,
            'name' => $event->name,
            'currency' => $event->ticket_currency_code,
        ])->values();

        return [$report, $context['events'], $context];
    }

    private function reportOptions(array $eventIds): array
    {
        return [
            'ticket_types' => DB::table('tickets')
                ->whereIn('event_id', $eventIds)
                ->where('is_deleted', false)
                ->selectRaw("COALESCE(type, ?) AS type", ['Ticket'])
                ->distinct()
                ->orderBy('type')
                ->pluck('type')
                ->values(),
            'statuses' => self::ORDER_STATUSES,
            'attendance_sources' => ['all', 'scans', 'manual_check_ins'],
            'periods' => self::PERIODS,
        ];
    }

    private function reportContext(Request $request, ReportingAuthorization $reportingAuthorization): array
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($reportingAuthorization->canViewReports($user), 403);
        $events = $reportingAuthorization->authorizedEvents($user);
        $validated = $request->validate([
            'event_id' => ['nullable', 'string', 'max:64'],
            'period' => ['nullable', Rule::in(self::PERIODS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'ticket_type' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(array_merge(['all'], self::ORDER_STATUSES))],
            'attendance_source' => ['nullable', Rule::in(['all', 'scans', 'manual_check_ins'])],
        ]);

        $selectedEvent = null;
        if (! empty($validated['event_id'])) {
            $eventId = $this->decodeEventId($validated['event_id']);
            $selectedEvent = $events->firstWhere('id', $eventId);

            if (! $selectedEvent) {
                abort(403, 'You are not authorized to view reports for that event.');
            }
        }

        $timezone = $selectedEvent
            ? $selectedEvent->getEventTimezone()
            : ($user->timezone ?: config('app.timezone', 'UTC'));

        try {
            $now = Carbon::now($timezone);
        } catch (\Exception) {
            throw ValidationException::withMessages([
                'timezone' => 'The configured reporting timezone is invalid.',
            ]);
        }

        $period = $validated['period'] ?? ((! empty($validated['from']) || ! empty($validated['to'])) ? 'custom' : 'last_30_days');
        [$from, $to] = $this->dateRange($period, $validated, $now, $timezone);

        if ($from->gt($to)) {
            throw ValidationException::withMessages([
                'from' => 'The start date must be on or before the end date.',
            ]);
        }

        if ($from->diffInDays($to) > 365) {
            throw ValidationException::withMessages([
                'to' => 'Choose a reporting range of 366 days or less.',
            ]);
        }

        $eventIds = $selectedEvent ? [$selectedEvent->id] : $events->modelKeys();
        $filters = [
            'ticket_type' => $validated['ticket_type'] ?? null,
            'status' => $validated['status'] ?? 'all',
            'attendance_source' => $validated['attendance_source'] ?? 'all',
            'period' => $period,
        ];

        return compact('events', 'timezone', 'from', 'to', 'filters')
            + [
                'event_ids' => $eventIds,
                'selected_event' => $selectedEvent,
            ];
    }

    private function dateRange(string $period, array $validated, Carbon $now, string $timezone): array
    {
        $today = $now->copy()->startOfDay();

        return match ($period) {
            'today' => [$today, $today->copy()],
            'last_7_days' => [$today->copy()->subDays(6), $today->copy()],
            'last_30_days' => [$today->copy()->subDays(29), $today->copy()],
            'last_90_days' => [$today->copy()->subDays(89), $today->copy()],
            'this_month' => [$today->copy()->startOfMonth(), $today->copy()],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth(),
                $today->copy()->subMonthNoOverflow()->endOfMonth(),
            ],
            'custom' => $this->customDateRange($validated, $timezone),
            default => throw ValidationException::withMessages([
                'period' => 'Choose a valid reporting period.',
            ]),
        };
    }

    private function customDateRange(array $validated, string $timezone): array
    {
        if (empty($validated['from']) || empty($validated['to'])) {
            throw ValidationException::withMessages([
                'from' => 'Choose both a start and end date for a custom reporting period.',
            ]);
        }

        return [
            Carbon::createFromFormat('!Y-m-d', $validated['from'], $timezone),
            Carbon::createFromFormat('!Y-m-d', $validated['to'], $timezone),
        ];
    }

    private function decodeEventId(string $eventId): ?int
    {
        try {
            $decoded = UrlUtils::decodeId($eventId);
        } catch (\Throwable) {
            $decoded = null;
        }

        if ($decoded !== null && ctype_digit((string) $decoded)) {
            return (int) $decoded;
        }

        return ctype_digit($eventId) ? (int) $eventId : null;
    }
}
