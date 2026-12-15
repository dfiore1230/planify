# iOS and Server Release Handoff

## Server beta Docker release

The test server must use the beta/pre-release Docker image; production installations must continue to use `latest` or their pinned production image.

To produce both the Docker image and the archive required by the web updater, run `.github/workflows/docker-publish.yml` with `channel=beta`, `build_docker=true`, `build_zip=true`, and `push=true`. The prerelease is published after the image build and points to the source revision used for the build.

Docker-only builds do not create an updater release. The previous `20261211-02b` archive was packaged from a different revision than its release tag; do not treat it as a verified release.

Release assets use Node 20 and `npm ci` with the committed lockfile. Docker builds the architecture-independent frontend once on the builder's native platform, sharing its output across AMD64 and ARM64 images. Dependency installation is cached separately from application resources.

Release builds set `PUPPETEER_SKIP_DOWNLOAD=true`: Chromium is not needed to compile frontend assets. Puppeteer browser downloads remain available to screenshot/test workflows. Install scripts stay enabled for dependencies such as esbuild, with foreground output and a 15-minute install limit so a stalled install fails visibly instead of consuming the six-hour job limit.

On `testevents.fior.es`, use Compose without a source/build fallback:

```bash
cd /path/to/planify-docker
export PLANIFY_IMAGE=ghcr.io/dfiore1230/planify:beta
docker compose pull
docker compose up -d --force-recreate
docker compose ps
docker compose logs --tail=200 app
```

If the package is private, authenticate the Docker host first:

```bash
docker login ghcr.io
export PLANIFY_IMAGE=ghcr.io/dfiore1230/planify:beta
docker compose pull
```

The container entrypoint runs `php artisan migrate --force` automatically during startup. Back up the database and validate migrations before recreating the container. Web-updater changes to application files inside a container do not persist when it is recreated; use the corresponding Docker image for persistent deployment.

Before iOS testing, verify:

   ```text
   /.well-known/planify.json
   /api/events
   /api/events/{encoded_event_id}/clone
   /api/events/{encoded_event_id}/owner
   /api/tickets/scan
   ```

The beta image must not be mapped to production Compose; keep production set to `:latest` or an immutable version tag.

Confirm ticket scan responses use `already_used`, `wrong_event`, and `individual_ticket_required`, and event responses include `owner_id` and `permissions`.

## iOS build

For account sign-in on iOS, deploy the matching server migrations
first and follow [Mobile account sign-in](mobile-authentication.md). Generic OIDC,
Google, and Apple each require provider-console configuration and server secrets
before their buttons appear.

A signed archive and App Store export IPA were created locally:

```text
/Users/dfiore/.copilot/session-state/7441e7ba-c0f5-46f1-ac11-789ba5d0bd74/ios-release/Planify.xcarchive
/Users/dfiore/.copilot/session-state/7441e7ba-c0f5-46f1-ac11-789ba5d0bd74/ios-release/export/Planify.ipa
```

To rebuild:

```bash
cd '/Users/dfiore/Documents/GitHub/planify'
xcodebuild archive \
  -project ios/Planify.xcodeproj \
  -scheme Planify \
  -configuration Release \
  -destination 'generic/platform=iOS' \
  -archivePath /tmp/Planify.xcarchive \
  -allowProvisioningUpdates \
  DEVELOPMENT_TEAM=7CN98TCSR8 \
  CODE_SIGN_STYLE=Automatic
```

Export for App Store Connect:

```bash
xcodebuild -exportArchive \
  -archivePath /tmp/Planify.xcarchive \
  -exportOptionsPlist '/Users/dfiore/.copilot/session-state/7441e7ba-c0f5-46f1-ac11-789ba5d0bd74/ios-release/export-options.plist' \
  -exportPath /tmp/Planify-export \
  -allowProvisioningUpdates
```

## Physical iPhone setup

1. Install the exported IPA or run the app from Xcode on the iPhone.
2. Enter `https://testevents.fior.es` and a test account API key.
3. Verify the Events screen loads.
4. Run the physical smoke test:
   - owner: edit, clone, delete, scan, transfer
   - admin collaborator: edit, clone, delete, scan
   - follower: view only
   - unrelated user: deny edit/delete/clone/scan
   - QR success, wrong event, duplicate, invalid payment, and refund states

## TestFlight

Upload the exported IPA through Xcode Organizer or Transporter using the signed-in Apple account. The signed archive and export predate subsequent changes. Rebuild them and complete the server-dependent smoke test before release.
