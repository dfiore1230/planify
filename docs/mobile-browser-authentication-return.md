# Mobile browser authentication return

## Callback

Mobile sign-in continues to use the existing PKCE-style challenge/verifier and 10-minute polling flow. After successful browser authorization, the server can return the browser to the app with:

```text
planify://auth/complete?id=<mobile_request_id>
```

The callback contains only the request identifier, never the mobile token or verifier. The app continues polling the exchange endpoint until it receives the issued session.

## Platform binding

The mobile sign-in start request sends an allowlisted `platform` value:

- `ios`
- `android`

Arbitrary redirect URLs are rejected. Existing callers without a platform continue to use web-only completion.

## Fallback

- If the app is absent, the browser remains on the completion page with a visible return link.
- If the callback is cancelled or not handled, the browser page remains usable and asks the user to close it.
- Expired or already completed requests return HTTP 410.
- The app polling loop expires after ten minutes.

## Apple browser constraints

Apple browser POST callbacks continue through the same-origin mobile-Apple intermediate page before approval. The callback redirect does not expose credentials or session tokens.
