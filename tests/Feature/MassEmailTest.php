<?php

namespace Tests\Feature;

use App\Mail\ConfirmSubscriptionMail;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipientStat;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailList;
use App\Models\EmailSubscriber;
use App\Models\EmailSubscription;
use App\Models\EmailSuppression;
use App\Models\Event;
use App\Models\Sale;
use App\Models\SystemRole;
use App\Models\User;
use App\Services\Email\EmailListService;
use App\Services\Email\EmailProviderInterface;
use App\Services\Email\EmailProviderSendResult;
use App\Services\Email\EmailProviderWebhookResult;
use App\Services\Email\EmailTemplateRenderer;
use App\Services\Email\Providers\MailgunProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MassEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Ensure user_roles is not empty to avoid auto-superadmin on first user.
        $existingRole = SystemRole::query()->firstOrCreate(['slug' => 'existing'], ['name' => 'Existing']);
        User::factory()->create()->systemRoles()->attach($existingRole);
    }

    public function test_public_subscribe_requires_confirmation_when_double_opt_in_enabled(): void
    {
        Mail::fake();
        config(['mass_email.double_opt_in_marketing' => true]);

        $list = app(EmailListService::class)->getGlobalList();

        $response = $this->postJson(route('public.subscribe'), [
            'email' => 'subscriber@example.com',
            'first_name' => 'Sam',
            'list_id' => $list->id,
        ]);

        $response->assertStatus(202);

        $subscriber = EmailSubscriber::query()->where('email', 'subscriber@example.com')->first();
        $this->assertNotNull($subscriber);

        $this->assertDatabaseHas('email_subscriptions', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_PENDING,
        ]);

        Mail::assertSent(ConfirmSubscriptionMail::class);
    }

    public function test_public_confirm_marks_subscription_subscribed(): void
    {
        $list = app(EmailListService::class)->getGlobalList();
        $subscriber = EmailSubscriber::query()->create(['email' => 'pending@example.com']);
        $subscription = EmailSubscription::query()->create([
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_PENDING,
        ]);

        $url = URL::temporarySignedRoute('public.confirm', now()->addMinutes(10), [
            'subscriber' => $subscriber->id,
            'list' => $list->id,
        ], false);

        $response = $this->get($url);
        $response->assertStatus(200);

        $this->assertSame(EmailSubscription::STATUS_SUBSCRIBED, $subscription->fresh()->status);
    }

    public function test_public_subscription_remains_pending_when_confirmation_delivery_fails(): void
    {
        config(['mass_email.double_opt_in_marketing' => true, 'mail.disable_delivery' => false]);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Transport failed'));
        $list = app(EmailListService::class)->getGlobalList();

        $this->postJson(route('public.subscribe'), [
            'email' => 'pending-on-failure@example.com',
            'list_id' => $list->id,
        ])->assertStatus(503)->assertJsonPath('status', 'error');

        $subscriber = EmailSubscriber::query()->where('email', 'pending-on-failure@example.com')->firstOrFail();
        $this->assertDatabaseHas('email_subscriptions', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_PENDING,
        ]);
    }

    public function test_disabled_delivery_does_not_bypass_double_opt_in(): void
    {
        config(['mass_email.double_opt_in_marketing' => true, 'mail.disable_delivery' => true]);
        Mail::fake();
        $list = app(EmailListService::class)->getGlobalList();

        $this->postJson(route('public.subscribe'), [
            'email' => 'pending-disabled@example.com',
            'list_id' => $list->id,
        ])->assertStatus(503);

        $subscriber = EmailSubscriber::query()->where('email', 'pending-disabled@example.com')->firstOrFail();
        $this->assertDatabaseHas('email_subscriptions', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_PENDING,
        ]);
        Mail::assertNothingSent();
    }

    public function test_public_unsubscribe_marks_subscription_unsubscribed(): void
    {
        $list = app(EmailListService::class)->getGlobalList();
        $subscriber = EmailSubscriber::query()->create(['email' => 'unsub@example.com']);
        $subscription = EmailSubscription::query()->create([
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
        ]);

        $url = URL::temporarySignedRoute('public.unsubscribe', now()->addMinutes(10), [
            'subscriber' => $subscriber->id,
            'list' => $list->id,
            'scope' => 'list',
        ], false);

        $response = $this->get($url);
        $response->assertStatus(200);

        $this->assertSame(EmailSubscription::STATUS_UNSUBSCRIBED, $subscription->fresh()->status);
    }

    public function test_future_campaign_is_released_until_its_scheduled_time(): void
    {
        $this->travelTo(now()->startOfSecond());
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Scheduled',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_SCHEDULED,
            'scheduled_at' => now()->addMinutes(10),
        ]);
        $provider = new FakeEmailProvider();
        $job = (new \App\Jobs\SendEmailCampaignJob($campaign->id))->withFakeQueueInteractions();

        $job->handle($provider, new EmailTemplateRenderer());

        $job->assertReleased(600);
        $this->assertSame(EmailCampaign::STATUS_SCHEDULED, $campaign->fresh()->status);
        $this->assertSame([], $provider->sent);
    }

    public function test_campaign_send_filters_suppressed_and_opt_out(): void
    {
        $provider = new FakeEmailProvider();
        $this->app->instance(EmailProviderInterface::class, $provider);

        $list = app(EmailListService::class)->getGlobalList();

        $unsubscribed = EmailSubscriber::query()->create([
            'email' => 'unsubbed@example.com',
            'marketing_unsubscribed_at' => now(),
        ]);
        EmailSubscription::query()->create([
            'subscriber_id' => $unsubscribed->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
            'metadata' => ['marketing_opt_in' => true],
        ]);

        $optOut = EmailSubscriber::query()->create(['email' => 'optout@example.com']);
        EmailSubscription::query()->create([
            'subscriber_id' => $optOut->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
            'metadata' => ['marketing_opt_in' => false],
        ]);

        $suppressed = EmailSubscriber::query()->create(['email' => 'suppressed@example.com']);
        EmailSubscription::query()->create([
            'subscriber_id' => $suppressed->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
            'metadata' => ['marketing_opt_in' => true],
        ]);
        EmailSuppression::query()->create([
            'email' => 'suppressed@example.com',
            'reason' => EmailSuppression::REASON_BOUNCE,
        ]);

        $valid = EmailSubscriber::query()->create(['email' => 'valid@example.com', 'first_name' => 'Valid']);
        EmailSubscription::query()->create([
            'subscriber_id' => $valid->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
            'metadata' => ['marketing_opt_in' => true],
        ]);

        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Hello {{firstName}}',
            'from_email' => 'from@example.com',
            'from_name' => 'Sender',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_SCHEDULED,
        ]);
        $campaign->lists()->attach($list->id);

        $job = new \App\Jobs\SendEmailCampaignJob($campaign->id);
        $job->handle($provider, new EmailTemplateRenderer());

        $this->assertCount(1, $provider->sent);
        $this->assertSame('valid@example.com', $provider->sent[0]->toEmail);
        $this->assertSame([], $provider->syncedSuppressions);

        $recipient = EmailCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('email', 'valid@example.com')
            ->first();
        $this->assertNotNull($recipient);
        $this->assertSame(EmailCampaignRecipient::STATUS_ACCEPTED, $recipient->status);

        $stats = EmailCampaignRecipientStat::query()->where('campaign_id', $campaign->id)->first();
        $this->assertNotNull($stats);
        $this->assertSame(4, $stats->targeted_count);
        $this->assertSame(3, $stats->suppressed_count);
        $this->assertSame(1, $stats->provider_accepted_count);
    }

    public function test_uncertain_campaign_send_stops_and_does_not_resend_on_retry(): void
    {
        $list = app(EmailListService::class)->getGlobalList();
        foreach (['accepted@example.com', 'uncertain@example.com', 'unattempted@example.com'] as $email) {
            $subscriber = EmailSubscriber::query()->create(['email' => $email]);
            EmailSubscription::query()->create([
                'subscriber_id' => $subscriber->id,
                'list_id' => $list->id,
                'status' => EmailSubscription::STATUS_SUBSCRIBED,
            ]);
        }

        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'from_name' => 'Sender',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_SCHEDULED,
        ]);
        $campaign->lists()->attach($list->id);
        $provider = new class extends FakeEmailProvider {
            public function sendBatch(array $messages): EmailProviderSendResult
            {
                $this->sent = array_merge($this->sent, $messages);
                return count($this->sent) === 1
                    ? new EmailProviderSendResult(1, 0)
                    : new EmailProviderSendResult(0, 1, [['error' => 'timeout']]);
            }
        };
        $job = new \App\Jobs\SendEmailCampaignJob($campaign->id);
        $job->handle($provider, new EmailTemplateRenderer());

        $this->assertSame(EmailCampaign::STATUS_FAILED, $campaign->fresh()->status);
        $this->assertDatabaseHas('email_campaign_recipients', ['campaign_id' => $campaign->id, 'email' => 'accepted@example.com', 'status' => EmailCampaignRecipient::STATUS_ACCEPTED]);
        $this->assertDatabaseHas('email_campaign_recipients', ['campaign_id' => $campaign->id, 'email' => 'uncertain@example.com', 'status' => EmailCampaignRecipient::STATUS_UNKNOWN, 'sent_at' => null]);
        $this->assertDatabaseMissing('email_campaign_recipients', ['campaign_id' => $campaign->id, 'email' => 'unattempted@example.com']);
        $this->assertCount(2, $provider->sent);

        $campaign->update(['status' => EmailCampaign::STATUS_SCHEDULED]);
        $job->handle($provider, new EmailTemplateRenderer());
        $this->assertSame(EmailCampaign::STATUS_FAILED, $campaign->fresh()->status);
        $this->assertCount(2, $provider->sent);
    }

    public function test_duplicate_worker_does_not_interfere_with_active_campaign(): void
    {
        $list = app(EmailListService::class)->getGlobalList();
        $subscriber = EmailSubscriber::query()->create(['email' => 'concurrent@example.com']);
        EmailSubscription::query()->create([
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
        ]);
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_SCHEDULED,
        ]);
        $campaign->lists()->attach($list->id);
        $provider = new class($campaign->id) extends FakeEmailProvider {
            public function __construct(private int $campaignId) {}

            public function sendBatch(array $messages): EmailProviderSendResult
            {
                (new \App\Jobs\SendEmailCampaignJob($this->campaignId))->handle($this, new EmailTemplateRenderer());

                return parent::sendBatch($messages);
            }
        };
        (new \App\Jobs\SendEmailCampaignJob($campaign->id))->handle($provider, new EmailTemplateRenderer());

        $this->assertCount(1, $provider->sent);
        $this->assertSame(EmailCampaign::STATUS_SENT, $campaign->fresh()->status);
    }

    public function test_campaign_rate_limit_spaces_provider_attempts(): void
    {
        config(['mass_email.rate_limit_per_minute' => 600, 'mass_email.batch_size' => 10]);
        $list = app(EmailListService::class)->getGlobalList();
        foreach (['rate-one@example.com', 'rate-two@example.com', 'rate-three@example.com'] as $email) {
            $subscriber = EmailSubscriber::query()->create(['email' => $email]);
            EmailSubscription::query()->create([
                'subscriber_id' => $subscriber->id,
                'list_id' => $list->id,
                'status' => EmailSubscription::STATUS_SUBSCRIBED,
            ]);
        }
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_SCHEDULED,
        ]);
        $campaign->lists()->attach($list->id);
        $provider = new class extends FakeEmailProvider {
            public array $attempts = [];

            public function sendBatch(array $messages): EmailProviderSendResult
            {
                $this->attempts[] = microtime(true);

                return parent::sendBatch($messages);
            }
        };
        (new \App\Jobs\SendEmailCampaignJob($campaign->id))->handle($provider, new EmailTemplateRenderer());

        $this->assertCount(3, $provider->attempts);
        $this->assertGreaterThanOrEqual(0.095, $provider->attempts[1] - $provider->attempts[0]);
        $this->assertGreaterThanOrEqual(0.095, $provider->attempts[2] - $provider->attempts[1]);
    }

    public function test_campaign_rechecks_opt_out_before_each_send(): void
    {
        config(['mass_email.rate_limit_per_minute' => 60000]);
        $list = app(EmailListService::class)->getGlobalList();
        $subscriptions = [];
        foreach (['first@example.com', 'later@example.com'] as $email) {
            $subscriber = EmailSubscriber::query()->create(['email' => $email]);
            $subscriptions[] = EmailSubscription::query()->create([
                'subscriber_id' => $subscriber->id,
                'list_id' => $list->id,
                'status' => EmailSubscription::STATUS_SUBSCRIBED,
            ]);
        }
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_SCHEDULED,
        ]);
        $campaign->lists()->attach($list->id);
        $provider = new class($subscriptions[1]->id) extends FakeEmailProvider {
            public function __construct(private int $subscriptionId) {}

            public function sendBatch(array $messages): EmailProviderSendResult
            {
                EmailSubscription::query()->whereKey($this->subscriptionId)
                    ->update(['status' => EmailSubscription::STATUS_UNSUBSCRIBED]);

                return parent::sendBatch($messages);
            }
        };

        (new \App\Jobs\SendEmailCampaignJob($campaign->id))->handle($provider, new EmailTemplateRenderer());

        $this->assertSame(['first@example.com'], array_map(fn ($message) => $message->toEmail, $provider->sent));
        $this->assertDatabaseHas('email_campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'later@example.com',
            'status' => EmailCampaignRecipient::STATUS_SUPPRESSED,
            'suppression_reason' => 'no_longer_eligible',
        ]);
    }

    public function test_provider_exception_stops_campaign_without_retrying_uncertain_recipient(): void
    {
        $list = app(EmailListService::class)->getGlobalList();
        $subscriber = EmailSubscriber::query()->create(['email' => 'exception@example.com']);
        EmailSubscription::query()->create([
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
        ]);
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_SCHEDULED,
        ]);
        $campaign->lists()->attach($list->id);
        $provider = new class extends FakeEmailProvider {
            public function sendBatch(array $messages): EmailProviderSendResult
            {
                $this->sent = array_merge($this->sent, $messages);
                throw new \RuntimeException('Transport failure');
            }
        };
        $job = new \App\Jobs\SendEmailCampaignJob($campaign->id);
        try {
            $job->handle($provider, new EmailTemplateRenderer());
            $this->fail('The provider failure should be surfaced.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Transport failure', $exception->getMessage());
        }
        $job->handle($provider, new EmailTemplateRenderer());

        $this->assertSame(EmailCampaign::STATUS_FAILED, $campaign->fresh()->status);
        $this->assertDatabaseHas('email_campaign_recipients', [
            'campaign_id' => $campaign->id,
            'subscriber_id' => $subscriber->id,
            'status' => EmailCampaignRecipient::STATUS_UNKNOWN,
        ]);
        $this->assertCount(1, $provider->sent);
        $this->assertSame(1, $campaign->fresh()->stats->targeted_count);
        $this->assertSame(0, $campaign->fresh()->stats->provider_accepted_count);
    }

    public function test_reviewed_recipients_are_resumed_without_resending_accepted_or_skipped(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $list = app(EmailListService::class)->getGlobalList();
        $subscribers = [];
        foreach (['accepted@example.com', 'retry@example.com', 'skip@example.com', 'remaining@example.com'] as $email) {
            $subscriber = EmailSubscriber::query()->create(['email' => $email]);
            EmailSubscription::query()->create([
                'subscriber_id' => $subscriber->id,
                'list_id' => $list->id,
                'status' => EmailSubscription::STATUS_SUBSCRIBED,
            ]);
            $subscribers[] = $subscriber;
        }
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_FAILED,
        ]);
        $campaign->lists()->attach($list->id);
        $recipients = [];
        foreach (array_slice($subscribers, 0, 3) as $subscriber) {
            $recipients[] = EmailCampaignRecipient::query()->create([
                'campaign_id' => $campaign->id,
                'subscriber_id' => $subscriber->id,
                'list_id' => $list->id,
                'email' => $subscriber->email,
                'status' => EmailCampaignRecipient::STATUS_UNKNOWN,
            ]);
        }
        $user = User::factory()->create();
        $recovery = app(\App\Services\Email\EmailCampaignRecovery::class);
        $recovery->resolve($campaign, $recipients[0], 'accepted', $user);
        $recovery->resolve($campaign, $recipients[1], 'not_sent', $user);
        $recovery->resolve($campaign, $recipients[2], 'skip', $user);
        $this->assertSame(3, $campaign->fresh()->stats->targeted_count);
        $this->assertSame(1, $campaign->fresh()->stats->provider_accepted_count);
        $recovery->resume($campaign, $user);
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\SendEmailCampaignJob::class);

        $provider = new FakeEmailProvider();
        (new \App\Jobs\SendEmailCampaignJob($campaign->id))->handle($provider, new EmailTemplateRenderer());

        $this->assertSame(['retry@example.com', 'remaining@example.com'], array_map(fn ($message) => $message->toEmail, $provider->sent));
        $this->assertSame(EmailCampaign::STATUS_SENT, $campaign->fresh()->status);
        $this->assertSame(EmailCampaignRecipient::STATUS_SKIPPED, $recipients[2]->fresh()->status);
        $this->assertSame(3, $campaign->fresh()->stats->provider_accepted_count);
        $this->assertDatabaseHas('audit_logs', ['action' => 'email.recipient_review', 'resource_id' => $campaign->id]);
    }

    public function test_campaign_cannot_resume_with_unknown_recipients(): void
    {
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_FAILED,
        ]);
        EmailCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'email' => 'unknown@example.com',
            'status' => EmailCampaignRecipient::STATUS_UNKNOWN,
        ]);
        try {
            app(\App\Services\Email\EmailCampaignRecovery::class)->resume($campaign, User::factory()->create());
            $this->fail('Unknown recipients must be reviewed.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('recovery', $exception->errors());
        }
        $this->assertSame(EmailCampaign::STATUS_FAILED, $campaign->fresh()->status);
    }

    public function test_resume_dispatch_failure_leaves_campaign_scheduled_for_reconciliation(): void
    {
        \Illuminate\Support\Facades\Bus::shouldReceive('dispatch')
            ->once()->andThrow(new \RuntimeException('Queue unavailable'));
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_FAILED,
        ]);

        try {
            app(\App\Services\Email\EmailCampaignRecovery::class)->resume($campaign, User::factory()->create());
            $this->fail('Queue errors must be surfaced.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Queue unavailable', $exception->getMessage());
        }

        $this->assertSame(EmailCampaign::STATUS_SCHEDULED, $campaign->fresh()->status);
    }

    public function test_database_queue_requeue_preserves_schedule_and_sends_only_once(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.connection' => 'sqlite']);
        $provider = new FakeEmailProvider();
        $this->app->instance(EmailProviderInterface::class, $provider);
        $list = app(EmailListService::class)->getGlobalList();
        $subscriber = EmailSubscriber::query()->create(['email' => 'queued@example.com']);
        EmailSubscription::query()->create([
            'subscriber_id' => $subscriber->id, 'list_id' => $list->id, 'status' => 'subscribed',
        ]);
        $scheduledAt = now()->addHour()->startOfSecond();
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING, 'subject' => 'Queued test',
            'from_email' => 'from@example.com', 'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_SCHEDULED, 'scheduled_at' => $scheduledAt,
        ]);
        $campaign->lists()->attach($list);
        $user = User::factory()->create();
        $recovery = app(\App\Services\Email\EmailCampaignRecovery::class);
        $recovery->requeue($campaign, $user);
        $recovery->requeue($campaign, $user);
        $queue = \Illuminate\Support\Facades\Queue::connection('database');

        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseHas('jobs', ['available_at' => $scheduledAt->timestamp]);
        $this->assertNull($queue->pop());
        $this->travelTo($scheduledAt);
        try {
            $queue->pop()->fire();
            $queue->pop()->fire();
        } finally {
            $this->travelBack();
        }

        $this->assertCount(1, $provider->sent);
        $this->assertSame(EmailCampaign::STATUS_SENT, $campaign->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('email_campaign_recipients', 1);
        $this->assertSame(1, $campaign->fresh()->stats->provider_accepted_count);
        try {
            $recovery->requeue($campaign, $user);
            $this->fail('A completed campaign cannot be requeued.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('recovery', $exception->errors());
        }
    }

    public function test_statistics_migration_refuses_to_delete_historical_duplicates(): void
    {
        $migration = require database_path('migrations/2028_01_01_001300_unique_email_campaign_recipient_stats.php');
        $migration->down();
        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING, 'subject' => 'Historical campaign',
            'from_email' => 'from@example.com', 'status' => EmailCampaign::STATUS_SENT,
        ]);
        foreach ([2, 3] as $delivered) {
            EmailCampaignRecipientStat::query()->create(['campaign_id' => $campaign->id, 'delivered_count' => $delivered]);
        }

        try {
            $migration->up();
            $this->fail('Historical duplicates require explicit reconciliation.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Reconcile duplicate email campaign statistics', $exception->getMessage());
            $this->assertSame([2, 3], EmailCampaignRecipientStat::query()->where('campaign_id', $campaign->id)
                ->orderBy('id')->pluck('delivered_count')->all());
        } finally {
            EmailCampaignRecipientStat::query()->where('campaign_id', $campaign->id)->delete();
            $migration->up();
        }
    }

    public function test_webhook_updates_suppression_and_unsubscribe(): void
    {
        config(['mass_email.webhook_secret' => 'test-webhook-key']);
        $this->app->instance(EmailProviderInterface::class, new MailgunProvider());
        $list = app(EmailListService::class)->getGlobalList();
        $subscriberA = EmailSubscriber::query()->create(['email' => 'bounce@example.com']);
        $subscriberB = EmailSubscriber::query()->create(['email' => 'all@example.com']);

        EmailSubscription::query()->create([
            'subscriber_id' => $subscriberA->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
        ]);
        EmailSubscription::query()->create([
            'subscriber_id' => $subscriberB->id,
            'list_id' => $list->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
        ]);

        $campaign = EmailCampaign::query()->create([
            'email_type' => EmailCampaign::TYPE_MARKETING,
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'from_name' => 'Sender',
            'content_text' => 'Body',
            'status' => EmailCampaign::STATUS_SENT,
        ]);
        EmailCampaignRecipientStat::query()->create(['campaign_id' => $campaign->id]);
        EmailCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'subscriber_id' => $subscriberA->id,
            'list_id' => $list->id,
            'email' => 'bounce@example.com',
            'status' => EmailCampaignRecipient::STATUS_ACCEPTED,
        ]);

        $payload = [
            'signature' => [
                'timestamp' => '1691000000',
                'token' => 'token-123',
                'signature' => hash_hmac('sha256', '1691000000token-123', 'test-webhook-key'),
            ],
            'items' => [
                ['event' => 'bounced', 'recipient' => 'bounce@example.com', 'user-variables' => ['campaign_id' => $campaign->id]],
                ['event' => 'complained', 'recipient' => 'bounce@example.com', 'user-variables' => ['campaign_id' => $campaign->id]],
                ['event' => 'unsubscribed', 'recipient' => 'bounce@example.com', 'user-variables' => ['list_id' => $list->id]],
                ['event' => 'unsubscribed', 'recipient' => 'all@example.com'],
            ],
        ];

        $response = $this->postJson(route('email_provider.webhook'), $payload);
        $response->assertStatus(200);
        $this->postJson(route('email_provider.webhook'), $payload)->assertStatus(200);

        $this->assertDatabaseHas('email_suppressions', [
            'email' => 'bounce@example.com',
            'reason' => EmailSuppression::REASON_COMPLAINT,
        ]);

        $subscriptionA = EmailSubscription::query()
            ->where('subscriber_id', $subscriberA->id)
            ->where('list_id', $list->id)
            ->first();

        $this->assertSame(EmailSubscription::STATUS_UNSUBSCRIBED, $subscriptionA->status);
        $this->assertNotNull($subscriberB->fresh()->marketing_unsubscribed_at);

        $stats = EmailCampaignRecipientStat::query()->where('campaign_id', $campaign->id)->first();
        $this->assertSame(1, $stats->bounced_count);
        $this->assertSame(1, $stats->targeted_count);
        $this->assertSame(1, $stats->provider_accepted_count);

        $recipient = EmailCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('email', 'bounce@example.com')
            ->first();
        $this->assertNotNull($recipient);
        $this->assertSame(EmailCampaignRecipient::STATUS_COMPLAINT, $recipient->status);
        $this->assertNotNull($recipient->bounced_at);
        $this->assertNotNull($recipient->complained_at);
    }

    public function test_unsigned_webhook_cannot_change_suppressions(): void
    {
        config(['mass_email.webhook_secret' => 'test-webhook-key']);
        $this->app->instance(EmailProviderInterface::class, new MailgunProvider());

        $this->postJson(route('email_provider.webhook'), [
            'event-data' => ['event' => 'bounced', 'recipient' => 'victim@example.com'],
        ])->assertStatus(401);

        $this->assertDatabaseMissing('email_suppressions', ['email' => 'victim@example.com']);
        $this->assertDatabaseCount('email_webhook_receipts', 0);
    }

    public function test_sendgrid_rebatched_event_is_not_applied_twice(): void
    {
        $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = openssl_pkey_get_details($privateKey);
        config(['mass_email.webhook_public_key' => $details['key']]);
        $this->app->instance(EmailProviderInterface::class, new \App\Services\Email\Providers\SendGridProvider());
        $subscriber = EmailSubscriber::query()->create(['email' => 'consent@example.com']);
        $event = ['sg_event_id' => 'unsubscribe-1', 'event' => 'unsubscribe', 'email' => $subscriber->email];

        foreach ([[$event], [$event, ['sg_event_id' => 'bounce-2', 'event' => 'bounce', 'type' => 'bounce', 'email' => 'other@example.com']]] as $events) {
            $body = json_encode($events);
            $timestamp = (string) now()->timestamp;
            openssl_sign($timestamp . $body, $signature, $privateKey, OPENSSL_ALGO_SHA256);
            $this->call('POST', route('email_provider.webhook'), [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE' => base64_encode($signature),
                'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP' => $timestamp,
            ], $body)->assertOk();
            if (count($events) === 1) {
                $this->assertNotNull($subscriber->fresh()->marketing_unsubscribed_at);
                $subscriber->update(['marketing_unsubscribed_at' => null]);
            }
        }

        $this->assertNull($subscriber->fresh()->marketing_unsubscribed_at);
        $this->assertDatabaseHas('email_suppressions', ['email' => 'other@example.com']);
        $this->assertDatabaseCount('email_webhook_receipts', 2);
    }

    public function test_mailchimp_rebatched_event_does_not_repeat_unsubscribe(): void
    {
        config(['mass_email.webhook_secret' => 'mandrill-secret']);
        $this->app->instance(EmailProviderInterface::class, new \App\Services\Email\Providers\MailchimpProvider());
        $subscriber = EmailSubscriber::query()->create(['email' => 'consent@example.com']);
        $event = ['event' => 'unsub', 'ts' => 1691000000, 'msg' => ['_id' => 'message-1', 'email' => $subscriber->email]];
        $url = route('email_provider.webhook');

        foreach ([[$event], [array_reverse($event, true), ['event' => 'spam', 'msg' => ['email' => 'other@example.com']]]] as $events) {
            $payload = ['mandrill_events' => json_encode($events)];
            $signature = base64_encode(hash_hmac('sha1', $url . 'mandrill_events' . $payload['mandrill_events'], 'mandrill-secret', true));
            $this->post($url, $payload, ['X-Mandrill-Signature' => $signature])->assertOk();
            if (count($events) === 1) {
                $this->assertNotNull($subscriber->fresh()->marketing_unsubscribed_at);
                $subscriber->update(['marketing_unsubscribed_at' => null]);
            }
        }

        $this->assertNull($subscriber->fresh()->marketing_unsubscribed_at);
        $this->assertDatabaseHas('email_suppressions', ['email' => 'other@example.com']);
        $this->assertDatabaseCount('email_webhook_receipts', 2);
    }

    public function test_mailgun_replay_is_ignored_and_failed_processing_does_not_consume_token(): void
    {
        config(['mass_email.webhook_secret' => 'test-webhook-key']);
        $this->app->instance(EmailProviderInterface::class, new MailgunProvider());
        $payload = [
            'signature' => [
                'timestamp' => '1691000000',
                'token' => 'replay-test-token',
                'signature' => hash_hmac('sha256', '1691000000replay-test-token', 'test-webhook-key'),
            ],
            'event-data' => ['event' => 'bounced', 'recipient' => ['invalid']],
        ];

        $this->postJson(route('email_provider.webhook'), $payload)->assertStatus(500);
        $this->assertDatabaseCount('email_webhook_receipts', 0);

        $payload['event-data']['recipient'] = 'first@example.com';
        $this->postJson(route('email_provider.webhook'), $payload)->assertOk();
        $this->assertDatabaseHas('email_suppressions', ['email' => 'first@example.com']);
        $this->assertDatabaseCount('email_webhook_receipts', 1);

        $payload['event-data']['recipient'] = 'second@example.com';
        $this->postJson(route('email_provider.webhook'), $payload)->assertOk();
        $this->assertDatabaseMissing('email_suppressions', ['email' => 'second@example.com']);
    }

    public function test_event_list_membership_updates_on_sale_paid_and_refund(): void
    {
        config(['mass_email.event_list_membership_on_refund' => 'retain']);

        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);

        $sale = Sale::query()->create([
            'event_id' => $event->id,
            'name' => 'Buyer',
            'email' => 'buyer@example.com',
            'secret' => 'secret-123',
            'event_date' => now()->format('Y-m-d'),
            'subdomain' => 'test-subdomain',
            'status' => 'unpaid',
            'payment_method' => 'cash',
            'marketing_opt_in' => true,
        ]);

        $sale->update(['status' => 'paid']);

        $list = EmailList::query()->where('event_id', $event->id)->where('type', EmailList::TYPE_EVENT)->first();
        $this->assertNotNull($list);

        $subscription = EmailSubscription::query()
            ->where('list_id', $list->id)
            ->whereHas('subscriber', fn ($query) => $query->where('email', 'buyer@example.com'))
            ->first();

        $this->assertNotNull($subscription);
        $this->assertSame(EmailSubscription::STATUS_SUBSCRIBED, $subscription->status);
        $this->assertTrue($subscription->metadata['marketing_opt_in']);

        $sale->update(['status' => 'refunded']);

        $subscription->refresh();
        $this->assertSame(EmailSubscription::STATUS_SUBSCRIBED, $subscription->status);
        $this->assertSame('refunded', $subscription->metadata['ticket_status']);
    }

    public function test_returning_buyer_backfills_event_lists_on_new_purchase(): void
    {
        $owner = User::factory()->create();
        $eventOne = Event::factory()->create(['user_id' => $owner->id]);
        $eventTwo = Event::factory()->create(['user_id' => $owner->id]);

        Sale::query()->create([
            'event_id' => $eventOne->id,
            'name' => 'Buyer',
            'email' => 'repeat@example.com',
            'secret' => 'secret-one',
            'event_date' => now()->format('Y-m-d'),
            'subdomain' => 'test-subdomain',
            'status' => 'paid',
            'payment_method' => 'cash',
            'marketing_opt_in' => true,
        ]);

        $saleTwo = Sale::query()->create([
            'event_id' => $eventTwo->id,
            'name' => 'Buyer',
            'email' => 'repeat@example.com',
            'secret' => 'secret-two',
            'event_date' => now()->format('Y-m-d'),
            'subdomain' => 'test-subdomain',
            'status' => 'unpaid',
            'payment_method' => 'cash',
            'marketing_opt_in' => true,
        ]);

        $saleTwo->update(['status' => 'paid']);

        $listOne = EmailList::query()->where('event_id', $eventOne->id)->where('type', EmailList::TYPE_EVENT)->first();
        $listTwo = EmailList::query()->where('event_id', $eventTwo->id)->where('type', EmailList::TYPE_EVENT)->first();

        $this->assertNotNull($listOne);
        $this->assertNotNull($listTwo);

        $this->assertDatabaseHas('email_subscriptions', [
            'list_id' => $listOne->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
        ]);

        $this->assertDatabaseHas('email_subscriptions', [
            'list_id' => $listTwo->id,
            'status' => EmailSubscription::STATUS_SUBSCRIBED,
        ]);
    }
}

class FakeEmailProvider implements EmailProviderInterface
{
    public array $sent = [];
    public array $syncedSuppressions = [];

    public function sendBatch(array $messages): EmailProviderSendResult
    {
        $this->sent = array_merge($this->sent, $messages);

        return new EmailProviderSendResult(count($messages), 0);
    }

    public function validateFromAddress(string $fromEmail): bool
    {
        return true;
    }

    public function parseWebhook(Request $request): EmailProviderWebhookResult
    {
        return new EmailProviderWebhookResult();
    }

    public function syncSuppressions(array $emails, string $reason): void
    {
        $this->syncedSuppressions[] = compact('emails', 'reason');
    }
}
