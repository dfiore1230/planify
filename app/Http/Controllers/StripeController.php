<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Stripe\Stripe;
use Stripe\Account;
use Stripe\AccountLink;
use App\Models\Sale;
use App\Utils\UrlUtils;
use App\Services\Reporting\SaleRefundService;
use App\Models\OrganizationSubscription;
use App\Models\OrganizationEntitlement;
use App\Models\BillingWebhookReceipt;
use App\Services\OrganizationEntitlementService;
use App\Models\Role;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class StripeController extends Controller
{
    public function __construct()
    {
        Stripe::setApiKey(config('services.stripe.key'));
    }

    public function link()
    {
        $user = auth()->user();
        $accountId = $user->stripe_account_id;
        $redirectRoute = $user->isAdmin() ? route('settings.integrations') : route('profile.edit');

        if (! $accountId) {
            $account = Account::create();
            $user->stripe_account_id = $account->id;
            $user->save();

            $accountId = $account->id;
        }

        $link = AccountLink::create([
            'account' => $accountId,
            'return_url' => route('stripe.complete'),
            'refresh_url' => $redirectRoute,
            'type' => 'account_onboarding',
        ]);

        return redirect($link->url);
    }

    public function unlink()
    {
        $user = auth()->user();
        $user->stripe_account_id = null;
        $user->stripe_completed_at = null;
        $user->save();

        $route = $user->isAdmin() ? 'settings.integrations' : 'profile.edit';

        return redirect()->route($route)->with('success', __('messages.stripe_unlinked'));
    }

    public function complete()
    {
        $user = auth()->user();
        $route = $user->isAdmin() ? 'settings.integrations' : 'profile.edit';

        if ($user->stripe_account_id) {
            $account = Account::retrieve($user->stripe_account_id);

            if ($account->charges_enabled) {
                $user->stripe_company_name = $account->business_profile->name;
                $user->stripe_completed_at = now();
                $user->stripe_charges_enabled = (bool) $account->charges_enabled;
                $user->stripe_payouts_enabled = (bool) ($account->payouts_enabled ?? false);
                $user->save();

                return redirect()->route($route)->with('success', __('messages.stripe_connected'));
            }
        }

        return redirect()->route($route)->with('error', __('messages.failed_to_connect_stripe'));
    }

    public function webhook(Request $request, SaleRefundService $refundService)
    {
        $endpoint_secret = config('services.stripe.webhook_secret');
        $payload = $request->getContent();
        $sig_header = $request->header('stripe-signature');

        try {
            $event = \Stripe\Webhook::constructEvent(
                $payload, $sig_header, $endpoint_secret
            );
        } catch(\UnexpectedValueException $e) {
            return response()->json(['error' => 'Invalid payload'], 400);
        } catch(\Stripe\Exception\SignatureVerificationException $e) {
            return response()->json(['error' => 'Invalid signature'], 400);
        }

        $providerEventId = (string) ($event->id ?? '');
        if (in_array($event->type, [
            'customer.subscription.created',
            'customer.subscription.updated',
            'customer.subscription.deleted',
            'invoice.paid',
            'invoice.payment_failed',
        ], true)) {
            if ($providerEventId === '') {
                return response()->json(['error' => 'Missing event ID'], 400);
            }

            $processed = DB::transaction(function () use ($event, $providerEventId) {
                $receipt = BillingWebhookReceipt::firstOrCreate(
                    ['provider' => 'stripe', 'provider_event_id' => $providerEventId],
                    ['processed_at' => now()]
                );
                if (! $receipt->wasRecentlyCreated) {
                    return false;
                }

                $this->processBillingEvent($event);

                return true;
            });

            return response()->json(['status' => $processed ? 'success' : 'already_processed']);
        }

        if ($providerEventId !== '') {
            $receipt = BillingWebhookReceipt::firstOrCreate(
                ['provider' => 'stripe', 'provider_event_id' => $providerEventId],
                ['processed_at' => now()]
            );
            if (! $receipt->wasRecentlyCreated) {
                return response()->json(['status' => 'already_processed']);
            }
        }

        switch ($event->type) {
            case 'account.updated':
                $account = $event->data->object;
                $user = $account->id
                    ? \App\Models\User::where('stripe_account_id', $account->id)->first()
                    : null;
                if ($user) {
                    $user->stripe_charges_enabled = (bool) ($account->charges_enabled ?? false);
                    $user->stripe_payouts_enabled = (bool) ($account->payouts_enabled ?? false);
                    $user->stripe_completed_at = $account->charges_enabled ? ($user->stripe_completed_at ?: now()) : null;
                    $user->saveQuietly();
                }
                break;

            case 'checkout.session.completed':
                $session = $event->data->object;
                $saleId = $session->metadata->sale_id ?? null;
                $sale = $saleId ? Sale::find(UrlUtils::decodeId($saleId)) : null;
                if ($sale && $session->payment_status === 'paid') {
                    $sale->status = 'paid';
                    $sale->transaction_reference = $session->payment_intent ?: $sale->transaction_reference;
                    $sale->payment_amount = ((int) ($session->amount_total ?? 0)) / 100;
                    $sale->save();
                }
                break;

            case 'payment_intent.succeeded':
                $paymentIntent = $event->data->object;
                $sale = Sale::where('payment_method', 'stripe')
                    ->where(function ($query) use ($paymentIntent) {
                        $query->where('transaction_reference', $paymentIntent->id)
                            ->orWhere(function ($query) use ($paymentIntent) {
                                $saleId = $paymentIntent->metadata->sale_id ?? null;
                                if ($saleId) {
                                    $query->where('id', UrlUtils::decodeId($saleId));
                                } else {
                                    $query->whereRaw('1 = 0');
                                }
                            });
                    })
                    ->first();
                if ($sale) {
                    $sale->payment_amount = ((int) ($paymentIntent->amount_received ?? $paymentIntent->amount ?? 0)) / 100;
                    $sale->status = 'paid';
                    $sale->transaction_reference = $paymentIntent->id;
                    $sale->save();
                }
                break;

            case 'payment_intent.payment_failed':
                $paymentIntent = $event->data->object;
                $sale = $this->findSaleForStripeObject($paymentIntent);
                if ($sale && in_array($sale->status, ['pending', 'unpaid'], true)) {
                    $sale->status = 'unpaid';
                    $sale->save();
                }
                break;

            case 'charge.refunded':
                $charge = $event->data->object;
                $sale = $this->findSaleForStripeObject($charge);
                if ($sale && ! empty($charge->refunds->data)) {
                    foreach ($charge->refunds->data as $stripeRefund) {
                        if (empty($stripeRefund->id) || ! isset($stripeRefund->amount, $stripeRefund->currency, $stripeRefund->created)) {
                            \Log::warning('Stripe refund webhook contained an incomplete refund record', [
                                'sale_id' => $sale->id,
                                'charge_id' => $charge->id ?? null,
                            ]);
                            continue;
                        }

                        $refundService->recordStripe(
                            $sale,
                            (string) $stripeRefund->id,
                            $refundService->formatStripeMinorAmount((int) $stripeRefund->amount),
                            (string) $stripeRefund->currency,
                            Carbon::createFromTimestamp((int) $stripeRefund->created, 'UTC')->toDateTimeString()
                        );
                    }
                }
                break;
            /*
            case 'payment_method.attached':
                $paymentMethod = $event->data->object;
                // handlePaymentMethodAttached($paymentMethod);
                break;
            */
            default:
                \Log::warning('Received unknown event type: ' . $event->type);
        }

        return response()->json(['status' => 'success']);
    }

    private function processBillingEvent(\Stripe\Event $event): void
    {
        switch ($event->type) {
            case 'customer.subscription.created':
            case 'customer.subscription.updated':
                $this->syncOrganizationSubscription($event->data->object);
                break;

            case 'customer.subscription.deleted':
                $subscription = $event->data->object;
                $organizationSubscription = OrganizationSubscription::where('provider', 'stripe')
                    ->where('provider_subscription_id', $subscription->id)
                    ->first();
                if ($organizationSubscription) {
                    $organizationSubscription->status = 'expired';
                    $organizationSubscription->grace_ends_at = null;
                    $organizationSubscription->canceled_at = now();
                    $organizationSubscription->save();
                    if ($organizationSubscription->role) {
                        app(OrganizationEntitlementService::class)
                            ->revoke($organizationSubscription->role, OrganizationEntitlementService::EVENT_MANAGEMENT);
                        app(OrganizationEntitlementService::class)
                            ->revoke($organizationSubscription->role, OrganizationEntitlementService::PAYMENT_COLLECTION);
                        app(OrganizationEntitlementService::class)
                            ->revoke($organizationSubscription->role, OrganizationEntitlementService::PLUGINS);
                    }
                }
                break;

            case 'invoice.paid':
            case 'invoice.payment_failed':
                $this->syncOrganizationSubscriptionFromInvoice($event->data->object);
                break;
        }
    }

    private function syncOrganizationSubscription($subscription): void
    {
        $roleId = $subscription->metadata->role_id ?? null;
        $role = null;
        if ($roleId) {
            $role = Role::find((int) $roleId);
            if (! $role) {
                try {
                    $role = Role::find(UrlUtils::decodeId((string) $roleId));
                } catch (\Throwable) {
                    $role = null;
                }
            }
        }
        if (! $role && ! empty($subscription->customer)) {
            $existing = OrganizationSubscription::where('provider', 'stripe')
                ->where('provider_customer_id', (string) $subscription->customer)
                ->first();
            $role = $existing?->role;
        }
        if (! $role) {
            return;
        }

        $stripeStatus = (string) ($subscription->status ?? 'active');
        $status = match ($stripeStatus) {
            'trialing' => 'trialing',
            'past_due', 'unpaid', 'incomplete' => 'past_due',
            'canceled', 'cancelled' => 'canceled',
            default => 'active',
        };
        $periodEnd = ! empty($subscription->current_period_end)
            ? Carbon::createFromTimestamp((int) $subscription->current_period_end)
            : null;
        $existing = OrganizationSubscription::where('provider', 'stripe')
            ->where('provider_subscription_id', (string) $subscription->id)
            ->first();
        $graceEndsAt = $status === 'past_due'
            ? $this->graceEndForPastDue($existing)
            : ($status === 'canceled' ? $periodEnd : null);

        OrganizationSubscription::updateOrCreate(
            [
                'provider' => 'stripe',
                'provider_subscription_id' => (string) $subscription->id,
            ],
            [
                'role_id' => $role->id,
                'provider_customer_id' => (string) $subscription->customer,
                'status' => $status,
                'plan_key' => 'management',
                'billing_term' => 'year',
                'current_period_end' => $periodEnd,
                'grace_ends_at' => $graceEndsAt,
                'canceled_at' => $status === 'canceled' ? now() : null,
                'metadata' => ['stripe_status' => $stripeStatus],
            ]
        );

        $entitlementService = app(OrganizationEntitlementService::class);
        if (in_array($status, ['trialing', 'active', 'past_due', 'canceled'], true)) {
            $entitlementExpiresAt = match ($status) {
                'past_due' => $graceEndsAt,
                'canceled' => $graceEndsAt,
                default => $periodEnd,
            };
            $this->grantStripeEntitlements($role, $entitlementExpiresAt);
        } else {
            foreach ([
                OrganizationEntitlementService::EVENT_MANAGEMENT,
                OrganizationEntitlementService::PAYMENT_COLLECTION,
                OrganizationEntitlementService::PLUGINS,
            ] as $feature) {
                $entitlementService->revoke($role, $feature);
            }
        }
    }

    private function syncOrganizationSubscriptionFromInvoice($invoice): void
    {
        $subscriptionId = $invoice->subscription ?? null;
        if (! $subscriptionId) {
            return;
        }
        $subscription = OrganizationSubscription::where('provider', 'stripe')
            ->where('provider_subscription_id', (string) $subscriptionId)
            ->first();
        if (! $subscription || ! $subscription->role) {
            return;
        }

        if (($invoice->status ?? null) === 'paid') {
            $subscription->status = 'active';
            $subscription->grace_ends_at = null;
            if ($subscription->current_period_end && $subscription->current_period_end->isFuture()) {
                $this->grantStripeEntitlements($subscription->role, $subscription->current_period_end);
            }
        } else {
            $graceEndsAt = $this->graceEndForPastDue($subscription);
            $subscription->status = 'past_due';
            $subscription->grace_ends_at = $graceEndsAt;
            $this->grantStripeEntitlements($subscription->role, $graceEndsAt);
        }
        $subscription->save();
    }

    private function graceEndForPastDue(?OrganizationSubscription $subscription): Carbon
    {
        if ($subscription && $subscription->status === 'past_due' && $subscription->grace_ends_at) {
            return $subscription->grace_ends_at;
        }

        return now()->addDays(14);
    }

    private function grantStripeEntitlements(Role $role, ?\Carbon\CarbonInterface $expiresAt): void
    {
        $entitlementService = app(OrganizationEntitlementService::class);
        foreach ([
            OrganizationEntitlementService::EVENT_MANAGEMENT,
            OrganizationEntitlementService::PAYMENT_COLLECTION,
            OrganizationEntitlementService::PLUGINS,
        ] as $feature) {
            $entitlementService->grant($role, $feature, 'stripe', $expiresAt);
        }
    }

    private function findSaleForStripeObject($object): ?Sale
    {
        $saleId = $object->metadata->sale_id ?? null;
        if ($saleId) {
            $sale = Sale::find(UrlUtils::decodeId($saleId));
            if ($sale) {
                return $sale;
            }
        }

        $paymentIntentId = $object->payment_intent ?? null;
        if ($paymentIntentId) {
            return Sale::where('transaction_reference', $paymentIntentId)->first();
        }

        return null;
    }

}
