<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventChatMessage;
use App\Models\EventChatReport;
use App\Utils\UrlUtils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use App\Notifications\EventChatMessageNotification;

class EventChatController extends Controller
{
    public function webIndex(Request $request, string $hash)
    {
        $eventId = UrlUtils::encodeId(UrlUtils::decodeId($hash));
        return $this->index($request, $eventId);
    }

    public function webStore(Request $request, string $hash)
    {
        $eventId = UrlUtils::encodeId(UrlUtils::decodeId($hash));
        return $this->store($request, $eventId);
    }

    public function webReport(Request $request, string $hash, EventChatMessage $message)
    {
        $eventId = UrlUtils::encodeId(UrlUtils::decodeId($hash));
        return $this->report($request, $eventId, $message);
    }

    public function webDestroy(Request $request, string $hash, EventChatMessage $message)
    {
        $eventId = UrlUtils::encodeId(UrlUtils::decodeId($hash));
        return $this->destroy($request, $eventId, $message);
    }

    public function index(Request $request, string $event_id)
    {
        $event = Event::with(['roles.members'])->findOrFail(UrlUtils::decodeId($event_id));
        $user = $request->user();
        abort_unless($user && $this->canView($user, $event), 403);

        $sinceId = max(0, (int) $request->integer('since_id'));
        $messages = EventChatMessage::with(['author:id,name'])
            ->where('event_id', $event->id)
            ->whereNull('deleted_at')
            ->when($sinceId > 0, fn ($query) => $query->where('id', '>', $sinceId))
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->map(fn (EventChatMessage $message) => [
                'id' => $message->id,
                'event_id' => UrlUtils::encodeId($event->id),
                'body' => $message->body,
                'image_url' => $message->image_url,
                'created_at' => $message->created_at?->toIso8601String(),
                'author' => [
                    'id' => UrlUtils::encodeId($message->author_user_id),
                    'name' => $message->author?->name,
                ],
                'can_delete' => $this->canDelete($user, $event, $message),
            ]);

        return response()->json([
            'data' => $messages,
            'meta' => [
                'event_id' => UrlUtils::encodeId($event->id),
                'latest_id' => $messages->isEmpty() ? $sinceId : $messages->last()['id'],
                'poll_after_seconds' => 15,
            ],
        ]);
    }

    public function store(Request $request, string $event_id)
    {
        $event = Event::with(['roles.members'])->findOrFail(UrlUtils::decodeId($event_id));
        $user = $request->user();
        abort_unless($user && $this->canView($user, $event), 403);

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:2000'],
            'image_url' => ['nullable', 'url:http,https', 'max:2000'],
        ]);

        $body = trim((string) ($validated['body'] ?? ''));
        $imageUrl = trim((string) ($validated['image_url'] ?? ''));
        abort_if($body === '' && $imageUrl === '', 422, 'A message or image is required.');

        $message = EventChatMessage::create([
            'event_id' => $event->id,
            'author_user_id' => $user->id,
            'body' => $body !== '' ? $body : null,
            'image_url' => $imageUrl !== '' ? $imageUrl : null,
        ]);

        $recipients = $event->roles
            ->flatMap(fn ($role) => $role->members)
            ->filter(fn ($recipient) => $recipient->id !== $user->id)
            ->unique('id');
        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new EventChatMessageNotification($message, $event));
        }

        return response()->json([
            'data' => [
                'id' => $message->id,
                'event_id' => UrlUtils::encodeId($event->id),
                'body' => $message->body,
                'image_url' => $message->image_url,
                'created_at' => $message->created_at?->toIso8601String(),
                'author' => [
                    'id' => UrlUtils::encodeId($user->id),
                    'name' => $user->name,
                ],
                'can_delete' => true,
            ],
        ], 201);
    }

    public function report(Request $request, string $event_id, EventChatMessage $message)
    {
        $event = Event::with(['roles.members'])->findOrFail(UrlUtils::decodeId($event_id));
        $user = $request->user();
        abort_unless($user && $this->canView($user, $event), 403);
        abort_unless($message->event_id === $event->id && $message->deleted_at === null, 404);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        EventChatReport::firstOrCreate(
            [
                'message_id' => $message->id,
                'reporter_user_id' => $user->id,
            ],
            ['reason' => trim((string) ($validated['reason'] ?? '')) ?: null]
        );

        return response()->json(['meta' => ['message' => 'Message reported']]);
    }

    public function destroy(Request $request, string $event_id, EventChatMessage $message)
    {
        $event = Event::with(['roles.members'])->findOrFail(UrlUtils::decodeId($event_id));
        $user = $request->user();
        abort_unless($user && $this->canView($user, $event), 403);
        abort_unless($message->event_id === $event->id, 404);
        abort_unless($this->canDelete($user, $event, $message), 403);

        $message->deleted_at = now();
        $message->save();

        return response()->json(['meta' => ['message' => 'Message deleted']]);
    }

    private function canView($user, Event $event): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->canEditEvent($event)) {
            return true;
        }

        if ($event->scanners()->whereKey($user->id)->exists()) {
            return true;
        }

        return ! $event->hasPassword();
    }

    private function canDelete($user, Event $event, EventChatMessage $message): bool
    {
        return $message->author_user_id === $user->id
            || $user->canEditEvent($event)
            || $user->isAdmin();
    }
}
