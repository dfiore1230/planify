# Mobile account sign-in

iOS and Android use browser-based sign-in. Add an HTTPS Planify server,
choose **Sign In**, finish in the system browser, and return to the app. No password
or provider secret is stored by either app. Existing API-key connections continue
to work under the advanced settings.

The browser offers email/password and whichever providers the server has configured:
generic OpenID Connect, Google, and Apple.
Provider configuration is server-side; no native callback URL scheme is required.

## Server setup

Deploy the server and run its migrations before installing the updated apps.
Set `APP_URL` to the canonical public HTTPS origin. Apply configuration changes
using the installation's usual configuration-cache/restart process.

All SSO users must already have an active Planify account. First sign-in requires
a provider-verified email matching a verified Planify email. Subsequent sign-ins
use the stored provider issuer/subject identity, not email alone. SSO does not
create users, assign roles, or elevate permissions.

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

Create an OAuth **Web application** client, configure its consent screen/test users,
and register `https://YOUR-PLANIFY-HOST/mobile/callback/google`.

```dotenv
MOBILE_GOOGLE_CLIENT_ID=
MOBILE_GOOGLE_CLIENT_SECRET=
```

These are separate from the existing Google Calendar integration credentials.

### Apple

Enable Sign in with Apple for an Apple Developer App ID, create an associated
Services ID, verify the Planify domain, and register
`https://YOUR-PLANIFY-HOST/mobile/callback/apple` as its return URL.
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

Apple returns a cross-site POST. A **Continue** page restores the browser's
SameSite session before verifying the OAuth state. Do not remove that step.
For first-time matching, **Share My Email** must match the existing Planify account.
**Hide My Email** needs an existing verified Planify account with that relay address;
it is never silently linked to an unrelated address. Name/profile data from Apple
is not required.

## Device sessions

- The app generates a random verifier, sends only its SHA-256 challenge, opens the
  server authorization page, then polls with the verifier every three seconds.
- Requests expire after ten minutes. Browser approval displays the device name.
  SSO also requires explicit confirmation of the resulting account.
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

Run the mobile authentication/provider and event-scanner PHP tests and iOS auth
header/storage tests and Android unit tests. On the test server, verify
each configured provider with real credentials,
email/password, cancellation, timeout, relaunch persistence, account switching,
logout/revocation, and Scanner-only access. Provider-console setup and real
provider/device acceptance cannot be verified solely by mocked tests.
