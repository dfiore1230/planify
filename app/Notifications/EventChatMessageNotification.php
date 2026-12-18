<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\EventChatMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class EventChatMessageNotification extends Notification
{
    use Queueable;

    public function __construct(
        public EventChatMessage $message,
        public Event $event
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'event_chat_message',
            'event_id' => $this->event->id,
            'message_id' => $this->message->id,
            'body' => $this->message->body,
            'image_url' => $this->message->image_url,
        ];
    }
}
