# iOS and Server Release Handoff

## Server beta Docker release

The test server must use the beta/pre-release Docker image; production installations must continue to use `latest` or their pinned production image.

The Docker image is built and published by `.github/workflows/docker-publish.yml` with `channel=beta`, `build_docker=true`, `build_zip=false`, and `push=true`.

Verified beta build:

- Workflow: https://github.com/dfiore1230/planify/actions/runs/48851425794
- Version: `20261211-02b`
- Image tag: `ghcr.io/dfiore1230/planify:beta`

Docker-only beta builds create both the image tag and a GitHub prerelease record. The web updater reads the latest prerelease record and will not be updated by Docker tags alone.

The beta prerelease `20261211-02b` includes `planify.zip`. The web updater can now fetch and validate that archive instead of reporting "Archive file not found."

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

The container entrypoint runs `php artisan migrate --force` automatically during startup. Do not replace or edit application files inside the running container.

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

Upload the exported IPA through Xcode Organizer or Transporter using the signed-in Apple account. The signed archive and export are ready; the server-dependent smoke test must pass first.
