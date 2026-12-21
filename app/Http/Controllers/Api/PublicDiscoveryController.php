<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Utils\UrlUtils;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicDiscoveryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(config('event_discovery.publishing_enabled'), 404);

        $events = Event::query()
            ->with(['roles', 'creatorRole'])
            ->where('discovery_enabled', true)
            ->whereNull('event_password_hash')
            ->where(fn ($query) => $query->whereNull('event_password')->orWhere('event_password', ''))
            ->whereNotNull('starts_at')
            ->where(function ($query) {
                $query->where(fn ($oneOff) => $oneOff->whereNull('days_of_week')->where('starts_at', '>=', now()))
                    ->orWhere(fn ($recurring) => $recurring->whereNotNull('days_of_week')->where('days_of_week', '!=', '0000000')->where('days_of_week', '!=', ''));
            })
            ->whereHas('creatorRole', fn ($query) => $query
                ->where('is_deleted', false)
                ->where('is_unlisted', false))
            ->whereHas('roles', fn ($query) => $query
                ->where('event_role.is_accepted', true)
                ->where('roles.is_deleted', false)
                ->where('roles.is_unlisted', false))
            ->whereDoesntHave('roles', fn ($query) => $query
                ->where(fn ($roles) => $roles->where('roles.is_deleted', true)->orWhere('roles.is_unlisted', true)))
            ->orderBy('id')
            ->paginate(100);

        return response()->json([
            'data' => $events->getCollection()->map(function (Event $event) {
                $start = $this->nextStart($event);
                if (! $start) {
                    return null;
                }
                $venue = $event->venue;

                return [
                    'id' => UrlUtils::encodeId($event->id),
                    'name' => $event->name,
                    'starts_at' => $start->copy()->utc()->toIso8601String(),
                    'timezone' => $event->timezone,
                    'url' => $event->getGuestUrl(false, $event->days_of_week ? $start->format('Y-m-d') : null, false, true),
                    'city' => $venue?->city,
                    'state' => $venue?->state,
                    'country_code' => $venue?->country_code,
                    'latitude' => is_numeric($venue?->geo_lat) ? (float) $venue->geo_lat : null,
                    'longitude' => is_numeric($venue?->geo_lon) ? (float) $venue->geo_lon : null,
                ];
            })->filter()->values(),
            'meta' => [
                'page' => $events->currentPage(),
                'last_page' => $events->lastPage(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    private function nextStart(Event $event): ?Carbon
    {
        $start = $event->getStartDateTime(null, true);
        if (! $start || ! $event->days_of_week) {
            return $start;
        }

        if (! preg_match('/^[01]{7}$/', $event->days_of_week)) {
            return null;
        }

        $now = now($event->getEventTimezone());
        $date = $start->copy()->startOfDay()->max($now->copy()->startOfDay());
        for ($i = 0; $i <= 7; $i++, $date->addDay()) {
            if ($event->days_of_week[$date->dayOfWeek] !== '1') {
                continue;
            }
            $occurrence = $event->getStartDateTime($date->format('Y-m-d'), true);
            if ($occurrence && $occurrence->greaterThanOrEqualTo($start) && $occurrence->greaterThan($now)) {
                return $occurrence;
            }
        }

        return null;
    }
}
