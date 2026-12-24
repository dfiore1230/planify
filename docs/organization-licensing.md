# Organization licensing

## Approved policy

- Hosting: paid management features are organization entitlements.
- General users and attendees remain free.
- Billing providers: Stripe and Invoice Ninja.
- Initial term: yearly.
- Existing hosted organizations: convert from legacy Pro to Free.
- Expiration: grace period, then immediate removal of paid-feature access.
- Licenses can be signed by the separate offline issuer or by the administrator
  licensing portal, independent of any payment provider.
- Store presentations: purchases happen on the web. Mobile reflects server entitlements and does not implement IAP.

## Existing data

The existing `roles.plan_type`, `roles.plan_term`, and `roles.plan_expires` fields remain compatibility fields. New billing is server-authoritative through:

- `organization_subscriptions`
- `organization_entitlements`
- `billing_webhook_receipts`

The existing hosted Pro migration is explicit and does not run automatically on migration. It is executed through `OrganizationEntitlementService::convertExistingHostedOrganizationsToFree()` after the approved cutoff.

## Features

- `event_management`
- `payment_collection`
- `plugins`

Self-hosted installations receive all features regardless of hosted entitlement state.

## Offline license issuance

For the online administrator issuer bundled with the event directory, see
[`../services/license-portal/README.md`](../services/license-portal/README.md).
Online issuance keeps the private key on the server and therefore has a
different security model from the offline issuer below. Both produce the same
license format and use the same import flow.

The issuer is a separate cross-platform Python/Tk application in
`tools/license-issuer/issuer.py`. It runs on an administrator's own computer and
requires Python 3 with Tk and OpenSSL on its PATH. It does not contact Planify or
a payment provider. No issuer key is stored on the Planify server.

Create a dedicated RSA key pair **on the issuer machine**, outside the repository.
On Unix-like systems, first set `umask 077` in the shell; on Windows, restrict
the containing folder and key file to the issuer administrator:

```bash
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out license-private.pem
openssl pkey -in license-private.pem -pubout -out license-public.pem
```

The issuer currently accepts an unencrypted PEM key, so protect the private key
with filesystem permissions and encrypted storage; keep an offline backup. Anyone
holding it can issue licenses. Do not commit it, upload it to Planify, or share it
with customers. Protect the public key's configuration against unauthorized
changes. Key replacement invalidates previously issued *unimported* files; backed
up imported grants remain valid. There is no signing-key rotation protocol.

Give each hosted Planify installation a unique, stable, non-secret ID. Configure
`LICENSING_INSTALLATION_ID` and `LICENSING_PUBLIC_KEY` in its environment, with
the public PEM represented as a single value with literal `\n` line separators,
then reload the configuration and run the database migrations. Back up the
installation ID and database; changing the ID prevents importing licenses issued
for the old one.

1. A signed-in, verified, active **superadmin** opens **Settings > Organization licenses**
   in Planify and uses the search to find the organization's numeric ID. The
   page also shows the installation ID.
   Licenses is no longer a top-level sidebar item; the existing `/admin/licenses`
   address remains valid, and access remains restricted to superadmins.
   The page uses the shared administration navigation and light/dark appearance,
   with separate sections for importing, organization lookup, and license history.
2. On the issuer machine run `python3 tools/license-issuer/issuer.py` (on Windows,
   `py tools/license-issuer/issuer.py`). Choose the private PEM and enter both IDs.
   Enter the last valid UTC date or leave it blank for a perpetual license.
3. Carefully confirm the details and save the signed `.license` file. Issue
   another license to extend access. An expiration date grants access through
   the end of that UTC date.
4. Transfer the file to the authorized administrator. Paste its contents on the
   Organization licenses page, or run `php artisan license:import /path/to/file.license`
   on the Planify server. Both methods verify its signature, installation,
   organization and term before importing. Importing the same file twice is safe.

Each license grants the three management features. Multiple licenses can coexist:
access is granted while at least one valid license **or** a valid subscription
grants it. Billing webhooks and conversion to Free do not revoke issued licenses.
Superadmins can remove an imported license on the Organization licenses page.
Removal affects only that installation, takes effect on the next entitlement
check, and retains the license record. A valid signed license can be imported
again to restore it; this is not central revocation. Removing one license does
not affect other licenses or subscriptions. Self-hosted installations retain
their existing free-feature behavior.
Removing a licensed organization is blocked to preserve its license history. A
database administrator can still alter the database, and losing or restoring
the database can change stored grants; keep backups and restrict database access.

## Subscription lifecycle

1. Checkout creates/updates an organization subscription, independently of any offline license.
2. The provider webhook is signed, validated, and recorded once.
3. Active/trialing subscriptions grant all management features.
4. Past-due subscriptions retain access through a 14-day grace period.
5. Canceled subscriptions retain access through the paid period/grace end.
6. Expired subscriptions revoke all paid entitlements immediately after grace.

Repeated Stripe payment-failure and past-due updates do not extend an existing
grace period. A paid invoice restores the recorded subscription period when that
period is still in the future; otherwise a subscription update is needed to
establish the renewed end date. Stripe events can arrive out of order, so this
foundation still requires provider reconciliation before production billing.

## Webhook rules

- Stripe `customer.subscription.created/updated/deleted`
- Stripe `invoice.paid/payment_failed`
- Duplicate provider event IDs are ignored.
- Stripe subscription and invoice updates commit their receipt and database changes
  together, so failed processing can be retried. Other Stripe event types do not
  yet have this guarantee; reconcile failed ticket and account events before replay.
- Invoice Ninja integration uses the same receipt/entitlement model and must be provider-wired before production billing.
- Provider metadata must identify the organization role.

## Mobile policy

The mobile apps only display and enforce entitlements returned by the server. They do not sell paid subscriptions or collect digital content inside Apple/Google IAP. If a paid upgrade is offered in-app, it opens the web purchase flow.

## Event payment paywall

Paid ticket checkout is protected by the `payment_collection` organization entitlement. Enforcement is off by default and enabled with `LICENSING_ENFORCE_EVENT_PAYMENT=true` after migration and approval.

- Free ticket checkout remains available.
- Cash ticket checkout remains available.
- Existing paid sales remain visible.
- Refund, cancellation, reassign, and support actions remain available to authorized organizers.
- The paywall blocks only new paid checkout when enforcement is enabled and the organization lacks a valid entitlement.
- Web and API reservations evaluate the event's locked ticket prices after decoding
  and validating ticket IDs, before creating a sale.

## Plugin entitlement inventory

The server maintains a named plugin registry in
`config/plugin-entitlements.php`. The current inventory includes API access,
Google Calendar, Stripe Connect, Invoice Ninja, generic payment URLs, Apple
Wallet, Google Wallet, Squarespace and PayPal/Venmo.

The registry does not change paid/free behavior until product tiers are approved.
It records existing-customer preservation and marks deferred integrations. Hosted
plugin enforcement remains disabled by default with
`LICENSING_ENFORCE_PLUGINS=false`; unknown plugin keys are always denied only
when enforcement is enabled. Existing integrations and secrets are not revoked
automatically. Enablement must be paired with migration and end-to-end lifecycle
tests for each approved paid plugin.
