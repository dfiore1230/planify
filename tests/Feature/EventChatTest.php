<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventChatMessage;
use App\Models\User;
use App\Utils\UrlUtils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

class EventChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_reporting_and_deleting_work_when_database_returns_string_ids(): void
    {
        $author = User::factory()->create(['api_key' => Str::random(40)]);
        $event = Event::factory()->create(['event_password_hash' => null]);
        $otherEvent = Event::factory()->create(['event_password_hash' => null]);
        $message = EventChatMessage::create([
            'event_id' => $event->id,
            'author_user_id' => $author->id,
            'body' => 'Message',
        ]);
        $url = '/api/events/'.UrlUtils::encodeId($event->id)."/chat/{$message->id}";
        $pdo = DB::connection()->getPdo();
        $original = $pdo->getAttribute(PDO::ATTR_STRINGIFY_FETCHES);

        try {
            $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
            $otherUrl = '/api/events/'.UrlUtils::encodeId($otherEvent->id)."/chat/{$message->id}/report";
            $this->withHeaders(['X-API-Key' => $author->api_key])
                ->postJson($otherUrl, ['reason' => 'Test'])
                ->assertNotFound();
            $this->withHeaders(['X-API-Key' => $author->api_key])
                ->postJson("{$url}/report", ['reason' => 'Test'])
                ->assertOk();
            $this->assertDatabaseHas('event_chat_reports', [
                'message_id' => $message->id,
                'reporter_user_id' => $author->id,
            ]);
            $this->deleteJson($url)->assertOk();
            $this->assertNotNull($message->fresh()->deleted_at);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, $original);
        }
    }

    public function test_viewer_can_post_report_and_author_can_delete(): void
    {
        $owner = User::factory()->create(['api_key' => Str::random(40)]);
        $viewer = User::factory()->create(['api_key' => Str::random(40)]);
        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'event_password_hash' => null,
        ]);
        $hash = UrlUtils::encodeId($event->id);

        $post = $this->actingAs($viewer)->postJson("/api/events/{$hash}/chat", [
            'body' => 'Welcome everyone',
        ]);
        $post->assertStatus(401);
        $post->assertJson(['error' => 'API key is required']);

        $post = $this->actingAs($viewer)
            ->withHeaders(['X-API-Key' => $viewer->api_key])
            ->postJson("/api/events/{$hash}/chat", [
                'body' => 'Welcome everyone',
            ]);
        $post->assertCreated();

        $messageId = $post->json('data.id');
        $this->assertDatabaseHas('event_chat_messages', [
            'id' => $messageId,
            'event_id' => $event->id,
            'author_user_id' => $viewer->id,
        ]);

        $this->withHeaders(['X-API-Key' => $owner->api_key])
            ->postJson("/api/events/{$hash}/chat/{$messageId}/report", ['reason' => 'Test'])
            ->assertOk();

        $this->withHeaders(['X-API-Key' => $viewer->api_key])
            ->deleteJson("/api/events/{$hash}/chat/{$messageId}")
            ->assertOk();

        $this->assertNotNull(EventChatMessage::find($messageId)->deleted_at);
    }

    public function test_password_protected_event_requires_view_access(): void
    {
        $owner = User::factory()->create(['api_key' => Str::random(40)]);
        $viewer = User::factory()->create(['api_key' => Str::random(40)]);
        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'event_password_hash' => bcrypt('secret'),
        ]);
        $hash = UrlUtils::encodeId($event->id);

        $this->withHeaders(['X-API-Key' => $viewer->api_key])
            ->getJson("/api/events/{$hash}/chat")
            ->assertForbidden();
    }

    public function test_image_urls_require_http_or_https_and_are_returned_to_viewers(): void
    {
        $viewer = User::factory()->create(['api_key' => Str::random(40)]);
        $event = Event::factory()->create(['event_password_hash' => null]);
        $url = '/api/events/'.UrlUtils::encodeId($event->id).'/chat';
        $this->withHeaders(['X-API-Key' => $viewer->api_key])
            ->postJson($url, ['image_url' => 'ftp://example.test/image.png'])
            ->assertUnprocessable()->assertJsonValidationErrors('image_url');
        $this->postJson($url, ['image_url' => 'https://example.test/image.png'])
            ->assertCreated()->assertJsonPath('data.image_url', 'https://example.test/image.png');
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.image_url', 'https://example.test/image.png');
        $this->assertDatabaseCount('event_chat_messages', 1);
    }

    public function test_owner_can_delete_another_users_message(): void
    {
        $owner = User::factory()->create(['api_key' => Str::random(40)]);
        $viewer = User::factory()->create(['api_key' => Str::random(40)]);
        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'event_password_hash' => null,
        ]);
        $message = EventChatMessage::create([
            'event_id' => $event->id,
            'author_user_id' => $viewer->id,
            'body' => 'Message',
        ]);
        $hash = UrlUtils::encodeId($event->id);

        $this->withHeaders(['X-API-Key' => $owner->api_key])
            ->deleteJson("/api/events/{$hash}/chat/{$message->id}")
            ->assertOk();

        $this->assertNotNull($message->fresh()->deleted_at);
    }
}
