<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Stripe\Stripe;
use Stripe\Account;
use Stripe\AccountLink;
use App\Models\Sale;
use App\Utils\UrlUtils;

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

    public function webhook(Request $request)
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
                if ($sale) {
                    $sale->status = 'refunded';
                    $sale->save();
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
