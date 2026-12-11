<?php

namespace App\Services;

use App\Models\Event;
use App\Models\User;
use Stripe\Account;
use Stripe\Exception\ApiErrorException;
use Stripe\Stripe;

class StripePaymentService
{
    public function __construct()
    {
        Stripe::setApiKey(config('services.stripe.key'));
    }

    public function isReady(User $user): bool
    {
        if (! $user->stripe_account_id || ! $user->stripe_completed_at) {
            return false;
        }

        if ($user->stripe_charges_enabled !== null && ! (bool) $user->stripe_charges_enabled) {
            return false;
        }
        if ($user->stripe_payouts_enabled !== null && ! (bool) $user->stripe_payouts_enabled) {
            return false;
        }

        return true;
    }

    public function accountForEvent(Event $event): ?User
    {
        $host = $event->user;
        return $host && $this->isReady($host) ? $host : null;
    }

    public function refreshAccount(User $user): bool
    {
        if (! $user->stripe_account_id) {
            return false;
        }

        try {
            $account = Account::retrieve($user->stripe_account_id);
        } catch (ApiErrorException) {
            return false;
        }

        $chargesEnabled = (bool) ($account->charges_enabled ?? false);
        $payoutsEnabled = (bool) ($account->payouts_enabled ?? false);
        $user->stripe_charges_enabled = $chargesEnabled;
        $user->stripe_payouts_enabled = $payoutsEnabled;
        $user->stripe_completed_at = $chargesEnabled ? ($user->stripe_completed_at ?: now()) : null;
        $user->saveQuietly();

        return $chargesEnabled && $payoutsEnabled;
    }
}
