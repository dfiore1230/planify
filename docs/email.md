# Email integration

Planify has separate configuration paths for transactional notifications and
campaign email. This is an inventory of the current implementation, not a
claim that any provider or deployment has been verified for production.

## Transactional email

Notifications for events, tickets, account verification and related workflows
use Laravel mail. Configure the mail transport and sender in the email settings
or with the `MAIL_*` variables in `.env.example` and `config/mail.php`. Saved
database settings can override the runtime configuration. Notification templates
are defined in `config/mail_templates.php` and can be customized in settings.
Some notification paths respect the delivery-disable setting; do not assume it
blocks every possible email or campaign without testing the specific path.

The settings test-email action sends to the signed-in user's email address.
Use it only with an authorized test inbox and transport.

## Campaign email

Campaign delivery uses `MASS_EMAIL_PROVIDER`, defaulting to `laravel_mail`.
The other implemented providers are `sendgrid`, `mailgun` and `mailchimp`
(Mailchimp Transactional/Mandrill). The Laravel provider uses the configured
Laravel mailer; the others use their provider APIs. Campaign settings saved in
the database can override `config/mass_email.php`, which lists the environment
variables and defaults for credentials, sender, batching and unsubscribe links.
The Mailgun implementation uses the US API endpoint.

Campaigns target lists, filter marketing opt-outs and suppressions, render
per-recipient content and add unsubscribe links to marketing messages. A queued
job sends each recipient separately and records counts. A queue worker is required when using an
asynchronous queue; the synchronous queue runs the job in the request process.
Marketing and list opt-outs are enforced locally; they are not copied to
provider-wide suppression lists, which could also block transactional mail or
messages for other lists.
Eligibility is checked again immediately before a provider attempt, although an
opt-out racing an already-started provider request cannot recall that message.
Rate limiting is per campaign worker, not a provider-wide limit across campaigns.
Configure queue worker timeouts and retry-after settings for campaign size and
provider latency; a terminated worker needs manual reconciliation.
Future campaigns require a queue that supports delayed jobs; requests are
rejected for the synchronous queue. A null queue cannot send campaigns.
If queue dispatch fails or the process exits between scheduling and enqueueing,
the campaign can remain scheduled without a queued job. An authorized sender
can use **Requeue scheduled campaign** without changing its scheduled time.
Duplicate queued copies do not resend the campaign: only one can atomically
claim its scheduled status. A campaign already sending or completed cannot be
requeued this way.
Provider acceptance is not proof of inbox delivery. Provider validation in
settings is not an end-to-end delivery test.
When double opt-in is enabled, a failed or disabled confirmation email leaves
the subscription pending; it does not count as consent.

The webhook endpoint is `POST /webhooks/email-provider`. Provider events can
update suppressions, unsubscribes and campaign recipient records.

### Webhook migration

These authentication changes are not deployed automatically. Before deploying
them, configure and test the active provider in a non-production environment:

- **SendGrid:** enable Signed Event Webhook and set its public verification key
  in the email settings or `MASS_EMAIL_WEBHOOK_PUBLIC_KEY`. Verification requires
  OpenSSL and uses ECDSA over the timestamp and raw request body. Global
  unsubscribe events opt the subscriber out of marketing across all lists.
- **Mailgun:** set the webhook signing key (not the API key) in the email
  settings or `MASS_EMAIL_WEBHOOK_SECRET`. Event webhook JSON and top-level
  signature fields are supported. Verified token hashes are retained to reject
  replays.
- **Mailchimp Transactional:** configure the webhook's authentication key as
  the webhook signing secret; this is distinct from the sending API key.
  Signature verification uses the request URL, so the public HTTPS URL and
  trusted proxy configuration must match the provider's configured URL.
- **Laravel mail:** no authenticated webhook protocol is implemented; webhook
  requests are rejected. SMTP campaign delivery itself is unchanged.

Run the email webhook receipts migration before accepting webhooks for any
API provider. Receipts and event effects are committed in the same transaction:
failed processing rolls back its receipts so a provider retry can succeed.
SendGrid events are deduplicated by `sg_event_id`, or by normalized event content
when the ID is absent. Mailchimp events are deduplicated by normalized event
content, including their original event timestamp and message details, even
when rebundled into another batch. Mailchimp accepts its signed scalar
`mandrill_events` form field, not unsigned nested arrays.
The receipt table grows with webhook traffic; do not clear it without replacing
this protection. These receipts prevent repeated effects from recorded events,
not out-of-order delivery of distinct events.

Missing or invalid provider signatures are rejected rather than processed.
Missing verification configuration also rejects requests. Existing unsigned
integrations will therefore stop updating delivery and unsubscribe state until
they are configured. Do not remove network protections without independently
verifying provider delivery and the remaining limitations below.

## Permissions and recovery

- `email.view` grants read access to global email pages, not mutation access.
- `email.send` also grants global campaign creation, sending and recovery.
- Administrators and `email.manage` users can change global subscriber
  preferences, list membership, templates and suppressions. Send-only and
  view-only users cannot perform those management actions.
- Event recovery remains restricted to that event's authorized editors and
  campaigns whose lists all belong to that event.
- Administrators can open **Email > Campaign Recovery** (`/email/recovery`) for
  all scopes, including API-created campaigns spanning several events or both
  global and event lists. Non-administrators cannot access this cross-scope
  page or its actions. Review, worker-stop confirmation, resume and requeue
  actions are audited.

## Delivery limits and deployment validation

- Repeated bounce notifications for an already-recorded recipient do not increase
  the bounce count again. Concurrent database behavior still requires validation
  against the deployment's database engine. Mailgun's signature covers the timestamp and token, not the
  event body. Evaluate replay protection and Mailgun's TLS client authentication
  before trusting internet-facing events.
- If provider acceptance is uncertain, the campaign stops with an `unknown`
  recipient for manual review and does not automatically retry it. On a stopped
  campaign, an authorized sender can mark an unknown recipient accepted,
  confirmed not sent (eligible for retry), or skipped, then explicitly resume.
  Check the provider before deciding: retrying an accepted message can duplicate
  it. A reviewed recipient no longer eligible for the campaign remains marked
  `retry` and must be explicitly skipped before completion.
  Statistics on a stopped campaign cover only recipients processed so far.
  Counts are refreshed on processing failure, worker-stop confirmation, manual
  review and provider bounce/complaint updates. Acceptance remains counted when
  an accepted recipient later bounces or complains; it is not delivery.
  Older recipient records created before this change can incorrectly say accepted
  and need independent provider verification.
- A campaign is claimed once before sending. If a worker is forcibly terminated,
  it may remain `sending`. After independently confirming the original worker
  has stopped, an authorized sender can mark it stopped for review on its
  campaign page. This does not stop a worker: doing it while the worker is
  running can cause duplicate emails. Review every uncertain delivery before
  explicitly resuming. Before
  deploying this change, drain and stop old campaign workers and reconcile
  existing `sending` campaigns; older queued jobs used a different claim rule.
- A webhook can race a manual review or retry; confirm the provider's final
  outcome before marking a recipient not sent. Exactly-once delivery is not
  guaranteed.
- Temporary failures do not create permanent local bounce suppressions. Other
  unclassified provider failures require separate operational review. Provider
  suppression sync is not performed by campaign jobs; existing provider-side
  suppressions must be reviewed separately.
- Automated tests use fake providers or HTTP responses, a real in-memory Laravel
  array mail transport, and the database queue backed by disposable SQLite.
  The queue regression checks preserve a future schedule, execute two queued
  copies, and verify that the provider is called only once. They do not
  establish real sender verification, deliverability, webhook authenticity,
  queue operation or production configuration.

## Safe automated checks

Use an isolated test checkout with dependencies installed, an explicitly
disposable in-memory SQLite database, an array mailer and a test-only application
key. Never point `RefreshDatabase` tests at a real database. For example, set
`APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`,
`MAIL_MAILER=array`, `QUEUE_CONNECTION=sync`, and `APP_KEY` to a disposable
test key, then run:

```sh
php artisan test --filter 'EmailProviderTest|EmailUiTest|MassEmailTest|EventNotificationSettingsTest|EventDeletionNotificationTest'
```

Before an external rollout, run the read-only deployment prerequisite check:

```sh
php artisan email:deployment-check
```

The command does not send mail or call a provider. It reports missing receipt
and statistics tables, duplicate campaign statistics, campaigns still in
`sending`, unsupported or missing provider credentials, unsafe synchronous/null
queues, and disabled transactional delivery. It is not a DNS or live-delivery
check.

Separately, with authorization and a non-production provider account, verify a
test message to an owned inbox, subscription confirmation, unsubscribe behavior,
queue processing and signed webhook delivery. Do not use real subscriber lists
or send a campaign as part of routine automated tests.

## Recommendation and sign-off

Keep the current Laravel transport for transactional email until an authorized
test inbox confirms delivery, rather than switching providers as part of the
audit. If campaign volume warrants an API provider, start with a non-production
SendGrid account and signed, body-authenticated webhooks. Mailchimp Transactional
is also implemented with signed event content. Mailgun requires an additional
review of transport authentication because its webhook HMAC does not sign the
event body. Sender syntax checks are not provider-domain verification.

Before production sign-off:

1. Use a disposable provider account and owned inbox to verify transactional
   messages, campaign HTML/text, confirmation, unsubscribe and signed callbacks.
2. Verify DNS/domain authentication and sender permissions in that provider.
3. Run workers against the intended database and queue backend; verify parallel
   claims, worker timeouts/retry-after, webhook concurrency and restart recovery.
   The local database-queue test uses SQLite, not MySQL row locks.
4. Inspect existing statistics for duplicate campaign rows before rollout.
   The new unique-statistics migration enforces one statistics row per campaign,
   but refuses to run while historical duplicates exist rather than deleting
   them or guessing which delivered counts to retain. Reconcile those rows
   first. Updated code also serializes updates through a campaign-row lock.
5. Apply the receipts and unique-statistics migrations, configure webhook authentication, stop old
   workers and reconcile any campaigns already sending before starting new
   workers. Do not blindly retry historical uncertain deliveries.

No live email, production migration or deployment is part of the automated
audit. External delivery and deployment sign-off are separate from completing
the inventory, documentation and local regression work.
