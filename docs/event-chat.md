# Event chat

## Delivery model

Event chat is separate from public event comments. Public comments retain their existing moderation workflow; chat is a signed-in, event-scoped conversation.

- Posting: signed-in users who can view the event.
- Moderation: messages are visible immediately.
- Reporting: any viewer can report a message once.
- Delete: the message author, event editor, or administrator can delete it.
- Attachments: text plus HTTP(S) image URLs, shown inline on web, iOS and Android.
  Chat does not upload files; users must provide an accessible image URL. Loading
  an external image contacts its host and may disclose the viewer's IP address.
- Delivery: polling every 15 seconds plus database notification records. Native push delivery requires provider credentials and remains a deployment follow-up.
- Existing event passwords: chat is unavailable to users who have not unlocked a password-protected event.

## Authorization

Chat operations require authentication and event view access:

- event owner;
- event role member;
- assigned ticket scanner;
- administrator;
- public event viewer on web.

The API denies password-protected event chat for users without event view access.

## API

- `GET /api/events/{event_id}/chat?since_id={id}`
- `POST /api/events/{event_id}/chat`
- `POST /api/events/{event_id}/chat/{message}/report`
- `DELETE /api/events/{event_id}/chat/{message}`

POST accepts `body` and/or an HTTP(S) `image_url`. Both empty values are rejected.

## Persistence

- `event_chat_messages`: event, author, text, image URL, soft deletion timestamp.
- `event_chat_reports`: message, reporter, optional reason, unique per reporter/message.

## Notification behavior

Posting creates database notifications for event role members, excluding the author. Native push providers are not implemented by the chat API and require APNs/FCM configuration before push can be enabled.

## Remaining validation

- Run the migration against MySQL/PostgreSQL-compatible production databases.
- Configure APNs and FCM credentials for native push.
- Verify image rendering on web, iOS, and Android devices, including inaccessible images.
- Verify password-protected event access and role changes.
- Add iOS/Android chat UI test fixtures for empty, populated, reported, deleted, and offline states.
