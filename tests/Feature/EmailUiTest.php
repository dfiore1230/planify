<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\SystemRole;
use App\Models\User;
use App\Models\Event;
use App\Models\Role;
use App\Models\Setting;
use App\Services\Authorization\AuthorizationService;
use App\Services\Email\EmailListService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class EmailUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $existingRole = SystemRole::query()->firstOrCreate(['slug' => 'existing'], ['name' => 'Existing']);
        User::factory()->create()->systemRoles()->attach($existingRole);
    }

    public function test_admin_can_access_global_email_pages(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');

        $this->actingAs($admin)->get(route('email.index'))->assertStatus(200);
        $this->actingAs($admin)->get(route('email.create'))->assertStatus(200);
        $this->actingAs($admin)->get(route('email.subscribers.index'))->assertStatus(200);
    }

    public function test_non_admin_cannot_access_global_email_pages(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('email.index'))->assertStatus(403);
        $this->actingAs($user)->get(route('email.create'))->assertStatus(403);
    }

    public function test_campaign_recovery_requires_send_permission(): void
    {
        $viewer = User::factory()->create();
        $permission = Permission::query()->firstOrCreate(['key' => 'email.view'], ['description' => 'View email']);
        $role = SystemRole::query()->create(['slug' => 'email-reader', 'name' => 'Email reader']);
        $role->permissions()->attach($permission);
        $viewer->systemRoles()->attach($role);
        app(AuthorizationService::class)->warmUserPermissions($viewer);
        $list = app(EmailListService::class)->getGlobalList();
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing',
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => 'failed',
        ]);
        $campaign->lists()->attach($list->id);
        $recipient = \App\Models\EmailCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'email' => 'unknown@example.com',
            'status' => 'unknown',
        ]);
        $this->actingAs($viewer)->get(route('email.campaigns.show', $campaign))
            ->assertOk()->assertDontSeeText('Confirmed not sent; retry on resume');
        $this->get(route('email.create'))->assertForbidden();
        $this->post(route('email.store'), [])->assertForbidden();
        $this->actingAs($viewer)->post(route('email.campaigns.recipient.review', [
            'campaign' => $campaign,
            'recipient' => $recipient,
        ]), ['decision' => 'skip'])->assertForbidden();
        $this->actingAs($viewer)->post(route('email.campaigns.resume', $campaign))->assertForbidden();
        $this->post(route('email.campaigns.requeue', $campaign))->assertForbidden();
        $campaign->update(['status' => 'sending']);
        $this->get(route('email.campaigns.show', $campaign))->assertDontSeeText('Mark stopped for review');
        $this->post(route('email.campaigns.worker-stopped', $campaign), ['worker_stopped' => '1'])->assertForbidden();
        $this->assertSame('sending', $campaign->fresh()->status);
        $this->assertSame('unknown', $recipient->fresh()->status);
    }

    public function test_stopped_worker_recovery_requires_confirmation_and_preserves_uncertain_recipients(): void
    {
        Bus::fake();
        $admin = $this->createManagerWithPermission('settings.manage');
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing',
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => 'sending',
        ]);
        $campaign->lists()->attach(app(EmailListService::class)->getGlobalList()->id);
        $recipient = \App\Models\EmailCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'email' => 'unknown@example.com',
            'status' => 'unknown',
        ]);

        $this->actingAs($admin)->get(route('email.campaigns.show', $campaign))
            ->assertOk()->assertSeeText('I verified that the original worker has stopped.');
        $this->post(route('email.campaigns.worker-stopped', $campaign), [])
            ->assertSessionHasErrors('worker_stopped');
        $this->assertSame('sending', $campaign->fresh()->status);
        $this->post(route('email.campaigns.worker-stopped', $campaign), ['worker_stopped' => '1'])
            ->assertRedirect(route('email.campaigns.show', $campaign));
        $this->assertSame('failed', $campaign->fresh()->status);
        $this->assertSame('unknown', $recipient->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'email.worker_stopped',
            'resource_type' => 'email_campaign',
            'resource_id' => $campaign->id,
        ]);
        $this->post(route('email.campaigns.worker-stopped', $campaign), ['worker_stopped' => '1'])
            ->assertSessionHasErrors('recovery');
        $this->post(route('email.campaigns.resume', $campaign))->assertSessionHasErrors('recovery');
        Bus::assertNotDispatched(\App\Jobs\SendEmailCampaignJob::class);
    }

    public function test_readers_and_senders_cannot_manage_subscribers_templates_or_suppressions(): void
    {
        $list = app(EmailListService::class)->getGlobalList();
        $subscriber = \App\Models\EmailSubscriber::query()->create(['email' => 'protected@example.com']);
        $subscription = \App\Models\EmailSubscription::query()->create([
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => 'subscribed',
        ]);
        $suppression = \App\Models\EmailSuppression::query()->create(['email' => 'blocked@example.com', 'reason' => 'manual']);
        $template = \App\Models\EmailCampaignTemplate::query()->create([
            'name' => 'Protected template', 'scope' => 'global', 'email_type' => 'marketing',
            'subject' => 'Test', 'from_name' => 'Sender', 'from_email' => 'from@example.com', 'content_markdown' => 'Body',
        ]);

        foreach (['email.view', 'email.send'] as $permissionKey) {
            $permission = Permission::query()->firstOrCreate(['key' => $permissionKey]);
            $role = SystemRole::query()->create(['slug' => str_replace('.', '-', $permissionKey), 'name' => $permissionKey]);
            $role->permissions()->attach($permission);
            $user = User::factory()->create();
            $user->systemRoles()->attach($role);
            app(AuthorizationService::class)->warmUserPermissions($user);
            $this->actingAs($user);

            $this->get(route('email.subscribers.index'))->assertOk()
                ->assertDontSeeText('Add Subscriber')->assertDontSeeText('Apply to selected');
            $this->get(route('email.subscribers.show', $subscriber))->assertOk()->assertDontSeeText('Manage Preferences');
            $this->get(route('email.templates.index'))->assertOk()->assertDontSeeText('Delete');
            $this->get(route('email.suppressions.index'))->assertOk()->assertDontSeeText('Add Suppression')->assertDontSeeText('Remove');
            $this->patch(route('email.subscribers.update', $subscriber), ['marketing_status' => 'opt_out'])->assertForbidden();
            $this->patch(route('email.subscribers.bulk'), [
                'subscriber_ids' => [$subscriber->id], 'action' => 'marketing', 'marketing_status' => 'opt_out',
            ])->assertForbidden();
            $this->post(route('email.subscribers.add'), [
                'email' => 'new@example.com', 'list_id' => $list->id, 'intent' => 'subscribe',
            ])->assertForbidden();
            $this->delete(route('email.subscribers.remove_list', ['subscriber' => $subscriber, 'list' => $list]))->assertForbidden();
            $this->delete(route('email.templates.destroy', $template))->assertForbidden();
            $this->post(route('email.suppressions.store'), ['email' => 'new@example.com', 'reason' => 'manual'])->assertForbidden();
            $this->delete(route('email.suppressions.destroy', $suppression))->assertForbidden();
        }

        $this->assertNull($subscriber->fresh()->marketing_unsubscribed_at);
        $this->assertSame('subscribed', $subscription->fresh()->status);
        $this->assertModelExists($template);
        $this->assertModelExists($suppression);
        $this->assertDatabaseMissing('email_subscribers', ['email' => 'new@example.com']);
    }

    public function test_email_manage_permission_can_update_subscribers_without_admin_role(): void
    {
        $permission = Permission::query()->firstOrCreate(['key' => 'email.manage']);
        $role = SystemRole::query()->create(['slug' => 'email-manager', 'name' => 'Email manager']);
        $role->permissions()->attach($permission);
        $user = User::factory()->create();
        $user->systemRoles()->attach($role);
        app(AuthorizationService::class)->warmUserPermissions($user);
        $subscriber = \App\Models\EmailSubscriber::query()->create(['email' => 'managed@example.com']);

        $this->actingAs($user)->get(route('email.subscribers.show', $subscriber))
            ->assertOk()->assertSeeText('Manage Preferences');
        $this->patch(route('email.subscribers.update', $subscriber), ['marketing_status' => 'opt_out'])
            ->assertRedirect(route('email.subscribers.show', $subscriber));
        $this->assertNotNull($subscriber->fresh()->marketing_unsubscribed_at);
    }

    public function test_admin_can_review_unknown_campaign_recipient(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');
        $list = app(EmailListService::class)->getGlobalList();
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing',
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => 'failed',
        ]);
        $campaign->lists()->attach($list->id);
        $recipient = \App\Models\EmailCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'email' => 'unknown@example.com',
            'status' => 'unknown',
        ]);
        $this->actingAs($admin)->get(route('email.campaigns.show', $campaign))
            ->assertOk()->assertSeeText('Confirmed not sent; retry on resume');
        $this->post(route('email.campaigns.recipient.review', [
            'campaign' => $campaign,
            'recipient' => $recipient,
        ]), ['decision' => 'skip'])->assertRedirect(route('email.campaigns.show', $campaign));
        $this->assertSame('skipped', $recipient->fresh()->status);
    }

    public function test_event_owner_cannot_recover_campaign_with_another_events_list(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $otherEvent = Event::factory()->create();
        $role = $event->roles()->first() ?: Role::factory()->create();
        $listService = app(EmailListService::class);
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing',
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => 'failed',
        ]);
        $campaign->lists()->attach([$listService->getEventList($event)->id, $listService->getEventList($otherEvent)->id]);
        $params = [
            'subdomain' => $role->subdomain,
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
            'campaign' => $campaign,
        ];
        $this->actingAs($owner)->get(route('event.email.show', $params))->assertNotFound();
        $this->post(route('event.email.resume', $params))->assertNotFound();
        $this->post(route('event.email.requeue', $params))->assertNotFound();
        $campaign->update(['status' => 'sending']);
        $this->post(route('event.email.worker-stopped', $params), ['worker_stopped' => '1'])->assertNotFound();
        $this->assertSame('sending', $campaign->fresh()->status);
    }

    public function test_only_admin_can_recover_mixed_scope_campaigns(): void
    {
        Bus::fake();
        $admin = $this->createManagerWithPermission('settings.manage');
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $lists = app(EmailListService::class);
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing', 'subject' => 'Mixed recovery', 'from_email' => 'from@example.com',
            'content_text' => 'Body', 'status' => 'sending',
        ]);
        $campaign->lists()->attach([$lists->getGlobalList()->id, $lists->getEventList($event)->id]);
        $recipient = \App\Models\EmailCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id, 'email' => 'unknown@example.com', 'status' => 'unknown',
        ]);
        $this->actingAs($owner)->get(route('email.recovery.index'))->assertForbidden();
        $this->get(route('email.recovery.show', $campaign))->assertForbidden();
        $this->post(route('email.recovery.worker-stopped', $campaign), ['worker_stopped' => '1'])->assertForbidden();
        $this->post(route('email.recovery.recipient.review', ['campaign' => $campaign, 'recipient' => $recipient]), ['decision' => 'skip'])->assertForbidden();
        $this->post(route('email.recovery.resume', $campaign))->assertForbidden();
        $this->post(route('email.recovery.requeue', $campaign))->assertForbidden();
        $this->assertSame('sending', $campaign->fresh()->status);

        $this->actingAs($admin)->get(route('email.recovery.index'))->assertOk()->assertSeeText('Mixed recovery');
        $this->get(route('email.recovery.show', $campaign))->assertOk()
            ->assertSee(route('email.recovery.worker-stopped', $campaign));
        $this->post(route('email.recovery.worker-stopped', $campaign), ['worker_stopped' => '1'])->assertRedirect();
        $this->post(route('email.recovery.recipient.review', ['campaign' => $campaign, 'recipient' => $recipient]), ['decision' => 'skip'])->assertRedirect();
        $this->post(route('email.recovery.resume', $campaign))->assertRedirect(route('email.recovery.show', $campaign));
        $this->assertSame('scheduled', $campaign->fresh()->status);
        $this->assertSame('skipped', $recipient->fresh()->status);
        $this->get(route('email.recovery.show', $campaign))->assertOk()
            ->assertSee(route('email.recovery.requeue', $campaign));
        $this->post(route('email.recovery.requeue', $campaign))->assertRedirect(route('email.recovery.show', $campaign));
        Bus::assertDispatchedTimes(\App\Jobs\SendEmailCampaignJob::class, 2);
    }

    public function test_event_owner_can_mark_their_worker_stopped_for_review(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $role = $event->roles()->first() ?: Role::factory()->create();
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing',
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => 'sending',
        ]);
        $campaign->lists()->attach(app(EmailListService::class)->getEventList($event)->id);
        $params = ['subdomain' => $role->subdomain, 'hash' => \App\Utils\UrlUtils::encodeId($event->id), 'campaign' => $campaign];

        $this->actingAs($owner)->get(route('event.email.show', $params))
            ->assertOk()->assertSeeText('I verified that the original worker has stopped.');
        $this->post(route('event.email.worker-stopped', $params), ['worker_stopped' => '1'])
            ->assertRedirect(route('event.email.show', $params));
        $this->assertSame('failed', $campaign->fresh()->status);
    }

    public function test_global_email_user_cannot_view_event_campaign(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');
        $event = Event::factory()->create();
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing',
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => 'failed',
        ]);
        $campaign->lists()->attach(app(EmailListService::class)->getEventList($event)->id);

        $this->actingAs($admin)->get(route('email.campaigns.show', $campaign))->assertNotFound();
    }

    public function test_event_owner_can_review_their_campaign_recipient(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $role = $event->roles()->first() ?: Role::factory()->create();
        $list = app(EmailListService::class)->getEventList($event);
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing',
            'subject' => 'Test',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => 'failed',
        ]);
        $campaign->lists()->attach($list->id);
        $recipient = \App\Models\EmailCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'email' => 'unknown@example.com',
            'status' => 'unknown',
        ]);
        $params = ['subdomain' => $role->subdomain, 'hash' => \App\Utils\UrlUtils::encodeId($event->id), 'campaign' => $campaign];
        $this->actingAs($owner)->get(route('event.email.show', $params))
            ->assertOk()->assertSeeText('Confirmed not sent; retry on resume');
        $this->post(route('event.email.recipient.review', $params + ['recipient' => $recipient]), [
            'decision' => 'not_sent',
        ])->assertRedirect(route('event.email.show', $params));
        $this->assertSame('retry', $recipient->fresh()->status);
    }

    public function test_event_admin_can_access_event_email_pages(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $role = $event->roles()->first() ?: Role::factory()->create();

        $response = $this->actingAs($owner)->get(route('event.email.index', [
            'subdomain' => $role->subdomain,
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
        ]));

        $response->assertStatus(200);
    }

    public function test_public_subscribe_form_for_event_is_visible(): void
    {
        $event = Event::factory()->create();

        $response = $this->get(route('public.subscribe.event', [
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
        ]));

        $response->assertStatus(200);
        $response->assertSeeText('Stay in the loop for');
        $response->assertSeeText('Join the event mailing list for schedule updates and important announcements.');
    }

    public function test_failed_invitation_keeps_subscription_pending_and_shows_error(): void
    {
        config(['mail.disable_delivery' => false]);
        \Illuminate\Support\Facades\Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Transport failed'));
        $admin = $this->createManagerWithPermission('settings.manage');
        $list = app(EmailListService::class)->getGlobalList();

        $this->actingAs($admin)->post(route('email.subscribers.add'), [
            'email' => 'invite-failure@example.com',
            'list_id' => $list->id,
            'intent' => 'invite',
        ])->assertRedirect(route('email.subscribers.index'))->assertSessionHasErrors('invite');

        $subscriber = \App\Models\EmailSubscriber::query()->where('email', 'invite-failure@example.com')->firstOrFail();
        $this->assertDatabaseHas('email_subscriptions', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => \App\Models\EmailSubscription::STATUS_PENDING,
        ]);
        $this->get(route('email.subscribers.index'))->assertSeeText('The subscription remains pending.');
    }

    public function test_failed_event_invitation_keeps_subscription_pending_and_shows_error(): void
    {
        config(['mail.disable_delivery' => false]);
        \Illuminate\Support\Facades\Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Transport failed'));
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $role = $event->roles()->first() ?: Role::factory()->create();
        $params = ['subdomain' => $role->subdomain, 'hash' => \App\Utils\UrlUtils::encodeId($event->id)];

        $this->actingAs($owner)->post(route('event.email.subscribers.update', $params), [
            'action' => 'add',
            'email' => 'event-invite-failure@example.com',
            'intent' => 'invite',
        ])->assertRedirect(route('event.email.index', $params))->assertSessionHasErrors('invite');

        $subscriber = \App\Models\EmailSubscriber::query()->where('email', 'event-invite-failure@example.com')->firstOrFail();
        $this->assertDatabaseHas('email_subscriptions', [
            'subscriber_id' => $subscriber->id,
            'status' => \App\Models\EmailSubscription::STATUS_PENDING,
        ]);
        $this->get(route('event.email.index', $params))->assertSeeText('The subscription remains pending.');
    }

    public function test_api_invitation_remains_pending_when_delivery_is_disabled(): void
    {
        config(['mail.disable_delivery' => true]);
        \Illuminate\Support\Facades\Mail::fake();
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $list = app(EmailListService::class)->getEventList($event);
        $request = \Illuminate\Http\Request::create('/', 'POST', [
            'email' => 'api-invite@example.com',
            'intent' => 'invite',
        ]);
        $request->setUserResolver(fn () => $owner);

        $response = app(\App\Http\Controllers\Api\ApiEmailListController::class)->addSubscriber(
            $request,
            $list->id,
            app(\App\Services\Email\EmailSubscriptionService::class)
        );

        $this->assertSame(503, $response->getStatusCode());
        $subscriber = \App\Models\EmailSubscriber::query()->where('email', 'api-invite@example.com')->firstOrFail();
        $this->assertDatabaseHas('email_subscriptions', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => \App\Models\EmailSubscription::STATUS_PENDING,
        ]);
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_settings_mail_update_stores_mass_email_settings(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');

        $payload = [
            'mail_mailer' => 'smtp',
            'mail_host' => 'smtp.example.test',
            'mail_port' => 587,
            'mail_username' => 'user',
            'mail_password' => 'secret',
            'mail_encryption' => 'tls',
            'mail_from_address' => 'no-reply@example.test',
            'mail_from_name' => 'Planify',
            'mail_disable_delivery' => false,
            'mass_email_provider' => 'sendgrid',
            'mass_email_api_key' => 'sg-secret',
            'mass_email_sending_domain' => 'mail.example.test',
            'mass_email_webhook_secret' => 'whsec-secret',
            'mass_email_from_name' => 'Planify',
            'mass_email_from_email' => 'no-reply@example.test',
            'mass_email_reply_to' => 'reply@example.test',
            'mass_email_batch_size' => 250,
            'mass_email_rate_limit' => 1500,
            'mass_email_unsubscribe_footer' => 'Unsubscribe: {{unsubscribeUrl}} | {{physicalAddress}}',
            'mass_email_physical_address' => '123 Test St',
            'mass_email_retry_attempts' => 4,
            'mass_email_retry_backoff' => '60,300',
        ];

        $response = $this->actingAs($admin)->patch(route('settings.mail.update'), $payload);
        $response->assertRedirect(route('settings.email'));

        $stored = Setting::forGroup('mass_email');
        $this->assertSame('sendgrid', $stored['provider'] ?? null);
        $this->assertSame('sg-secret', $stored['api_key'] ?? null);
        $this->assertSame('mail.example.test', $stored['sending_domain'] ?? null);
        $this->assertSame('whsec-secret', $stored['webhook_secret'] ?? null);
        $this->assertSame('Planify', $stored['from_name'] ?? null);
        $this->assertSame('no-reply@example.test', $stored['from_email'] ?? null);
        $this->assertSame('reply@example.test', $stored['reply_to'] ?? null);
        $this->assertSame('250', $stored['batch_size'] ?? null);
        $this->assertSame('1500', $stored['rate_limit_per_minute'] ?? null);
        $this->assertSame('Unsubscribe: {{unsubscribeUrl}} | {{physicalAddress}}', $stored['unsubscribe_footer'] ?? null);
        $this->assertSame('123 Test St', $stored['physical_address'] ?? null);
        $this->assertSame('4', $stored['retry_attempts'] ?? null);
        $this->assertSame('60,300', $stored['retry_backoff_seconds'] ?? null);
    }

    public function test_admin_can_opt_out_subscriber(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');
        $subscriber = \App\Models\EmailSubscriber::query()->create(['email' => 'optout@example.com']);

        $response = $this->actingAs($admin)->patch(route('email.subscribers.update', ['subscriber' => $subscriber->id]), [
            'marketing_status' => 'opt_out',
            'list_id' => '',
            'list_status' => '',
        ]);

        $response->assertRedirect(route('email.subscribers.show', ['subscriber' => $subscriber->id]));
        $this->assertNotNull($subscriber->fresh()->marketing_unsubscribed_at);
    }

    public function test_admin_can_bulk_opt_out_subscribers(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');
        $subscriberOne = \App\Models\EmailSubscriber::query()->create(['email' => 'bulk1@example.com']);
        $subscriberTwo = \App\Models\EmailSubscriber::query()->create(['email' => 'bulk2@example.com']);

        $response = $this->actingAs($admin)->patch(route('email.subscribers.bulk'), [
            'subscriber_ids' => [$subscriberOne->id, $subscriberTwo->id],
            'action' => 'marketing',
            'marketing_status' => 'opt_out',
            'list_id' => '',
            'list_status' => '',
        ]);

        $response->assertRedirect(route('email.subscribers.index'));
        $this->assertNotNull($subscriberOne->fresh()->marketing_unsubscribed_at);
        $this->assertNotNull($subscriberTwo->fresh()->marketing_unsubscribed_at);
    }

    public function test_admin_can_bulk_update_list_status(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');
        $subscriber = \App\Models\EmailSubscriber::query()->create(['email' => 'listbulk@example.com']);
        $list = \App\Models\EmailList::query()->create([
            'type' => \App\Models\EmailList::TYPE_GLOBAL,
            'name' => 'Global Updates',
            'key' => 'GLOBAL_TEST',
        ]);

        \App\Models\EmailSubscription::query()->create([
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($admin)->patch(route('email.subscribers.bulk'), [
            'subscriber_ids' => [$subscriber->id],
            'action' => 'list',
            'marketing_status' => '',
            'list_id' => $list->id,
            'list_status' => 'subscribed',
        ]);

        $response->assertRedirect(route('email.subscribers.index'));
        $this->assertDatabaseHas('email_subscriptions', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => 'subscribed',
        ]);
    }

    public function test_admin_can_add_and_remove_subscriber_from_list(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');
        $list = \App\Models\EmailList::query()->create([
            'type' => \App\Models\EmailList::TYPE_GLOBAL,
            'name' => 'Global Updates',
            'key' => 'GLOBAL_TEST',
        ]);

        $response = $this->actingAs($admin)->post(route('email.subscribers.add'), [
            'email' => 'newlist@example.com',
            'first_name' => 'New',
            'last_name' => 'List',
            'list_id' => $list->id,
            'intent' => 'subscribe',
        ]);

        $response->assertRedirect(route('email.subscribers.index'));

        $subscriber = \App\Models\EmailSubscriber::query()->where('email', 'newlist@example.com')->first();
        $this->assertNotNull($subscriber);
        $this->assertDatabaseHas('email_subscriptions', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => 'subscribed',
        ]);

        $removeResponse = $this->actingAs($admin)->delete(route('email.subscribers.remove_list', [
            'subscriber' => $subscriber->id,
            'list' => $list->id,
        ]));

        $removeResponse->assertRedirect(route('email.subscribers.show', ['subscriber' => $subscriber->id]));
        $this->assertDatabaseMissing('email_subscriptions', [
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
        ]);
    }

    public function test_event_admin_can_add_and_remove_event_list_subscriber(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $role = Role::factory()->create();

        $list = app(EmailListService::class)->getEventList($event);

        $addResponse = $this->actingAs($owner)->post(route('event.email.subscribers.update', [
            'subdomain' => $role->subdomain,
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
        ]), [
            'action' => 'add',
            'email' => 'eventlist@example.com',
            'first_name' => 'Event',
            'last_name' => 'Subscriber',
            'intent' => 'subscribe',
        ]);

        $addResponse->assertRedirect(route('event.email.index', [
            'subdomain' => $role->subdomain,
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
        ]));

        $subscription = \App\Models\EmailSubscription::query()
            ->where('list_id', $list->id)
            ->whereHas('subscriber', function ($query) {
                $query->where('email', 'eventlist@example.com');
            })
            ->first();

        $this->assertNotNull($subscription);

        $removeResponse = $this->actingAs($owner)->post(route('event.email.subscribers.update', [
            'subdomain' => $role->subdomain,
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
        ]), [
            'action' => 'remove',
            'subscription_id' => $subscription->id,
        ]);

        $removeResponse->assertRedirect(route('event.email.index', [
            'subdomain' => $role->subdomain,
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
        ]));

        $this->assertDatabaseMissing('email_subscriptions', [
            'id' => $subscription->id,
        ]);
    }

    public function test_admin_can_manage_suppressions(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');

        $response = $this->actingAs($admin)->post(route('email.suppressions.store'), [
            'email' => 'suppressed@example.com',
            'reason' => 'manual',
        ]);

        $response->assertRedirect(route('email.suppressions.index'));
        $this->assertDatabaseHas('email_suppressions', [
            'email' => 'suppressed@example.com',
            'reason' => 'manual',
        ]);

        $suppression = \App\Models\EmailSuppression::query()->where('email', 'suppressed@example.com')->first();
        $this->assertNotNull($suppression);

        $deleteResponse = $this->actingAs($admin)->delete(route('email.suppressions.destroy', [
            'suppression' => $suppression->id,
        ]));

        $deleteResponse->assertRedirect(route('email.suppressions.index'));
        $this->assertDatabaseMissing('email_suppressions', [
            'id' => $suppression->id,
        ]);
    }

    public function test_admin_can_save_global_template_from_campaign(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');

        $response = $this->actingAs($admin)->post(route('email.store'), [
            'subject' => 'Template Subject',
            'from_name' => 'Planify',
            'from_email' => 'no-reply@example.test',
            'reply_to' => '',
            'email_type' => 'marketing',
            'content_markdown' => 'Hello {{firstName}}',
            'scheduled_at' => null,
            'action' => 'draft',
            'save_template' => true,
            'template_name' => 'Global Template',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('email_campaign_templates', [
            'name' => 'Global Template',
            'scope' => \App\Models\EmailCampaignTemplate::SCOPE_GLOBAL,
        ]);
    }

    public function test_future_web_campaigns_require_a_delayed_queue(): void
    {
        config(['queue.default' => 'sync']);
        $admin = $this->createManagerWithPermission('settings.manage');
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $role = Role::factory()->create();
        $payload = [
            'subject' => 'Scheduled',
            'from_name' => 'Planify',
            'from_email' => 'no-reply@example.test',
            'email_type' => 'marketing',
            'content_markdown' => 'Test',
            'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            'action' => 'send',
        ];

        $this->actingAs($admin)->post(route('email.store'), $payload)
            ->assertSessionHasErrors('scheduled_at');
        $this->actingAs($owner)->post(route('event.email.store', [
            'subdomain' => $role->subdomain,
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
        ]), $payload)->assertSessionHasErrors('scheduled_at');
        $this->assertDatabaseMissing('email_campaigns', ['subject' => 'Scheduled']);
    }

    public function test_api_schedule_dispatches_a_datetime_and_only_sends_draft_once(): void
    {
        Bus::fake();
        config(['queue.default' => 'database']);
        $admin = $this->createManagerWithPermission('settings.manage');
        $admin->forceFill(['api_key' => 'email-test-api-key'])->save();
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing',
            'subject' => 'API scheduled',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => 'draft',
        ]);
        $campaign->lists()->attach(app(EmailListService::class)->getGlobalList()->id);
        $scheduledAt = now()->addDay()->startOfSecond();
        $url = '/api/admin/campaigns/' . $campaign->id . '/send';

        $this->withHeader('X-API-Key', 'email-test-api-key')
            ->postJson($url, ['scheduled_at' => $scheduledAt->toIso8601String()])->assertOk();
        $this->withHeader('X-API-Key', 'email-test-api-key')
            ->postJson($url, ['scheduled_at' => $scheduledAt->toIso8601String()])->assertStatus(409);

        Bus::assertDispatchedTimes(\App\Jobs\SendEmailCampaignJob::class, 1);
        Bus::assertDispatched(\App\Jobs\SendEmailCampaignJob::class, function ($job) use ($scheduledAt) {
            return $job->delay instanceof \DateTimeInterface
                && $job->delay->getTimestamp() === $scheduledAt->getTimestamp();
        });
    }

    public function test_api_cannot_send_campaign_with_no_lists(): void
    {
        Bus::fake();
        $admin = $this->createManagerWithPermission('settings.manage');
        $admin->forceFill(['api_key' => 'email-test-api-key'])->save();
        $campaign = \App\Models\EmailCampaign::query()->create([
            'email_type' => 'marketing',
            'subject' => 'No list',
            'from_email' => 'from@example.com',
            'content_text' => 'Body',
            'status' => 'draft',
        ]);

        $this->withHeader('X-API-Key', 'email-test-api-key')
            ->postJson('/api/admin/campaigns/' . $campaign->id . '/send')->assertForbidden();
        Bus::assertNotDispatched(\App\Jobs\SendEmailCampaignJob::class);
        $this->assertSame('draft', $campaign->fresh()->status);
    }

    public function test_api_can_create_text_only_campaign_without_optional_fields(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');
        $admin->forceFill(['api_key' => 'email-test-api-key'])->save();
        $list = app(EmailListService::class)->getGlobalList();

        $this->withHeader('X-API-Key', 'email-test-api-key')->postJson('/api/admin/campaigns', [
            'subject' => 'Text only',
            'from_email' => 'from@example.com',
            'email_type' => 'marketing',
            'content_text' => 'Body',
            'list_ids' => [$list->id],
        ])->assertCreated()->assertJsonPath('data.content_text', 'Body');
    }

    public function test_null_queue_cannot_accept_a_campaign(): void
    {
        config(['queue.default' => 'null']);
        $admin = $this->createManagerWithPermission('settings.manage');

        $this->actingAs($admin)->post(route('email.store'), [
            'subject' => 'Discarded',
            'from_name' => 'Planify',
            'from_email' => 'from@example.com',
            'email_type' => 'marketing',
            'content_markdown' => 'Body',
            'action' => 'send',
        ])->assertSessionHasErrors('scheduled_at');
        $this->assertDatabaseMissing('email_campaigns', ['subject' => 'Discarded']);
    }

    public function test_event_admin_can_save_event_template_from_campaign(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $role = Role::factory()->create();

        $response = $this->actingAs($owner)->post(route('event.email.store', [
            'subdomain' => $role->subdomain,
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
        ]), [
            'subject' => 'Event Template',
            'from_name' => 'Planify',
            'from_email' => 'no-reply@example.test',
            'reply_to' => '',
            'email_type' => 'marketing',
            'content_markdown' => 'Hello {{firstName}}',
            'scheduled_at' => null,
            'action' => 'draft',
            'save_template' => true,
            'template_name' => 'Event Template',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('email_campaign_templates', [
            'name' => 'Event Template',
            'scope' => \App\Models\EmailCampaignTemplate::SCOPE_EVENT,
            'event_id' => $event->id,
        ]);
    }

    public function test_admin_can_export_subscribers(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');
        $list = \App\Models\EmailList::query()->create([
            'type' => \App\Models\EmailList::TYPE_GLOBAL,
            'name' => 'Global Updates',
            'key' => 'GLOBAL_EXPORT',
        ]);

        $subscriber = \App\Models\EmailSubscriber::query()->create(['email' => 'export@example.com']);
        \App\Models\EmailSubscription::query()->create([
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => 'subscribed',
        ]);

        $response = $this->actingAs($admin)->get(route('email.subscribers.export', ['format' => 'csv', 'list_id' => $list->id]));

        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
    }

    public function test_event_admin_can_export_event_subscribers(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->create(['user_id' => $owner->id]);
        $role = Role::factory()->create();

        $list = app(EmailListService::class)->getEventList($event);
        $subscriber = \App\Models\EmailSubscriber::query()->create(['email' => 'eventexport@example.com']);
        \App\Models\EmailSubscription::query()->create([
            'subscriber_id' => $subscriber->id,
            'list_id' => $list->id,
            'status' => 'subscribed',
        ]);

        $response = $this->actingAs($owner)->get(route('event.email.export', [
            'subdomain' => $role->subdomain,
            'hash' => \App\Utils\UrlUtils::encodeId($event->id),
            'format' => 'csv',
        ]));

        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
    }

    public function test_admin_can_validate_sendgrid_provider_settings(): void
    {
        Http::fake([
            'https://api.sendgrid.com/v3/scopes' => Http::response(['scopes' => []], 200),
            'https://api.sendgrid.com/v3/verified_senders' => Http::response([
                'results' => [
                    ['from_email' => 'no-reply@example.test'],
                ],
            ], 200),
        ]);

        $admin = $this->createManagerWithPermission('settings.manage');

        $response = $this->actingAs($admin)->post(route('settings.mail.mass_email.test'), [
            'mass_email_provider' => 'sendgrid',
            'mass_email_api_key' => 'sg-test-key',
            'mass_email_sending_domain' => '',
            'mass_email_webhook_secret' => '',
            'mass_email_webhook_public_key' => '',
            'mass_email_from_name' => 'Planify',
            'mass_email_from_email' => 'no-reply@example.test',
            'mass_email_reply_to' => '',
            'mass_email_batch_size' => 100,
            'mass_email_rate_limit' => 1000,
            'mass_email_unsubscribe_footer' => '',
            'mass_email_physical_address' => '',
            'mass_email_retry_attempts' => 3,
            'mass_email_retry_backoff' => '60,300',
            'mass_email_sendgrid_unsubscribe_group_id' => '',
        ]);

        $response->assertOk();
        $response->assertJson(['status' => 'success']);
    }

    public function test_admin_can_validate_mailgun_provider_settings(): void
    {
        Http::fake([
            'https://api.mailgun.net/v3/domains/example.test' => Http::response([
                'domain' => ['state' => 'active'],
            ], 200),
        ]);

        $admin = $this->createManagerWithPermission('settings.manage');

        $response = $this->actingAs($admin)->post(route('settings.mail.mass_email.test'), [
            'mass_email_provider' => 'mailgun',
            'mass_email_api_key' => 'mg-test-key',
            'mass_email_sending_domain' => 'example.test',
            'mass_email_webhook_secret' => 'whsec',
            'mass_email_webhook_public_key' => '',
            'mass_email_from_name' => 'Planify',
            'mass_email_from_email' => 'no-reply@example.test',
            'mass_email_reply_to' => '',
            'mass_email_batch_size' => 100,
            'mass_email_rate_limit' => 1000,
            'mass_email_unsubscribe_footer' => '',
            'mass_email_physical_address' => '',
            'mass_email_retry_attempts' => 3,
            'mass_email_retry_backoff' => '60,300',
            'mass_email_sendgrid_unsubscribe_group_id' => '',
        ]);

        $response->assertOk();
        $response->assertJson(['status' => 'success']);
    }

    public function test_admin_can_validate_mailchimp_provider_settings(): void
    {
        Http::fake([
            'https://mandrillapp.com/api/1.0/users/ping.json' => Http::response('PONG!', 200),
            'https://mandrillapp.com/api/1.0/senders/list.json' => Http::response([
                [
                    'email' => 'no-reply@example.test',
                    'domain' => 'example.test',
                    'status' => 'verified',
                ],
            ], 200),
        ]);

        $admin = $this->createManagerWithPermission('settings.manage');

        $response = $this->actingAs($admin)->post(route('settings.mail.mass_email.test'), [
            'mass_email_provider' => 'mailchimp',
            'mass_email_api_key' => 'mc-test-key',
            'mass_email_sending_domain' => '',
            'mass_email_webhook_secret' => '',
            'mass_email_webhook_public_key' => '',
            'mass_email_from_name' => 'Planify',
            'mass_email_from_email' => 'no-reply@example.test',
            'mass_email_reply_to' => '',
            'mass_email_batch_size' => 100,
            'mass_email_rate_limit' => 1000,
            'mass_email_unsubscribe_footer' => '',
            'mass_email_physical_address' => '',
            'mass_email_retry_attempts' => 3,
            'mass_email_retry_backoff' => '60,300',
            'mass_email_sendgrid_unsubscribe_group_id' => '',
        ]);

        $response->assertOk();
        $response->assertJson(['status' => 'success']);
    }

    public function test_settings_email_page_includes_provider_hints(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');

        $response = $this->actingAs($admin)->get(route('settings.email'));

        $response->assertStatus(200);
        $response->assertSeeText('Requires a SendGrid API key');
        $response->assertSeeText('Requires a Mailgun API key and verified sending domain.');
        $response->assertSeeText('Uses Mailchimp Transactional (Mandrill) API key.');
        $response->assertSeeText('Uses the configured SMTP mailer settings above.');
    }

    public function test_settings_email_page_contains_provider_visibility_flags(): void
    {
        $admin = $this->createManagerWithPermission('settings.manage');

        $response = $this->actingAs($admin)->get(route('settings.email'));

        $response->assertStatus(200);
        $response->assertSee('x-show="mailer === \'smtp\'"', false);
        $response->assertSee('x-show="massProvider !== \'laravel_mail\'"', false);
        $response->assertSee('x-show="massProvider === \'sendgrid\'"', false);
        $response->assertSee('x-show="massProvider === \'mailgun\'"', false);
    }

    protected function createManagerWithPermission(string $permissionKey): User
    {
        $permission = Permission::query()->firstOrCreate(
            ['key' => $permissionKey],
            ['description' => 'Test permission']
        );

        $role = SystemRole::query()->firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        $user = User::factory()->create();
        $user->systemRoles()->attach($role);

        app(AuthorizationService::class)->warmUserPermissions($user);

        return $user;
    }
}
