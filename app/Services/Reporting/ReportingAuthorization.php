<?php

namespace App\Services\Reporting;

use App\Models\Event;
use App\Models\EventRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class ReportingAuthorization
{
    public function authorizedEvents(User $user): Collection
    {
        if ($user->isAdmin() || $user->hasPermission('orders.view')) {
            return Event::query()->orderBy('name')->get();
        }

        $roleIds = $user->roles()
            ->wherePivot('level', '!=', 'follower')
            ->pluck('roles.id');
        $eventIds = Event::query()->where('user_id', $user->id)->pluck('id');

        if ($roleIds->isNotEmpty()) {
            $eventIds = $eventIds->merge(
                EventRole::query()->whereIn('role_id', $roleIds)->pluck('event_id')
            );
        }

        return Event::query()
            ->whereIn('id', $eventIds->unique())
            ->orderBy('name')
            ->get();
    }

    public function canViewReports(User $user): bool
    {
        if ($user->isAdmin() || $user->hasPermission('orders.view')) {
            return true;
        }

        if (Event::query()->where('user_id', $user->id)->exists()) {
            return true;
        }

        $roleIds = $user->roles()
            ->wherePivot('level', '!=', 'follower')
            ->pluck('roles.id');

        return $roleIds->isNotEmpty()
            && EventRole::query()->whereIn('role_id', $roleIds)->exists();
    }
}
