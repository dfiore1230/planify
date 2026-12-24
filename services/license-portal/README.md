# Directory and administrator licensing

`services/compose.yml` runs the public event directory and a separate private
administrator portal as one Docker Compose deployment. The portal issues the
same installation- and organization-bound management licenses as the offline
issuer. It does not process payments or change existing licenses. Imported
licenses can be removed from an individual Planify installation, but cannot be
revoked centrally.

The portal has its own single administrator username and password. Sessions
expire after 30 minutes and end on restart. Failed sign-ins are limited across
the whole portal to five attempts per minute. There is no MFA or password reset
UI; protect this administrative endpoint with a VPN or an additional
identity-aware proxy and rate limits. Changing credentials requires replacing
the password hash and restarting the portal.

## Build and publish

The **Build Directory and Licensing** GitHub Actions workflow tests and builds
both images. On a push to `main` affecting these services, or a manual run on
`main`, it publishes multi-architecture `latest` and `sha-<commit>` tags:

- `ghcr.io/dfiore1230/planify-directory`
- `ghcr.io/dfiore1230/planify-licensing`

Pull requests build and test without publishing. The workflow and service files
must first be pushed to GitHub and the workflow must succeed; merely saving them
locally does not publish an image. If GHCR packages are private, authenticate
the Docker host with a GitHub account allowed to read them.

## Deploy on your own host

These steps use Linux, Docker Engine with Compose v2, and a checkout containing
`services/compose.yml`. Run commands on the Docker host. Choose another secure
path if `/secure/planify` is unsuitable. The host needs outbound access to GHCR
and to the trusted event feeds.

1. Choose persistent paths **outside the repository** for the signing key,
   password hash and issued-license directory. Back them up securely. The key
   now resides on the server: anyone who obtains it can issue licenses. Protect
   the host and backups, and encrypt storage at rest. The directory container
   has no access to the key or issued licenses.
2. Use the existing issuer private key if existing installations already trust
   its public key. Otherwise create a dedicated RSA key and public key using
   the commands in [organization licensing](../../docs/organization-licensing.md).
   Replacing a key prevents importing older unimported licenses. Never expose
   or commit the private key.
3. Pull the published portal image and generate a bcrypt password hash. Create
   `/secure/planify` first with access restricted to its administrator, and
   use Bash on a trusted terminal:

   ```bash
   umask 077
   docker pull ghcr.io/dfiore1230/planify-licensing:latest
   read -rs -p 'Portal password (14–72 bytes): ' password; echo
   printf '%s' "$password" | docker run --rm -i ghcr.io/dfiore1230/planify-licensing:latest hash-password > /secure/planify/admin-hash
   unset password
   ```

   Confirm the command succeeded and the hash file is nonempty before continuing.
   Use a unique, strong password. Restrict the hash file like a secret. The
   command is intended for a shell on the trusted server, not a shared terminal.
4. Create the issued-license directory. Both containers run as UID 10001.
   Ensure the portal's UID can read the key and hash and write to the directory;
   restrict access by other users. For example, on a dedicated Linux host, use
   owner UID 10001 and mode 600 for files and mode 700 for the data directory.
   Docker Desktop bind-mount ownership and permissions depend on the host.
5. Set the following in a Compose environment file kept outside the repository,
   replacing the example paths and feeds:

   ```dotenv
   LICENSE_ADMIN_USERNAME=admin
   LICENSE_ADMIN_HASH_PATH=/secure/planify/admin-hash
   LICENSE_PRIVATE_KEY_PATH=/secure/planify/license-private.pem
   LICENSE_DATA_PATH=/secure/planify/issued
   DIRECTORY_SOURCES=https://events.example.com/api/discovery/events
   ```

   `DIRECTORY_SOURCES` is optional but an empty list returns no events; add only
   trusted feeds as described in the [directory README](../event-directory/README.md).

6. From the repository root, pull the published images and start without
   building on the host:

   ```sh
   docker compose --env-file /secure/planify/services.env -f services/compose.yml pull
   docker compose --env-file /secure/planify/services.env -f services/compose.yml up -d --no-build
   docker compose --env-file /secure/planify/services.env -f services/compose.yml ps
   curl -sS -o /dev/null -w 'Directory health: %{http_code}\n' http://127.0.0.1:18080/health
   curl -sS -o /dev/null -w 'Portal page: %{http_code}\n' http://127.0.0.1:18081/
   ```

   Expect `204` for directory health and `200` for the portal page. Health
   confirms only that the directory runs, not that feeds are reachable. If a
   service fails, inspect its logs with `docker compose --env-file
   /secure/planify/services.env -f services/compose.yml logs --tail=100`.
   An empty `DIRECTORY_SOURCES` starts successfully but lists no events.

The directory listens on host `127.0.0.1:18080`; the licensing portal listens on
`127.0.0.1:18081`. The loopback ports must not be published directly to the
internet. Configure DNS and a trusted HTTPS reverse proxy: route
`directory.planifyproject.com` to port 18080 and a separate administrator-only
host such as `license.planifyproject.com` to port 18081. Host loopback is not
accessible as `127.0.0.1` from a separate proxy container; arrange a trusted
host connection or isolated network without making the portal public. Limit
portal access with a VPN or identity-aware proxy in addition to its login.
Use HTTPS even on a private network: portal session cookies require it. Disable
access logging of discovery query strings, which may contain coordinates.

After DNS, TLS and access protection are configured, verify
`https://directory.planifyproject.com/health` returns `204`, test an event
search against an enabled source, and sign in to the protected portal over
HTTPS. An instance must enable `EVENT_DISCOVERY_PUBLISHING_ENABLED=true` to
publish its eligible events.

For repeatable deployments, set `DIRECTORY_IMAGE` and `LICENSE_IMAGE` in the
environment file to matching `sha-<commit>` tags after a successful workflow.
To update, change both tags to a tested revision and repeat the pull and up
commands. A future AWS deployment also needs persistent encrypted storage,
secret management, HTTPS and private portal access; this Compose file does not
provision AWS infrastructure.

The portal stores each issued signed license in the configured data directory.
Back up this directory; it is the issuance history and permits downloading a
license again. It contains installation and organization identifiers, not
the private key. The portal does not verify that those IDs exist on a remote
installation. Confirm the details before issuing and deliver the file securely.
Configure each Planify installation with the matching public key and its stable
installation ID; import the signed license in its superadmin page or CLI as
documented in [organization licensing](../../docs/organization-licensing.md).

This deployment has not configured DNS, certificates, source feeds or remote
access for you. Validate the proxy and credentials before exposing either host.
