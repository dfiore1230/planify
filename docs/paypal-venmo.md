# PayPal and Venmo integration

**Status: deferred.** Tracked in [issue #598](https://github.com/dfiore1230/planify/issues/598).
No PayPal or Venmo integration is implemented as part of this document.

## Intended approach

- Use PayPal partner onboarding so each event owner connects their own PayPal
  business account and ticket payments settle to the intended seller.
- Support web checkout, the API, iOS, and Android. Keep existing Stripe and
  manual payment methods working.
- Offer Venmo only when PayPal reports it eligible. PayPal documents US
  merchants and buyers and USD as requirements; confirm current device,
  browser, account, and partner eligibility before rollout.

## Prerequisites

1. Apply for PayPal Complete Payments Platform partner access; the application
   has not yet been started. PayPal states that sandbox API testing can be
   performed before approval, but production access requires approval. Confirm
   the necessary account capabilities and onboarding configuration with PayPal.
2. Set up separate sandbox and production credentials and webhook endpoints
   using the deployment's secret-management process. Never commit credentials.
3. Verify PayPal's currently supported browser and native-app checkout and app
   switching flows. Do not assume Venmo works in an embedded webview.

## Work required when resumed

- Implement seller onboarding, consent, readiness checks, disconnection, and
  clear error handling. Associate each payment with the seller at purchase time
  so later ownership changes do not redirect refunds or reconciliation.
- Implement server-side order creation and capture with verified amounts,
  currency, and recipient. Treat browser or app redirects as navigation, not
  evidence of payment.
- Verify webhook authenticity and correlate events to the right seller and
  order. Handle duplicates, delays, retries, out-of-order events, refunds,
  disputes, failures, and reconciliation idempotently.
- Coordinate payment states with ticket reservation, expiry, cancellation,
  fulfillment, and inventory to prevent double fulfillment or overselling.
- Integrate the supported checkout and status experiences across all four
  clients, with permission checks and explicit unavailable states.
- Add automated coverage for onboarding, eligibility, authorization, payment,
  webhook, refund, inventory, and failure cases. Run sandbox end-to-end tests
  for supported clients before applying PayPal's production launch checklist.
- Document configuration, fees, operational recovery, and deployment before
  enabling the feature. Keep the separately deferred Squarespace work out of
  scope.

## References

- [PayPal platform getting started](https://developer.paypal.com/platforms/get-started/)
- [PayPal seller onboarding](https://developer.paypal.com/platforms/seller-onboarding/)
- [PayPal Venmo integration](https://developer.paypal.com/venmo)
