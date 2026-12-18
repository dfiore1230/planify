<x-app-admin-layout>
    <div class="mx-auto max-w-7xl space-y-8 py-8">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Event reports</h1>
            <p class="mt-1 text-sm text-gray-600">
                Sales use order date. Refund activity uses the recorded refund date. Attendance sources are shown separately.
            </p>
        </div>

        <form method="GET" action="{{ route('reports.index') }}" class="grid gap-4 rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <label for="report-event" class="block text-sm font-medium text-gray-700">Event</label>
                <select id="report-event" name="event_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                    <option value="">All authorized events</option>
                    @foreach ($events as $event)
                        <option value="{{ $event->id }}" @selected((string) ($report['filters']['event_id'] ?? '') === (string) $event->id)>{{ $event->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="report-period" class="block text-sm font-medium text-gray-700">Date range</label>
                <select id="report-period" name="period" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                    @foreach (['today' => 'Today', 'last_7_days' => 'Last 7 days', 'last_30_days' => 'Last 30 days', 'last_90_days' => 'Last 90 days', 'this_month' => 'This month', 'last_month' => 'Last month', 'custom' => 'Custom dates'] as $period => $label)
                        <option value="{{ $period }}" @selected(($report['filters']['period'] ?? 'last_30_days') === $period)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="report-from" class="block text-sm font-medium text-gray-700">From</label>
                <input id="report-from" type="date" name="from" value="{{ $report['filters']['from'] }}" required onchange="document.getElementById('report-period').value='custom'" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
            </div>
            <div>
                <label for="report-to" class="block text-sm font-medium text-gray-700">To</label>
                <input id="report-to" type="date" name="to" value="{{ $report['filters']['to'] }}" required onchange="document.getElementById('report-period').value='custom'" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
            </div>
            <div>
                <label for="report-ticket-type" class="block text-sm font-medium text-gray-700">Ticket type</label>
                <select id="report-ticket-type" name="ticket_type" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                    <option value="">All ticket types</option>
                    @foreach ($report['options']['ticket_types'] as $type)
                        <option value="{{ $type }}" @selected(($report['filters']['ticket_type'] ?? '') === $type)>{{ $type }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="report-status" class="block text-sm font-medium text-gray-700">Order status</label>
                <select id="report-status" name="status" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                    <option value="all" @selected(($report['filters']['status'] ?? 'all') === 'all')>All statuses</option>
                    @foreach ($report['options']['statuses'] as $status)
                        <option value="{{ $status }}" @selected(($report['filters']['status'] ?? 'all') === $status)>{{ ucfirst($status) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="report-attendance" class="block text-sm font-medium text-gray-700">Attendance series</label>
                <select id="report-attendance" name="attendance_source" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                    <option value="all" @selected(($report['filters']['attendance_source'] ?? 'all') === 'all')>Scans and manual check-ins</option>
                    <option value="scans" @selected(($report['filters']['attendance_source'] ?? 'all') === 'scans')>Scans only</option>
                    <option value="manual_check_ins" @selected(($report['filters']['attendance_source'] ?? 'all') === 'manual_check_ins')>Manual check-ins only</option>
                </select>
            </div>
            <div class="flex items-end">
                <button type="submit" class="inline-flex w-full justify-center rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Apply filters</button>
            </div>
        </form>

        <div class="flex flex-wrap gap-3">
            <a class="rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-gray-50" href="{{ route('reports.export', array_merge(request()->query(), ['format' => 'csv'])) }}">Export filtered orders (CSV)</a>
            <a class="rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-gray-50" href="{{ route('reports.export', array_merge(request()->query(), ['format' => 'xlsx'])) }}">Export filtered orders (XLSX)</a>
        </div>

        <p class="text-sm text-gray-500">
            Dates shown in {{ $report['filters']['timezone'] }}.
            @if ($events->isEmpty())
                No events are available for reporting.
            @endif
        </p>

        @forelse ($report['currencies'] as $currency => $data)
            @php
                $daily = collect($data['daily']);
                $ticketTypes = collect($data['ticket_types'])->groupBy('type');
                $maxOrders = max(1, (int) $daily->max('paid_orders'));
                $maxMoney = max(1, (float) $daily->max('gross_paid'), (float) $daily->max('refunds'));
                $maxAttendance = max(1, (int) $daily->max('scans'), (int) $daily->max('manual_check_ins'));
                $statusColors = [
                    'paid' => 'bg-emerald-600',
                    'unpaid' => 'bg-amber-500',
                    'cancelled' => 'bg-slate-500',
                    'expired' => 'bg-orange-600',
                    'refunded' => 'bg-rose-600',
                ];
            @endphp
            <section class="space-y-6 rounded-xl border border-gray-200 bg-white p-5 shadow-sm" aria-labelledby="report-{{ \Illuminate\Support\Str::slug($currency) }}">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="report-{{ \Illuminate\Support\Str::slug($currency) }}" class="text-xl font-semibold text-gray-900">
                        {{ $currency }} report
                    </h2>
                </div>

                <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div class="rounded-lg bg-gray-50 p-4"><dt class="text-sm text-gray-600">Gross paid</dt><dd class="mt-1 text-xl font-semibold text-gray-900">{{ number_format($data['metrics']['gross_paid'], 2) }} {{ $currency }}</dd></div>
                    <div class="rounded-lg bg-gray-50 p-4"><dt class="text-sm text-gray-600">Paid orders</dt><dd class="mt-1 text-xl font-semibold text-gray-900">{{ number_format($data['metrics']['paid_orders']) }}</dd></div>
                    <div class="rounded-lg bg-gray-50 p-4"><dt class="text-sm text-gray-600">Known refunds for these orders</dt><dd class="mt-1 text-xl font-semibold text-gray-900">{{ number_format($data['metrics']['actual_refunds_for_order_cohort'], 2) }} {{ $currency }}</dd></div>
                    <div class="rounded-lg bg-gray-50 p-4"><dt class="text-sm text-gray-600">Net after known refunds</dt><dd class="mt-1 text-xl font-semibold text-gray-900">{{ number_format($data['metrics']['net_after_known_refunds'], 2) }} {{ $currency }}</dd></div>
                </dl>
                @if ($data['metrics']['unknown_historical_refund_orders'] > 0)
                    <p class="rounded-md bg-amber-50 p-3 text-sm text-amber-900">
                        {{ $data['metrics']['unknown_historical_refund_orders'] }} refunded order(s) have no recorded refund amount. Net is incomplete; historical amounts are not inferred.
                    </p>
                @endif

                <div class="grid gap-6 xl:grid-cols-2">
                    <section aria-labelledby="sales-chart-{{ \Illuminate\Support\Str::slug($currency) }}">
                        <h3 id="sales-chart-{{ \Illuminate\Support\Str::slug($currency) }}" class="font-semibold text-gray-900">Paid orders per day</h3>
                        <p class="text-xs text-gray-500">Number of orders; order date in {{ $report['filters']['timezone'] }}.</p>
                        <div class="mt-3 flex h-40 items-end gap-1 overflow-x-auto border-b border-l border-gray-300 px-2 pt-2" role="img" aria-label="Bar chart of paid orders per day">
                            @foreach ($daily as $point)
                                <div class="flex h-full min-w-8 flex-col justify-end text-center" title="{{ $point['date'] }}: {{ $point['paid_orders'] }} paid orders">
                                    <div class="mx-auto w-5 rounded-t bg-indigo-600" style="height: {{ $point['paid_orders'] ? max(2, ($point['paid_orders'] / $maxOrders) * 100) : 0 }}%"></div>
                                    <span class="sr-only">{{ $point['date'] }}: {{ $point['paid_orders'] }} paid orders</span>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-1 flex justify-between text-xs text-gray-500"><span>{{ $daily->first()['date'] ?? '' }}</span><span>{{ $daily->last()['date'] ?? '' }}</span></div>
                    </section>

                    <section aria-labelledby="revenue-chart-{{ \Illuminate\Support\Str::slug($currency) }}">
                        <h3 id="revenue-chart-{{ \Illuminate\Support\Str::slug($currency) }}" class="font-semibold text-gray-900">Revenue and refunds per day</h3>
                        <p class="text-xs text-gray-500">Amount in {{ $currency }}; revenue by order date and refunds by refund date.</p>
                        <div class="mt-3 flex h-40 items-end gap-1 overflow-x-auto border-b border-l border-gray-300 px-2 pt-2" role="img" aria-label="Grouped bar chart of paid revenue and refunds per day">
                            @foreach ($daily as $point)
                                <div class="flex h-full min-w-10 items-end justify-center gap-1" title="{{ $point['date'] }}: revenue {{ number_format($point['gross_paid'], 2) }} {{ $currency }}, refunds {{ number_format($point['refunds'], 2) }} {{ $currency }}">
                                    <div class="w-3 rounded-t bg-emerald-600" style="height: {{ $point['gross_paid'] ? max(2, ($point['gross_paid'] / $maxMoney) * 100) : 0 }}%"></div>
                                    <div class="w-3 rounded-t bg-rose-600" style="height: {{ $point['refunds'] ? max(2, ($point['refunds'] / $maxMoney) * 100) : 0 }}%"></div>
                                    <span class="sr-only">{{ $point['date'] }}: revenue {{ number_format($point['gross_paid'], 2) }} {{ $currency }}, refunds {{ number_format($point['refunds'], 2) }} {{ $currency }}</span>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-2 flex gap-4 text-xs text-gray-600"><span><i class="mr-1 inline-block h-3 w-3 bg-emerald-600"></i>Paid revenue</span><span><i class="mr-1 inline-block h-3 w-3 bg-rose-600"></i>Refunds</span></div>
                    </section>

                    <section aria-labelledby="attendance-chart-{{ \Illuminate\Support\Str::slug($currency) }}">
                        <h3 id="attendance-chart-{{ \Illuminate\Support\Str::slug($currency) }}" class="font-semibold text-gray-900">Attendance activity per day</h3>
                        <p class="text-xs text-gray-500">Ticket scans and manual guest check-ins are separate records and are not added together.</p>
                        <div class="mt-3 flex h-40 items-end gap-1 overflow-x-auto border-b border-l border-gray-300 px-2 pt-2" role="img" aria-label="Grouped bar chart of ticket scans and manual guest check-ins per day">
                            @foreach ($daily as $point)
                                <div class="flex h-full min-w-10 items-end justify-center gap-1" title="{{ $point['date'] }}: {{ $point['scans'] }} scans, {{ $point['manual_check_ins'] }} manual check-ins">
                                    <div class="w-3 rounded-t bg-sky-700" style="height: {{ $point['scans'] ? max(2, ($point['scans'] / $maxAttendance) * 100) : 0 }}%"></div>
                                    <div class="w-3 rounded-t bg-amber-500" style="height: {{ $point['manual_check_ins'] ? max(2, ($point['manual_check_ins'] / $maxAttendance) * 100) : 0 }}%"></div>
                                    <span class="sr-only">{{ $point['date'] }}: {{ $point['scans'] }} scans, {{ $point['manual_check_ins'] }} manual check-ins</span>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-2 flex gap-4 text-xs text-gray-600"><span><i class="mr-1 inline-block h-3 w-3 bg-sky-700"></i>Ticket scans</span><span><i class="mr-1 inline-block h-3 w-3 bg-amber-500"></i>Manual check-ins</span></div>
                    </section>

                    <section aria-labelledby="capacity-{{ \Illuminate\Support\Str::slug($currency) }}">
                        <h3 id="capacity-{{ \Illuminate\Support\Str::slug($currency) }}" class="font-semibold text-gray-900">Current ticket capacity</h3>
                        @if ($data['capacity']['capacity'] !== null)
                            <p class="mt-2 text-sm text-gray-700">{{ number_format($data['capacity']['sold']) }} sold / {{ number_format($data['capacity']['capacity']) }} current capacity</p>
                            <div class="mt-2 h-4 overflow-hidden rounded-full bg-gray-200" role="img" aria-label="Current capacity sell-through: {{ $data['capacity']['sell_through_percent'] }} percent">
                                <div class="h-full bg-indigo-600" style="width: {{ min(100, $data['capacity']['sell_through_percent']) }}%"></div>
                            </div>
                            <p class="mt-1 text-sm text-gray-600">{{ $data['capacity']['sell_through_percent'] }}% sell-through (current capacity; not historical)</p>
                        @else
                            <p class="mt-2 text-sm text-gray-600">Capacity is not finite for all selected events. Current sold tickets: {{ number_format($data['capacity']['sold']) }}.</p>
                        @endif
                    </section>

                    <section aria-labelledby="ticket-status-chart-{{ \Illuminate\Support\Str::slug($currency) }}">
                        <h3 id="ticket-status-chart-{{ \Illuminate\Support\Str::slug($currency) }}" class="font-semibold text-gray-900">Orders by ticket type and status</h3>
                        <p class="text-xs text-gray-500">Each bar shows order counts for that ticket type; an order with multiple ticket types can appear in more than one bar.</p>
                        <div class="mt-3 space-y-3" role="img" aria-label="Stacked bar chart of orders by ticket type and status">
                            @forelse ($ticketTypes as $type => $ordersByStatus)
                                @php $typeOrderCount = max(1, (int) $ordersByStatus->sum('orders')); @endphp
                                <div>
                                    <div class="mb-1 flex justify-between gap-3 text-xs text-gray-700">
                                        <span class="truncate">{{ $type }}</span>
                                        <span>{{ $ordersByStatus->sum('orders') }} orders</span>
                                    </div>
                                    <div class="flex h-5 overflow-hidden rounded bg-gray-100" title="{{ $type }}: {{ $ordersByStatus->sum('orders') }} ticket-type orders">
                                        @foreach ($ordersByStatus as $statusRow)
                                            <div class="{{ $statusColors[$statusRow['status']] ?? 'bg-gray-600' }} h-full"
                                                style="width: {{ ($statusRow['orders'] / $typeOrderCount) * 100 }}%"
                                                title="{{ ucfirst($statusRow['status']) }}: {{ $statusRow['orders'] }} orders"></div>
                                        @endforeach
                                    </div>
                                </div>
                            @empty
                                <p class="text-sm text-gray-600">No ticket sales are available for this period.</p>
                            @endforelse

                        </div>
                        <div class="mt-3 flex flex-wrap gap-3 text-xs text-gray-600">
                            @foreach ($statusColors as $status => $color)
                                <span><i class="mr-1 inline-block h-3 w-3 {{ $color }}"></i>{{ ucfirst($status) }}</span>
                            @endforeach
                        </div>
                    </section>
                </div>

                <details>
                    <summary class="cursor-pointer font-medium text-gray-800">Daily values and ticket type/status detail</summary>
                    <div class="mt-4 overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <caption class="sr-only">Daily sales, revenue, refunds, scans, and manual check-ins</caption>
                            <thead class="bg-gray-50 text-left"><tr><th class="px-3 py-2">Date</th><th class="px-3 py-2">Paid orders</th><th class="px-3 py-2">Revenue</th><th class="px-3 py-2">Refunds</th><th class="px-3 py-2">Scans</th><th class="px-3 py-2">Manual check-ins</th></tr></thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($daily as $point)
                                    <tr><th class="px-3 py-2 text-left font-normal">{{ $point['date'] }}</th><td class="px-3 py-2">{{ $point['paid_orders'] }}</td><td class="px-3 py-2">{{ number_format($point['gross_paid'], 2) }} {{ $currency }}</td><td class="px-3 py-2">{{ number_format($point['refunds'], 2) }} {{ $currency }}</td><td class="px-3 py-2">{{ $point['scans'] }}</td><td class="px-3 py-2">{{ $point['manual_check_ins'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-6 overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <caption class="sr-only">Ticket type order and quantity breakdown by order status</caption>
                            <thead class="bg-gray-50 text-left"><tr><th class="px-3 py-2">Ticket type</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Orders</th><th class="px-3 py-2">Quantity</th></tr></thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($data['ticket_types'] as $ticketType)
                                    <tr><th class="px-3 py-2 text-left font-normal">{{ $ticketType['type'] }}</th><td class="px-3 py-2">{{ $ticketType['status'] }}</td><td class="px-3 py-2">{{ $ticketType['orders'] }}</td><td class="px-3 py-2">{{ $ticketType['quantity'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            </section>
        @empty
            <div class="rounded-lg border border-gray-200 bg-white p-6 text-sm text-gray-600">No report data is available for the selected filters.</div>
        @endforelse

        <section class="space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-sm" aria-labelledby="report-orders">
            <div>
                <h2 id="report-orders" class="text-xl font-semibold text-gray-900">Order details</h2>
                <p class="text-sm text-gray-600">Filtered orders only. Buyer information is limited to users authorized for these events.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left">
                        <tr>
                            <th class="px-3 py-2">Order date</th>
                            <th class="px-3 py-2">Event</th>
                            <th class="px-3 py-2">Buyer</th>
                            <th class="px-3 py-2">Tickets</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($orders as $sale)
                            <tr>
                                <td class="whitespace-nowrap px-3 py-2">{{ $sale->created_at?->copy()->setTimezone($report['filters']['timezone'])->format('Y-m-d H:i') }}</td>
                                <td class="px-3 py-2">{{ $sale->event?->name }}</td>
                                <td class="px-3 py-2">{{ $sale->name }}<span class="block text-xs text-gray-500">{{ $sale->email }}</span></td>
                                <td class="px-3 py-2">{{ $sale->saleTickets->map(fn ($item) => ($item->ticket?->type ?: 'Ticket') . ' × ' . $item->quantity)->implode(', ') }}</td>
                                <td class="px-3 py-2">{{ ucfirst($sale->status) }}</td>
                                <td class="whitespace-nowrap px-3 py-2">{{ number_format((float) $sale->payment_amount, 2) }} {{ strtoupper($sale->event?->ticket_currency_code ?: 'unknown') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-3 py-6 text-center text-gray-500">No orders match the selected filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $orders->links() }}
        </section>
    </div>
</x-app-admin-layout>
