# Social sign-in and mobile account authentication

iOS and Android use browser-based sign-in. Add an HTTPS Planify server, choose
**Sign In**, finish in the system browser, approve the account in Planify, and
return to the app. No password or provider secret is stored by either app.
Existing API-key connections continue to work under the advanced settings.

The browser offers email/password and whichever providers the server has configured:
generic OpenID Connect, Google, and Apple on mobile. Web signup and login offer
Google and Apple. Provider configuration is server-side; no native callback URL
scheme is required.

## Server setup

Deploy the server and run its migrations before installing the updated apps.
Set `APP_URL` to the canonical public HTTPS origin. Apply configuration changes
using the installation's usual configuration-cache/restart process.

All provider callbacks require HTTPS and validate the provider's issuer, audience,
signature, expiry, state, and nonce. The server stores each provider's issuer and
subject as the stable account identity; email is never used to silently link
accounts.

On hosted Planify, a verified Google or Apple email can create a free attendee
account through web signup. Signup requires accepting the Terms of Service and
Privacy Policy first. New social accounts do not receive elevated roles. On
mobile, the new account remains pending until the person approves the account and
accepts the applicable terms in the browser; it is not activated just by
completing provider authentication. Generic OIDC is available for mobile
authentication, but does not create web social accounts.

If a provider returns an email already used by a Planify account, sign in with
that existing account first, verify its email, then open **Account settings** and
connect Google or Apple there. Linking requires that authenticated session and
the provider's verified identity. Matching email addresses alone never link
accounts. A provider identity already connected to another account is rejected.

### Generic OpenID Connect

Register a confidential web client with authorization-code support and S256 PKCE.
Configure:

```dotenv
OIDC_LABEL="Single sign-on"
OIDC_ISSUER=https://identity.example.com/realms/example
OIDC_CLIENT_ID=
OIDC_CLIENT_SECRET=
```

Register the exact redirect URI `https://YOUR-PLANIFY-HOST/mobile/callback/oidc`.
The issuer must publish discovery metadata and public signing keys over HTTPS,
and support `openid email`. RS256 and ES256 ID-token signatures are accepted.
Token authentication supports client-secret POST or Basic as advertised by discovery.

### Google

Create an OAuth **Web application** client and configure its consent screen/test
users. Register both redirect URIs:

```text
https://YOUR-PLANIFY-HOST/mobile/callback/google
https://YOUR-PLANIFY-HOST/auth/google/callback
```

```dotenv
MOBILE_GOOGLE_CLIENT_ID=
MOBILE_GOOGLE_CLIENT_SECRET=
```

These are separate from the existing Google Calendar integration credentials.

### Apple

Enable Sign in with Apple for an Apple Developer App ID, create an associated
Services ID, and verify the Planify domain. Register both return URLs:

```text
https://YOUR-PLANIFY-HOST/mobile/callback/apple
https://YOUR-PLANIFY-HOST/auth/apple/callback
```

Create a Sign in with Apple key and configure:

```dotenv
APPLE_SERVICE_ID=
APPLE_TEAM_ID=
APPLE_KEY_ID=
APPLE_PRIVATE_KEY=
```

Keep the `.p8` private key only in server secrets. `APPLE_PRIVATE_KEY` accepts
PEM content with literal `\n` line separators; never commit the key. The server
generates short-lived client assertions automatically.

Keep the `.p8` private key only in server secrets. Apple requires a signed client
assertion; the server generates short-lived assertions from these settings. Apple
returns a cross-site POST. A **Continue** page restores the browser's SameSite
session before verifying OAuth state. Do not remove that step.

For signup, Apple must return a verified email. **Share My Email** is recommended;
**Hide My Email** creates or links only the relay address Apple returns. If that
address belongs to another Planify account, sign in to that account and explicitly
connect Apple from Account settings. Apple may provide the person's name only on
the first authorization, so the email address is used as a fallback display name.

## Device sessions

- The app generates a random verifier, sends only its SHA-256 challenge, opens the
  server authorization page, then polls with the verifier every three seconds.
- Requests expire after ten minutes. Browser approval displays the device name.
  Provider authentication only selects the candidate account; explicit browser
  approval is still required before the device receives a session.
- Tokens are single-device, stored hashed on the server, expire after 30 days,
  and are held in iOS Keychain or Android encrypted storage.
- Sign Out revokes only the current device token, not browser sessions, other
  devices, or API keys. Password changes invalidate device tokens.
- Inactive/deleted users and current role/event permissions are checked on API
  requests. Expired/revoked tokens return the app to sign-in. Network failures
  during sign-out are shown rather than claiming successful server revocation.
- Signing in or out resets mobile navigation/data to avoid showing another
  account's cached event or purchaser data.
- Mobile navigation refreshes effective permissions on sign-in and resume. If
  permissions cannot be loaded, restricted controls stay hidden and Retry is
  shown. Older servers must be updated to supply permissions from `/api/auth/me`.
- The flow does not change the existing administrator browser login.

## Validation before rollout

Run `MobileIdentityProviderTest`, `MobileAuthenticationTest`, and the relevant
web authentication feature tests, along with iOS auth header/storage tests and
Android unit tests. On a test server, verify each configured provider with real
credentials, including new signup and consent, existing-account collision and
explicit linking, cancellation, timeout, relaunch persistence, account
switching, logout/revocation, and Scanner-only access. Provider-console setup
and real provider/device acceptance cannot be verified solely by mocked tests.
