<?php

namespace App\Services;

use App\Models\Event;
use App\Models\OrganizationEntitlement;
use App\Models\OrganizationSubscription;
use App\Models\Role;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class OrganizationEntitlementService
{
    public const EVENT_MANAGEMENT = 'event_management';
    public const PAYMENT_COLLECTION = 'payment_collection';
    public const PLUGINS = 'plugins';

    public function pluginInventory(): array
    {
        return config('plugin-entitlements.plugins', []);
    }

    public function canUsePlugin(Role $role, string $pluginKey): bool
    {
        if (! config('app.hosted') || ! config('plugin-entitlements.enforce', false)) {
            return true;
        }

        if (! array_key_exists($pluginKey, $this->pluginInventory())) {
            return false;
        }

        $plugin = $this->pluginInventory()[$pluginKey];
        if (($plugin['paid'] ?? null) === false) {
            return true;
        }

        return $this->hasFeature($role, self::PLUGINS);
    }

    public function canReserveTickets(Event $event, array $quantities): bool
    {
        if ($event->payment_method === 'cash') {
            return true;
        }

        $event->loadMissing('tickets');
        foreach ($quantities as $ticketId => $quantity) {
            $ticket = $event->tickets->firstWhere('id', $ticketId);
            if ($quantity > 0 && $ticket && (float) $ticket->price > 0) {
                return $this->canCollectPayments($event);
            }
        }

        return true;
    }

    public function canCollectPayments(Event $event): bool
    {
        if (! config('app.hosted')) {
            return true;
        }

        if (! config('licensing.enforce_event_payment', false)) {
            return true;
        }

        $event->loadMissing(['creatorRole', 'roles', 'venue']);
        $role = $event->creatorRole
            ?: $event->venue
            ?: $event->roles->first();

        if (! $role instanceof Role) {
            $role = $event->user?->roles()->first();
        }

        return $role ? $this->hasFeature($role, self::PAYMENT_COLLECTION) : false;
    }

    public function hasFeature(Role $role, string $featureKey): bool
    {
        if (! config('app.hosted')) {
            return true;
        }

        if (in_array($featureKey, [self::EVENT_MANAGEMENT, self::PAYMENT_COLLECTION, self::PLUGINS], true)
            && DB::table('issued_organization_licenses')
                ->where('role_id', $role->id)
                ->whereNull('removed_at')
                ->where(function ($query) {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', now()->utc());
                })->exists()) {
            return true;
        }

        $entitlement = $role->entitlements()
            ->where('feature_key', $featureKey)
            ->where('status', 'active')
            ->first();

        if (! $entitlement) {
            return false;
        }

        if ($entitlement->expires_at && now()->greaterThan($entitlement->expires_at)) {
            return false;
        }

        $subscription = $role->subscriptions()
            ->whereIn('status', ['trialing', 'active', 'past_due', 'canceled'])
            ->latest('id')
            ->first();

        if (! $subscription) {
            return false;
        }

        if ($subscription->status === 'past_due') {
            return $subscription->grace_ends_at
                ? now()->lessThanOrEqualTo($subscription->grace_ends_at)
                : false;
        }

        if ($subscription->status === 'canceled') {
            return $subscription->grace_ends_at
                ? now()->lessThanOrEqualTo($subscription->grace_ends_at)
                : ($subscription->current_period_end
                    ? now()->lessThanOrEqualTo($subscription->current_period_end)
                    : false);
        }

        return true;
    }

    public function grant(
        Role $role,
        string $featureKey,
        string $source,
        ?CarbonInterface $expiresAt = null,
        ?array $metadata = null
    ): OrganizationEntitlement {
        return OrganizationEntitlement::updateOrCreate(
            [
                'role_id' => $role->id,
                'feature_key' => $featureKey,
            ],
            [
                'source' => $source,
                'status' => 'active',
                'expires_at' => $expiresAt,
                'metadata' => $metadata,
            ]
        );
    }

    public function revoke(Role $role, string $featureKey): void
    {
        OrganizationEntitlement::where('role_id', $role->id)
            ->where('feature_key', $featureKey)
            ->update([
                'status' => 'revoked',
            ]);
    }

    public function convertExistingHostedOrganizationsToFree(): int
    {
        if (! config('app.hosted')) {
            return 0;
        }

        $roles = Role::where('plan_type', '!=', 'free')
            ->orWhereNotNull('plan_expires')
            ->get();

        foreach ($roles as $role) {
            $role->plan_type = 'free';
            $role->plan_expires = null;
            $role->saveQuietly();

            OrganizationEntitlement::where('role_id', $role->id)->update(['status' => 'revoked']);
            OrganizationSubscription::where('role_id', $role->id)
                ->whereIn('status', ['trialing', 'active', 'past_due'])
                ->update([
                    'status' => 'expired',
                    'grace_ends_at' => null,
                ]);
        }

        return $roles->count();
    }
}
