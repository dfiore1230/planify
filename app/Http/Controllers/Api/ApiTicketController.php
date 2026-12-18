<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Sale;
use App\Models\SaleTicketEntry;
use App\Models\Event;
use App\Models\EventRole;
use App\Utils\UrlUtils;
use Illuminate\Support\Str;
use Stripe\StripeClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use App\Notifications\TicketSaleNotification;
use App\Utils\NotificationUtils;
use Carbon\Carbon;
use App\Services\StripePaymentService;
use App\Services\Reporting\SaleRefundService;
use App\Services\OrganizationEntitlementService;
use Illuminate\Http\Exceptions\HttpResponseException;

class ApiTicketController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        
        // Get all events the user manages (owns or is a member of)
        $managedEventIds = Event::where('user_id', $user->id)
            ->pluck('id')
            ->toArray();
        
        // Also get events where user is a member of event roles
        $roleIds = $user->roles()->pluck('roles.id')->toArray();
        if (!empty($roleIds)) {
            $eventRoleIds = \App\Models\EventRole::whereIn('role_id', $roleIds)
                ->distinct()
                ->pluck('event_id')
                ->toArray();
            $managedEventIds = array_unique(array_merge($managedEventIds, $eventRoleIds));
        }
        
        // If user has no managed events, return empty result
        if (empty($managedEventIds)) {
            return response()->json([
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => 50,
                    'total' => 0,
                ],
            ], 200, [], JSON_PRETTY_PRINT);
        }

        // Build query for sales from managed events
        $query = Sale::with(['event', 'saleTickets.ticket', 'saleTickets.entries'])
            ->whereIn('event_id', $managedEventIds)
            ->where('is_deleted', false);
        
        // Optional: filter by event_id
        if ($request->filled('event_id')) {
            $eventId = $request->integer('event_id');
            if (in_array($eventId, $managedEventIds)) {
                $query->where('event_id', $eventId);
            } else {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
        }
        
        // Optional: filter by query (name or email)
        if ($request->filled('query')) {
            $searchTerm = $request->string('query')->trim()->value();
            $query->where(function ($q) use ($searchTerm) {
                $q->where('name', 'like', "%{$searchTerm}%")
                  ->orWhere('email', 'like', "%{$searchTerm}%")
                  ->orWhere('secret', 'like', "%{$searchTerm}%")
                  ->orWhereHas('saleTickets.entries', function ($e) use ($searchTerm) {
                      $e->where('secret', 'like', "%{$searchTerm}%");
                  })
                  ->orWhereHas('event', function ($qe) use ($searchTerm) {
                      $qe->where('name', 'like', "%{$searchTerm}%");
                  });
            });
        }

        $sales = $query->orderByDesc('created_at')->paginate(50);

        return response()->json([
            'data' => $sales->map(function ($sale) {
                // Ensure saleTickets are loaded
                if (!$sale->relationLoaded('saleTickets')) {
                    $sale->load(['saleTickets.entries']);
                }
                
                return [
                    'id' => $sale->id,
                    'status' => $sale->status,
                    'name' => $sale->name,
                    'email' => $sale->email,
                    'event_id' => $sale->event_id,
                    'event' => $sale->event ? $sale->event->toApiData() : null,
                    'tickets' => $sale->saleTickets ? $sale->saleTickets->map(function ($st) {
                        return [
                            'id' => $st->id,
                            'ticket_id' => $st->ticket_id,
                            'quantity' => $st->quantity,
                            'usage_status' => $st->getUsageStatusAttribute(),
                        ];
                    })->toArray() : [],
                ];
            })->values(),
            'meta' => [
                'current_page' => $sales->currentPage(),
                'last_page' => $sales->lastPage(),
                'per_page' => $sales->perPage(),
                'total' => $sales->total(),
            ],
        ], 200, [], JSON_PRETTY_PRINT);
    }

    public function update(Request $request, $sale_id, SaleRefundService $refundService)
    {
        $decoded = UrlUtils::decodeId($sale_id);
        $id = $decoded ?? $sale_id;

        $sale = Sale::findOrFail($id);
        $user = $request->user();
        
        // Check if user is authorized: either owns the sale or manages the event
        $isOwner = $sale->user_id === $user->id;
        $isEventManager = $user->canEditEvent($sale->event);
        
        if (!$isOwner && !$isEventManager) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'action' => ['nullable', 'string', 'in:mark_paid,mark_unpaid,refund,cancel,delete,mark_used,mark_unused'],
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'string', 'email', 'max:255'],
            'refund_amount' => ['required_if:action,refund', 'numeric', 'gt:0', 'decimal:0,3', 'max:9999999999.999'],
            'refunded_at' => ['required_if:action,refund', 'date'],
        ]);

        if (! empty($validated['name']) || ! empty($validated['email'])) {
            $sale->fill(array_filter([ 'name' => $validated['name'] ?? null, 'email' => $validated['email'] ?? null ]));
            $sale->save();
        }

        if (! empty($validated['action'])) {
            $action = $validated['action'];
            $previousStatus = $sale->status;
            $restockStatuses = ['cancelled', 'expired', 'deleted'];

            switch ($action) {
                case 'mark_paid':
                    Sale::where('id', $sale->id)->update(['status' => 'paid', 'transaction_reference' => 'Manual payment via API']);
                    $sale = Sale::findOrFail($id);
                    break;
                case 'mark_unpaid':
                    Sale::where('id', $sale->id)->update(['status' => 'unpaid']);
                    $sale = Sale::findOrFail($id);
                    break;
                case 'refund':
                    $refundService->recordManual(
                        $sale,
                        $user,
                        (string) $validated['refund_amount'],
                        (string) $validated['refunded_at']
                    );
                    $sale = Sale::findOrFail($id);
                    break;
                case 'cancel':
                    Sale::where('id', $sale->id)->update(['status' => 'cancelled']);
                    $sale = Sale::findOrFail($id);
                    break;
                case 'delete':
                    Sale::where('id', $sale->id)->update(['is_deleted' => true]);
                    $sale = Sale::findOrFail($id);
                    break;
                case 'mark_used':
                    $sale->load('saleTickets.entries');
                    $timestamp = now();
                    foreach ($sale->saleTickets as $saleTicket) {
                        foreach ($saleTicket->entries as $entry) {
                            if ($entry->scanned_at === null) {
                                $entry->scanned_at = $timestamp;
                                $entry->save();
                            }
                        }
                    }
                    break;
                case 'mark_unused':
                    $sale->load('saleTickets.entries');
                    foreach ($sale->saleTickets as $saleTicket) {
                        foreach ($saleTicket->entries as $entry) {
                            if ($entry->scanned_at !== null) {
                                $entry->scanned_at = null;
                                $entry->save();
                            }
                        }
                    }
                    break;
                default:
                    return response()->json(['error' => 'Unknown action'], 422);
            }

            // Return inventory to pool when moving into a restock status from a non-restock status.
            if (! in_array($previousStatus, $restockStatuses, true)
                && in_array($sale->status, $restockStatuses, true)) {
                $sale->loadMissing('saleTickets.ticket');
                foreach ($sale->saleTickets as $saleTicket) {
                    if ($saleTicket->ticket) {
                        $saleTicket->ticket->updateSold($sale->event_date, -$saleTicket->quantity);
                    }
                }
            }
        }

        // Reload fresh data with all relationships to return accurate state
        $sale = Sale::with(['event', 'saleTickets.ticket', 'saleTickets.entries'])
            ->findOrFail($id);

        return response()->json([
            'data' => [
                'id' => $sale->id,
                'status' => $sale->status,
                'name' => $sale->name,
                'email' => $sale->email,
                'event_id' => $sale->event_id,
                'event' => $sale->event ? $sale->event->toApiData() : null,
                'tickets' => $sale->saleTickets->map(function ($st) {
                    return [
                        'id' => $st->id,
                        'ticket_id' => $st->ticket_id,
                        'quantity' => $st->quantity,
                        'usage_status' => $st->usage_status ?? $st->getUsageStatusAttribute(),
                    ];
                })->all(),
            ],
        ], 200, [], JSON_PRETTY_PRINT);
    }

    public function scanByCode(Request $request)
    {
        $validated = $request->validate([
            'code' => ['required', 'string'],
            'event_id' => ['sometimes', 'required', 'string', 'max:255'],
        ]);

        $code = $validated['code'];

        Log::info('scan_by_code: attempt', ['user_id' => $request->user() ? $request->user()->id : null]);

        // 1) Try lookup by entry secret (web QR)
        $entry = SaleTicketEntry::with(['saleTicket.sale', 'saleTicket.ticket'])
            ->where('secret', $code)
            ->first();

        if ($entry && $entry->saleTicket && $entry->saleTicket->sale) {
            $sale = $entry->saleTicket->sale;
            Log::info('scan_by_code: entry_found', ['entry_id' => $entry->id, 'sale_id' => $sale->id]);
            $sale->loadMissing(['event', 'saleTickets.ticket', 'saleTickets.entries']);

            // Auth: must be able to manage event
            $user = $request->user();
            // If a user is present, ensure they can manage the event; otherwise allow anonymous scanning
            if ($user && ! $user->canScanEvent($sale->event)) {
                Log::info('scan_by_code: unauthorized_entry', ['sale_id' => $sale->id, 'user_id' => $user ? $user->id : null]);
                return response()->json(['error' => 'You are not authorized to scan this ticket'], 403);
            }

            if (isset($validated['event_id']) && $validated['event_id'] !== UrlUtils::encodeId($sale->event_id)) {
                return response()->json(['code' => 'wrong_event', 'error' => 'This ticket is for a different event'], 409);
            }

            // Date check: use event timezone
            $tz = $sale->event->getEventTimezone();
            // event_date is an occurrence's calendar date, not a UTC timestamp.
            $eventDateLocal = Carbon::parse($sale->event_date, $tz)->toDateString();
            $todayLocal = now($tz)->toDateString();
            if ($eventDateLocal !== $todayLocal) {
                Log::info('scan_by_code: date_mismatch', ['sale_id' => $sale->id ?? null, 'event_date_local' => $eventDateLocal, 'today_local' => $todayLocal]);
                return response()->json(['error' => 'This ticket is not valid for today'], 400);
            }

            // Status checks
            if ($sale->status === 'unpaid') {
                return response()->json(['error' => 'This ticket is not paid'], 400);
            } elseif ($sale->status === 'cancelled') {
                return response()->json(['error' => 'This ticket is cancelled'], 400);
            } elseif ($sale->status === 'refunded') {
                return response()->json(['error' => 'This ticket is refunded'], 400);
            }

            $scannedAt = now();
            $updated = SaleTicketEntry::whereKey($entry->id)
                ->whereNull('scanned_at')
                ->update(['scanned_at' => $scannedAt]);

            if (! $updated) {
                return response()->json(['code' => 'already_used', 'error' => 'This ticket has already been used'], 409);
            }
            $entry->scanned_at = $scannedAt;

            // Reload entries to reflect updated usage status
            $sale->load(['saleTickets.entries']);

            return response()->json([
                'data' => [
                    'sale_id' => $sale->id,
                    'entry_id' => $entry->id,
                    'scanned_at' => $entry->scanned_at->toIsoString(),
                    'sale' => [
                        'id' => $sale->id,
                        'status' => $sale->status,
                        'name' => $sale->name,
                        'email' => $sale->email,
                        'event_id' => $sale->event_id,
                        'event' => $sale->event ? $sale->event->toApiData() : null,
                        'tickets' => $sale->saleTickets->map(function ($st) {
                            return [
                                'id' => $st->id,
                                'ticket_id' => $st->ticket_id,
                                'quantity' => $st->quantity,
                                'usage_status' => $st->usage_status,
                            ];
                        })->values()->all(),
                    ],
                ],
            ], 201, [], JSON_PRETTY_PRINT);
        }

        $sale = Sale::with('event')
            ->where('secret', $code)
            ->where('is_deleted', false)
            ->first();

        if (! $sale) {
            Log::info('scan_by_code: not_found', ['user_id' => $request->user() ? $request->user()->id : null]);
            return response()->json(['error' => 'Ticket not found'], 404);
        }

        $user = $request->user();
        if ($user && ! $user->canScanEvent($sale->event)) {
            Log::info('scan_by_code: unauthorized_sale', ['sale_id' => $sale->id]);
            return response()->json(['error' => 'You are not authorized to scan this ticket'], 403);
        }

        if (isset($validated['event_id']) && $validated['event_id'] !== UrlUtils::encodeId($sale->event_id)) {
            return response()->json(['code' => 'wrong_event', 'error' => 'This ticket is for a different event'], 409);
        }

        return response()->json([
            'code' => 'individual_ticket_required',
            'error' => 'Scan an individual ticket QR code',
        ], 422);
    }

    public function scan(Request $request, $sale_id)
    {
        return response()->json([
            'code' => 'individual_ticket_required',
            'error' => 'Scan an individual ticket QR code',
        ], 410);
    }

    public function checkout(Request $request, $sale_id)
    {
        $decoded = UrlUtils::decodeId($sale_id);
        $id = $decoded ?? $sale_id;

        $sale = Sale::with(['saleTickets.ticket', 'event.user'])->findOrFail($id);

        $event = $sale->event;
        $user = $request->user();
        if (! $user || (! $user->canEditEvent($event) && ! $user->isAdmin())) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if (! app(OrganizationEntitlementService::class)->canCollectPayments($event)) {
            return response()->json([
                'error' => 'Payment collection is not enabled for this organization',
                'code' => 'payment_entitlement_required',
            ], 402);
        }

        $host = app(StripePaymentService::class)->accountForEvent($event);
        if (! $host) {
            return response()->json(['error' => 'The host has not completed Stripe account setup'], 422);
        }

        $lineItems = [];
        foreach ($sale->saleTickets as $saleTicket) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => $event->ticket_currency_code,
                    'product_data' => [
                        'name' => $saleTicket->ticket->type ?: 'Tickets',
                    ],
                    'unit_amount' => (int) round(((float) $saleTicket->ticket->price) * 100),
                ],
                'quantity' => $saleTicket->quantity,
            ];
        }

        $stripe = new StripeClient(config('services.stripe.key'));

        $data = [
            'sale_id' => UrlUtils::encodeId($sale->id),
            'subdomain' => $sale->subdomain ?? null,
            'date' => $sale->event_date,
        ];

        $options = [
            'line_items' => $lineItems,
            'mode' => 'payment',
            'customer_email' => $sale->email,
            'metadata' => [
                'customer_name' => $sale->name,
                'sale_id' => UrlUtils::encodeId($sale->id),
            ],
            'payment_intent_data' => [
                'metadata' => [
                    'sale_id' => UrlUtils::encodeId($sale->id),
                ],
            ],
            'success_url' => route('checkout.success', $data) . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('checkout.cancel', $data),
        ];

        $accountOptions = ['stripe_account' => $host->stripe_account_id];

        $session = $stripe->checkout->sessions->create($options, $accountOptions);

        return response()->json(['data' => ['url' => $session->url, 'id' => $session->id]], 201, [], JSON_PRETTY_PRINT);
    }

    public function createSale(Request $request, $event_id)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'event_date' => ['required', 'date_format:Y-m-d'],
            'tickets' => ['required', 'array'],
            'tickets.*' => ['integer', 'min:0'],
            'marketing_opt_in' => ['nullable', 'boolean'],
        ]);

        $event = Event::findOrFail(UrlUtils::decodeId($event_id));

        // If the event is password protected, require password match
        if ($event->hasPassword()) {
            $password = $request->input('password');
            if (! $password || ! $event->verifyPassword($password)) {
                return response()->json(['error' => 'Invalid event password'], 403);
            }
        }

        $sale = app(\App\Services\TicketInventory::class)->reserve(
            $event, $validated['tickets'], $validated['event_date'],
            function ($event, $quantities) use ($validated) {
                if (! app(OrganizationEntitlementService::class)->canReserveTickets($event, $quantities)) {
                    throw new HttpResponseException(response()->json([
                        'error' => 'Payment collection is not enabled for this organization',
                        'code' => 'payment_entitlement_required',
                    ], 402));
                }

                $sale = new Sale();
                $sale->name = $validated['name'];
                $sale->email = $validated['email'];
                $sale->event_id = $event->id;
                $sale->user_id = auth()->id() ?: null;
                $sale->secret = strtolower(Str::random(32));
                $sale->payment_method = $event->payment_method;
                $sale->event_date = $validated['event_date'];
                $sale->subdomain = $event->getGuestUrlData()['subdomain'];
                $sale->marketing_opt_in = (bool) ($validated['marketing_opt_in'] ?? false);
                $sale->save();

                foreach ($quantities as $ticketId => $quantity) {
                    $saleTicket = $sale->saleTickets()->create([
                        'sale_id' => $sale->id,
                        'ticket_id' => $ticketId,
                        'quantity' => $quantity,
                    ]);
                    $entries = [];
                    for ($seat = 1; $seat <= $quantity; $seat++) {
                        $entries[] = ['seat_number' => $seat, 'secret' => strtolower(Str::random(32))];
                    }
                    $saleTicket->entries()->createMany($entries);
                }

                $sale->payment_amount = $sale->calculateTotal();
                $sale->save();
                return $sale;
            }
        );
        if (! $sale) {
            return response()->json(['error' => 'Tickets not available'], 422);
        }

        // Dispatch notifications (similar to web flow)
        $sale->loadMissing(['saleTickets.ticket', 'event.roles.members', 'event.venue.members', 'event.creatorRole.members', 'event.user']);
        $event = $sale->event;
        $contextRole = $event->venue ?: $event->creatorRole;

        if ($sale->email) {
            Notification::route('mail', $sale->email)
                ->notify(new TicketSaleNotification($sale, 'purchaser', $contextRole));
        }

        $notifiedUserIds = collect();
        $organizerRoles = collect([$event->creatorRole, $event->venue])->filter();

        NotificationUtils::uniqueRoleMembersWithContext($organizerRoles)->each(function (array $recipient) use (&$notifiedUserIds, $sale) {
            $recipient['user']->notify(new TicketSaleNotification($sale, 'organizer', $recipient['role']));
            $notifiedUserIds->push($recipient['user']->id);
        });

        if ($event->user && $event->user->email && $event->user->is_subscribed !== false && ! $notifiedUserIds->contains($event->user->id)) {
            Notification::send($event->user, new TicketSaleNotification($sale, 'organizer', $contextRole));
        }

        return response()->json(['data' => ['id' => UrlUtils::encodeId($sale->id), 'status' => $sale->status, 'payment_method' => $sale->payment_method]], 201, [], JSON_PRETTY_PRINT);
    }

    /**
     * Reassign ticket to a new holder.
     */
    public function reassign(Request $request, $sale_id)
    {
        $decoded = UrlUtils::decodeId($sale_id);
        $id = $decoded ?? $sale_id;

        $sale = Sale::findOrFail($id);

        if ($sale->user_id !== $request->user()->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'new_holder_name' => 'required|string|max:255',
            'new_holder_email' => 'required|email|max:255',
        ]);

        $sale->update([
            'name' => $validated['new_holder_name'],
            'email' => $validated['new_holder_email'],
        ]);

        return response()->json([
            'message' => 'Ticket reassigned successfully',
            'data' => [
                'id' => $sale->id,
                'new_holder_name' => $sale->name,
                'new_holder_email' => $sale->email,
            ],
        ]);
    }

    /**
     * Add internal note to ticket.
     */
    public function addNote(Request $request, $sale_id)
    {
        $decoded = UrlUtils::decodeId($sale_id);
        $id = $decoded ?? $sale_id;

        $sale = Sale::findOrFail($id);

        if ($sale->user_id !== $request->user()->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'note' => 'required|string|max:1000',
        ]);

        // Get existing notes (assuming a 'notes' column or we'll use 'metadata' style field)
        // For simplicity, we'll store as JSON array
        $notes = $sale->notes ? json_decode($sale->notes, true) : [];
        
        $notes[] = [
            'note' => $validated['note'],
            'created_at' => now()->toIso8601String(),
            'created_by' => $request->user()->id,
        ];

        $sale->notes = json_encode($notes);
        $sale->save();

        return response()->json([
            'message' => 'Note added successfully',
            'data' => [
                'note' => $validated['note'],
                'created_at' => now()->toIso8601String(),
            ],
        ], 201);
    }
}
