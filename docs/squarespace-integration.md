# Squarespace integration requirements

**Status: deferred and planning only.** Issues #581 through #584 remain blocked
until feasibility, security, and product approval is complete. This document
does not enable an integration or production connection.

## Current evidence

Squarespace publishes Commerce APIs for orders, transactions, inventory,
products, discounts, contacts, analytics, and webhooks. Authentication uses
merchant-created API keys or registered OAuth clients; API keys never expire
while the merchant site remains active. API keys can only access the website
that owns them.

The current official documentation establishes that:

- Orders can be read, imported from third-party channels, fulfilled, and
  included in lifecycle updates.
- Transactions can expose payment and refund records, gateway errors, and
  partial-refund detail. Refunds initiated outside Squarespace are not exposed.
- Inventory can be read or adjusted for tracked physical and service products,
  but some product and variant metadata is unavailable.
- Custom applications require Squarespace Commerce Advanced. OAuth requires
  registration and can only be used by approved commercial integrations.
- Hosted checkout, merchant account selection, connected seller payouts, and
  tax responsibilities are not established by the Commerce APIs alone.

Official references:

- [Commerce APIs overview](https://developers.squarespace.com/commerce-apis/overview)
- [Authentication and permissions](https://developers.squarespace.com/commerce-apis/authentication-and-permissions)
- [Orders API overview](https://developers.squarespace.com/commerce-apis/orders-overview)
- [Transactions API overview](https://developers.squarespace.com/commerce-apis/transactions-overview)
- [Inventory API overview](https://developers.squarespace.com/commerce-apis/inventory-overview)

## Architecture options

### Option A: Planify checkout with Squarespace order import

Planify remains the system of record for event, ticket, inventory, buyer, and
wallet data. Planify creates the sale and checkout. Squarespace receives an
imported order only after its payment state is verified.

Use this only for reconciliation/import. It does not by itself satisfy
host-connected payment routing. The host still needs Planify to connect a
supported processor, and each transaction must preserve the event owner/host
association.

Potential benefits are a consistent Planify payment and ticket lifecycle.
Open risks are duplicate imports, payment-state timing, inventory disagreement,
refund direction, and whether all required customer and ticket fields can be
represented by Squarespace orders.

### Option B: Squarespace-native checkout

Squarespace remains the checkout and order system. Planify consumes orders,
transactions, inventory, and webhook updates, then creates or reconciles
Planify tickets.

This is not currently verifiable as host-connected marketplace checkout. A
Squarespace merchant site controls the checkout and payment gateway, while the
Planify integration supplies authorization and synchronization. The result must
prove that every event host's own account receives settlement rather than a
platform account.

Potential benefits are native Squarespace payment, tax, and order behavior.
Open risks include plan/merchant eligibility, limited checkout customization,
disconnect recovery, product/variant mapping, refund coverage, and cross-account
tenant isolation.

## Requirements matrix

| Area | Required behavior | Current conclusion |
| --- | --- | --- |
| Merchant onboarding | Owner/collaborator-scoped connect, test, disconnect, and reconnect | Open |
| Supported plans | Approved Commerce Advanced/API or Extension/OAuth route | Open |
| Host payouts | Settlement to the event host's own account | Unsupported or unverified |
| Event mapping | One owner; collaborators use permissions; stable external IDs | Design required |
| Ticket mapping | Product/variant/SKU mapping, date, currency, price, and capacity | Design required |
| Inventory | Tracked capacity with contention and overselling prevention | API available; mapping unknown |
| Checkout | Branded desktop/mobile flow with disclosures and eligible methods | Open |
| Orders | Idempotent create/update, order identity, buyer and ticket mapping | Partially documented |
| Payments | Captures, pending/failed states, gateway errors, actual fee handling | Readable but not a checkout control |
| Refunds | Full/partial, Stripe/Squarespace and manual source reconciliation | Partial coverage only |
| Webhooks | Signed/reliable lifecycle updates and replay recovery | Available; test exact delivery |
| Disconnection | No silent fallback or accidental cross-tenant sync | Open |
| Retention/privacy | Minimize customer data and document deletion/export | Open |
| Auditability | Stable audit records and operator-visible reconciliation | Open |
| Rollback | Preserve existing embed and checkout behavior | Required |

## Required lifecycle decisions

For every order state, the implementation will need to define:

- System of record.
- External ID and idempotency key.
- Host/seller and event owner snapshot.
- Buyer, ticket, date, currency, and capacity mapping.
- Capture, partial capture, failure, cancellation, and refund behavior.
- Whether inventory reserves at checkout or only after verified payment.
- Release behavior for expired or abandoned reservations.
- Retry, replay, late, duplicate, and out-of-order webhook behavior.
- Reconciliation when the API, webhook, and local database disagree.
- Operator visibility and manual recovery.

## Merchant and buyer journeys

The approved implementation must cover:

1. An authorized host connects or approves the Squarespace site.
2. Planify verifies plan, API/OAuth permissions, site identity, and payout
   gateway readiness.
3. The event owner selects or confirms the host account/site.
4. A buyer sees Planify/Squarespace branding and payment disclosures.
5. Checkout creates the platform reservation and immutable transaction intent.
6. A verified payment/capture state creates or reconciles the ticket sale.
7. The order, inventory, transaction, webhook, and refund records reconcile.
8. Disconnection blocks new collection while preserving existing sales,
   refunds, audit history, and support actions.

## Security and operations requirements

- Store credentials outside source code and rotate where permitted.
- Use OAuth least privilege or API keys only for explicit merchant sites.
- Verify webhook authenticity and reject unknown/replayed subscriptions.
- Isolate merchant, site, event, and host account data.
- Minimize customer PII and define retention/export/deletion behavior.
- Log operation IDs and masked identifiers only; never log secrets or ticket QR
  secrets.
- Reconcile against Transactions and Orders rather than redirect success alone.
- Add dead-letter visibility, retries, and operator escalation.
- Preserve role and ownership authorization on every connection and sync action.

## Decision and approval gates

Implementation is blocked until the following are verified or explicitly
accepted:

- A test Squarespace merchant site and supported plan.
- Which OAuth/API route is available for the commercial integration.
- Whether host-selected or separate-account settlement is technically possible.
- The current payment gateway and payout responsibilities.
- Supported product/variant fields for event tickets and dates.
- Current webhook coverage and payment-plan behavior.
- Refund coverage for refunds initiated in every supported system.
- Tax, fee, merchant-of-record, privacy, and customer disclosure ownership.

## Recommended next step

Do not begin code or activation. First obtain a test merchant site and official
account review, document a reproducible capability matrix, and approve the
architecture. #584 covers checkout feasibility, #583 covers synchronization,
and #582 covers onboarding, security, and launch.
