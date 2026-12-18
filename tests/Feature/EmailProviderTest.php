<?php

namespace Tests\Feature;

use App\Services\Email\EmailMessage;
use App\Services\Email\Providers\LaravelMailProvider;
use App\Services\Email\Providers\MailchimpProvider;
use App\Services\Email\Providers\MailgunProvider;
use App\Services\Email\Providers\SendGridProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EmailProviderTest extends TestCase
{
    public function test_laravel_mail_provider_sends_html_and_text_via_array_transport(): void
    {
        config(['mail.default' => 'array']);
        Mail::purge('array');
        $messages = $this->buildMessages();
        $messages[1]->html = null;
        $result = (new LaravelMailProvider())->sendBatch($messages);

        $this->assertSame(2, $result->acceptedCount, json_encode($result->details));
        $this->assertSame(0, $result->failedCount);
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(2, $sent);
        $this->assertSame('<p>Hello there</p>', $sent[0]->getOriginalMessage()->getHtmlBody());
        $this->assertSame('Hello there', $sent[0]->getOriginalMessage()->getTextBody());
        $this->assertNull($sent[1]->getOriginalMessage()->getHtmlBody());
        $this->assertSame('Hello there', $sent[1]->getOriginalMessage()->getTextBody());
        $this->assertSame('1', $sent[0]->getOriginalMessage()->getHeaders()->get('X-Test')->getBodyAsString());
    }

    public function test_sendgrid_batch_send_records_message_ids(): void
    {
        config(['mass_email.api_key' => 'sg-test-key']);

        Http::fake([
            'https://api.sendgrid.com/v3/mail/send' => Http::response('', 202, [
                'X-Message-Id' => 'sg-123',
            ]),
        ]);

        $provider = new SendGridProvider();
        $messages = $this->buildMessages();

        $result = $provider->sendBatch($messages);

        $this->assertSame(2, $result->acceptedCount);
        $this->assertSame(0, $result->failedCount);
        $this->assertSame('sg-123', $result->messageIds['a@example.com'] ?? null);
        $this->assertSame('sg-123', $result->messageIds['b@example.com'] ?? null);
    }

    public function test_sendgrid_sends_string_metadata_and_top_level_categories(): void
    {
        config(['mass_email.api_key' => 'sg-test-key']);
        Http::fake(['*' => Http::response('', 202)]);
        $messages = $this->buildMessages();
        foreach ($messages as $message) {
            $message->headers['X-Event-Id'] = null;
            $message->metadata['event_id'] = null;
        }

        $provider = new SendGridProvider();
        $provider->sendBatch([$messages[0]]);
        $provider->sendBatch($messages);

        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame(['marketing'], $request->data()['categories']);
            foreach ($request->data()['personalizations'] as $personalization) {
                $this->assertSame('1', $personalization['custom_args']['campaign_id']);
                $this->assertSame('2', $personalization['custom_args']['list_id']);
                $this->assertArrayNotHasKey('event_id', $personalization['custom_args']);
                $this->assertArrayNotHasKey('X-Event-Id', $personalization['headers']);
                $this->assertArrayNotHasKey('categories', $personalization);
            }
        }
    }

    public function test_mailgun_batch_send_records_message_ids(): void
    {
        config([
            'mass_email.api_key' => 'mg-test-key',
            'mass_email.sending_domain' => 'example.test',
        ]);

        Http::fake([
            'https://api.mailgun.net/v3/example.test/messages' => Http::response([
                'id' => 'mg-123',
            ], 200),
        ]);

        $provider = new MailgunProvider();
        $messages = $this->buildMessages();

        $result = $provider->sendBatch($messages);

        $this->assertSame(2, $result->acceptedCount);
        $this->assertSame(0, $result->failedCount);
        $this->assertSame('mg-123', $result->messageIds['a@example.com'] ?? null);
        $this->assertSame('mg-123', $result->messageIds['b@example.com'] ?? null);
    }

    public function test_mailchimp_batch_send_records_message_ids(): void
    {
        config(['mass_email.api_key' => 'mc-test-key']);

        Http::fake([
            'https://mandrillapp.com/api/1.0/messages/send.json' => Http::response([
                [
                    'email' => 'a@example.com',
                    'status' => 'sent',
                    '_id' => 'mc-1',
                ],
                [
                    'email' => 'b@example.com',
                    'status' => 'queued',
                    '_id' => 'mc-2',
                ],
            ], 200),
        ]);

        $provider = new MailchimpProvider();
        $messages = $this->buildMessages();

        $result = $provider->sendBatch($messages);

        $this->assertSame(2, $result->acceptedCount);
        $this->assertSame(0, $result->failedCount);
        $this->assertSame('mc-1', $result->messageIds['a@example.com'] ?? null);
        $this->assertSame('mc-2', $result->messageIds['b@example.com'] ?? null);
    }

    public function test_sendgrid_webhook_signature_rejects_invalid_signature(): void
    {
        config(['mass_email.webhook_public_key' => base64_encode('invalid-key')]);

        $request = Request::create('/webhooks/email-provider', 'POST', [
            [
                'event' => 'bounce',
                'email' => 'a@example.com',
            ],
        ]);
        $request->headers->set('X-Twilio-Email-Event-Webhook-Signature', 'invalid');
        $request->headers->set('X-Twilio-Email-Event-Webhook-Timestamp', '123456');

        $provider = new SendGridProvider();
        $this->expectException(HttpException::class);
        $provider->parseWebhook($request);
    }

    public function test_sendgrid_accepts_ecdsa_signature_and_rejects_modified_body(): void
    {
        $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($privateKey);
        $details = openssl_pkey_get_details($privateKey);
        $this->assertIsArray($details);
        config(['mass_email.webhook_public_key' => $details['key']]);

        $body = '[{"event":"bounce","type":"bounce","email":"a@example.com"},{"event":"bounce","type":"blocked","email":"b@example.com"},{"event":"deferred","email":"c@example.com"},{"event":"dropped","email":"d@example.com"}]';
        $timestamp = '1691000000';
        $this->assertTrue(openssl_sign($timestamp . $body, $signature, $privateKey, OPENSSL_ALGO_SHA256));
        $request = Request::create('/webhooks/email-provider', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $request->headers->set('X-Twilio-Email-Event-Webhook-Signature', base64_encode($signature));
        $request->headers->set('X-Twilio-Email-Event-Webhook-Timestamp', $timestamp);
        $provider = new SendGridProvider();
        $this->assertCount(1, $provider->parseWebhook($request)->bounces);
        $encodedKey = str_replace(["-----BEGIN PUBLIC KEY-----", "-----END PUBLIC KEY-----", "\n", "\r"], '', $details['key']);
        config(['mass_email.webhook_public_key' => $encodedKey]);
        $this->assertCount(1, $provider->parseWebhook($request)->bounces);

        $modified = Request::create('/webhooks/email-provider', 'POST', [], [], [], [], $body . ' ');
        $modified->headers->set('X-Twilio-Email-Event-Webhook-Signature', base64_encode($signature));
        $modified->headers->set('X-Twilio-Email-Event-Webhook-Timestamp', $timestamp);
        $this->expectException(HttpException::class);
        $provider->parseWebhook($modified);
    }

    public function test_sendgrid_webhook_reads_flat_metadata_and_global_unsubscribe(): void
    {
        $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($privateKey);
        $details = openssl_pkey_get_details($privateKey);
        config(['mass_email.webhook_public_key' => $details['key']]);
        $body = json_encode([
            ['event' => 'bounce', 'type' => 'bounce', 'email' => 'a@example.com', 'campaign_id' => '12'],
            ['event' => 'unsubscribe', 'email' => 'b@example.com', 'list_id' => '34'],
            ['event' => 'group_unsubscribe', 'email' => 'c@example.com', 'list_id' => '34'],
        ]);
        $timestamp = '1691000000';
        $this->assertTrue(openssl_sign($timestamp . $body, $signature, $privateKey, OPENSSL_ALGO_SHA256));
        $request = Request::create('/webhooks/email-provider', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $request->headers->set('X-Twilio-Email-Event-Webhook-Signature', base64_encode($signature));
        $request->headers->set('X-Twilio-Email-Event-Webhook-Timestamp', $timestamp);

        $result = (new SendGridProvider())->parseWebhook($request);
        $this->assertSame('12', $result->bounces[0]['campaign_id']);
        $this->assertSame('34', $result->unsubscribes[0]['list_id']);
        $this->assertTrue($result->unsubscribes[0]['unsubscribe_all']);
        $this->assertFalse($result->unsubscribes[1]['unsubscribe_all']);
    }

    public function test_webhooks_without_verification_configuration_are_rejected(): void
    {
        $request = Request::create('/webhooks/email-provider', 'POST');
        config([
            'mass_email.api_key' => '',
            'mass_email.webhook_secret' => '',
            'mass_email.webhook_public_key' => '',
        ]);

        foreach ([new LaravelMailProvider(), new MailgunProvider(), new MailchimpProvider(), new SendGridProvider()] as $provider) {
            try {
                $provider->parseWebhook($request);
                $this->fail('An unauthenticated webhook was accepted.');
            } catch (HttpException $exception) {
                $this->assertContains($exception->getStatusCode(), [401, 403]);
            }
        }
    }

    public function test_mailgun_webhook_signature_accepts_valid_signature(): void
    {
        config(['mass_email.webhook_secret' => 'mailgun-secret']);

        $payload = [
            'signature' => [
                'timestamp' => '1691000000',
                'token' => 'token-123',
                'signature' => hash_hmac('sha256', '1691000000token-123', 'mailgun-secret'),
            ],
            'event-data' => [
                'event' => 'bounced',
                'recipient' => 'bounced@example.com',
            ],
        ];

        $request = Request::create('/webhooks/email-provider', 'POST', $payload);

        $provider = new MailgunProvider();
        $result = $provider->parseWebhook($request);

        $this->assertCount(1, $result->bounces);
    }

    public function test_mailgun_temporary_failures_do_not_suppress_recipients(): void
    {
        config(['mass_email.webhook_secret' => 'mailgun-secret']);
        $request = Request::create('/webhooks/email-provider', 'POST', [
            'timestamp' => '1691000000',
            'token' => 'token-123',
            'signature' => hash_hmac('sha256', '1691000000token-123', 'mailgun-secret'),
            'items' => [
                ['event' => 'failed', 'severity' => 'temporary', 'recipient' => 'temporary@example.com'],
                ['event' => 'failed', 'severity' => 'permanent', 'recipient' => 'permanent@example.com'],
            ],
        ]);
        $result = (new MailgunProvider())->parseWebhook($request);
        $this->assertCount(1, $result->bounces);
        $this->assertSame('permanent@example.com', $result->bounces[0]['email']);
    }

    public function test_mailchimp_temporary_failures_do_not_suppress_recipients(): void
    {
        config(['mass_email.webhook_secret' => 'mandrill-secret']);
        $payload = ['mandrill_events' => json_encode([
            ['event' => 'soft_bounce', 'msg' => ['email' => 'temporary@example.com']],
            ['event' => 'defer', 'msg' => ['email' => 'deferred@example.com']],
            ['event' => 'hard_bounce', 'msg' => ['email' => 'permanent@example.com']],
        ])];
        $request = Request::create('https://example.test/webhooks/email-provider', 'POST', $payload);
        $request->headers->set('X-Mandrill-Signature', $this->buildMandrillSignature($request->url(), $payload, 'mandrill-secret'));
        $result = (new MailchimpProvider())->parseWebhook($request);
        $this->assertCount(1, $result->bounces);
        $this->assertSame('permanent@example.com', $result->bounces[0]['email']);
    }

    public function test_mailchimp_webhook_signature_accepts_valid_signature(): void
    {
        config(['mass_email.api_key' => 'different-api-key', 'mass_email.webhook_secret' => 'mandrill-secret']);

        $events = [[
            'event' => 'spam',
            'msg' => [
                'email' => 'spam@example.com',
                'metadata' => [
                    'campaign_id' => 10,
                ],
            ],
        ]];

        $payload = [
            'mandrill_events' => json_encode($events),
        ];

        $request = Request::create('https://example.test/webhooks/email-provider', 'POST', $payload);
        $signature = $this->buildMandrillSignature($request->url(), $payload, 'mandrill-secret');
        $request->headers->set('X-Mandrill-Signature', $signature);

        $provider = new MailchimpProvider();
        $result = $provider->parseWebhook($request);

        $this->assertCount(1, $result->complaints);
    }

    public function test_mailchimp_webhook_rejects_invalid_signature(): void
    {
        config(['mass_email.api_key' => 'different-api-key', 'mass_email.webhook_secret' => 'mandrill-secret']);
        $request = Request::create('https://example.test/webhooks/email-provider', 'POST', ['mandrill_events' => '[]']);
        $request->headers->set('X-Mandrill-Signature', 'invalid');

        $this->expectException(HttpException::class);
        (new MailchimpProvider())->parseWebhook($request);
    }

    public function test_mailchimp_rejects_array_events_not_covered_by_signature(): void
    {
        config(['mass_email.webhook_secret' => 'mandrill-secret']);
        $request = Request::create('https://example.test/webhooks/email-provider', 'POST', [
            'mandrill_events' => [['event' => 'spam', 'msg' => ['email' => 'victim@example.com']]],
        ]);
        $request->headers->set('X-Mandrill-Signature', base64_encode(hash_hmac('sha1', $request->url(), 'mandrill-secret', true)));

        $this->expectException(HttpException::class);
        (new MailchimpProvider())->parseWebhook($request);
    }

    public function test_provider_suppression_sync_hits_provider_endpoints(): void
    {
        Http::fake();

        config(['mass_email.api_key' => 'sg-test-key']);
        (new SendGridProvider())->syncSuppressions(['a@example.com'], 'complaint');

        config([
            'mass_email.api_key' => 'mg-test-key',
            'mass_email.sending_domain' => 'example.test',
        ]);
        (new MailgunProvider())->syncSuppressions(['b@example.com'], 'unsubscribe');

        config(['mass_email.api_key' => 'mc-test-key']);
        (new MailchimpProvider())->syncSuppressions(['c@example.com'], 'unsubscribe');

        Http::assertSentCount(3);
    }

    public function test_suppression_sync_logs_unsuccessful_responses(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        Log::spy();
        config(['mass_email.api_key' => 'test-key', 'mass_email.sending_domain' => 'example.test']);

        (new SendGridProvider())->syncSuppressions(['a@example.com'], 'bounce');
        (new MailgunProvider())->syncSuppressions(['b@example.com'], 'bounce');
        (new MailchimpProvider())->syncSuppressions(['c@example.com'], 'bounce');

        Log::shouldHaveReceived('warning')->times(3);
    }

    /**
     * @return array<int, EmailMessage>
     */
    private function buildMessages(): array
    {
        return [
            new EmailMessage(
                'a@example.com',
                'A User',
                'Hello',
                'from@example.com',
                'From Name',
                null,
                '<p>Hello there</p>',
                'Hello there',
                ['X-Test' => '1'],
                ['campaign_id' => 1, 'list_id' => 2, 'email_type' => 'marketing']
            ),
            new EmailMessage(
                'b@example.com',
                'B User',
                'Hello',
                'from@example.com',
                'From Name',
                null,
                '<p>Hello there</p>',
                'Hello there',
                ['X-Test' => '1'],
                ['campaign_id' => 1, 'list_id' => 2, 'email_type' => 'marketing']
            ),
        ];
    }

    private function buildMandrillSignature(string $url, array $params, string $key): string
    {
        ksort($params);
        $payload = $url;

        foreach ($params as $paramKey => $value) {
            if (is_scalar($value)) {
                $payload .= $paramKey . $value;
            }
        }

        $hash = hash_hmac('sha1', $payload, $key, true);

        return base64_encode($hash);
    }
}
