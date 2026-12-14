# iOS Release Checklist

## Completed in this session

- iOS deployment target is 16.0.
- Signed Debug and Release builds use team `7CN98TCSR8`.
- Unit tests passed on an iPhone 17 Pro physical device.
- UI tests are configured in the `PlanifyUITests` target and shared scheme.
- Onboarding accessibility identifiers were exercised on a physical iPhone; VoiceOver testing remains outstanding.
- Live valid/duplicate QR scanning passed. The full role-denial, payment, and wallet journeys remain unverified.
- Keychain storage and migration for session bearer tokens are implemented; validate migration on a signed device.
- `PrivacyInfo.xcprivacy` is included in the app and exported IPA.
- Camera usage description is present.
- A signed Release archive and App Store export IPA were created before later changes and must be rebuilt.

## Device smoke test

1. Configure a test server instance on the physical device.
2. Grant camera permission.
3. Run with owner, admin collaborator, follower, and unrelated accounts.
4. Verify:
   - owner can edit, clone, delete, scan, and transfer.
   - admin collaborator can edit, clone, delete, and scan but cannot transfer.
   - follower and unrelated users cannot edit, clone, delete, transfer, or scan.
   - assigned Scanner users can scan only their assigned events, with no edit/clone/delete/transfer actions or purchaser exports.
   - removing a scanner assignment or role, or disabling the account, revokes admission.
5. Scan individual entry QR codes for success, wrong event, duplicate, cancelled, refunded, and unpaid states.
6. Verify Apple Wallet and Google Wallet availability only for paid, active sales.

## Accessibility

1. Enable VoiceOver and navigate Events, Venues, Tickets, Settings, and onboarding.
2. Confirm form fields, buttons, alerts, and scanner controls announce useful labels.
3. Verify Dynamic Type at the largest text setting.
4. Verify camera-denied and network-error states remain readable and dismissible.

## App Store Connect

1. Confirm the app record and bundle ID `com.dfiore1230.Planify`.
2. Review collected data and disclosures against actual API/auth/storage behavior.
3. Complete privacy nutrition labels, age rating, support URL, privacy URL, export compliance, encryption, and contact fields.
4. Upload `Planify.ipa` through Xcode Organizer or a credentialed Transporter workflow.
5. Add release notes and screenshots for iPhone and iPad.
6. Submit to TestFlight internal testing first.
7. Add an external test group only after account, payment, wallet, and QR journeys pass.
8. Submit for App Review after TestFlight sign-off.

## Release blockers

Role-specific behavior and server integration still require end-to-end verification. Other blockers include remaining QR/payment/wallet journeys, App Store privacy/disclosure review, and TestFlight/App Review submission.

### Beta test findings

- Live event creation, enabling tickets, cloning configuration, and free checkout were exercised on the test server.
- Web scanning rejected an order code, admitted an individual ticket once, and rejected its duplicate.
- After deploying the scan-date fix, the user confirmed that a physical iPhone admitted the unused ticket once and rejected its duplicate. Reloading its web ticket confirmed that usage persisted.
- The deployed schedule now shows the correct calendar date. Checkout quantity changes enable and disable submission without JavaScript errors.
- Checkout without a date query offered five tickets when only three remained. Local fixes use the event-local occurrence date for display, availability validation, and sale creation; these need deployment. Isolated tests cover over-capacity rejection in individual/combined modes and dates across UTC midnight.
- The bulk-use dialog lost its form scope because it was outside a table cell. The local markup fix passed a browser-only preview: both selection modes worked, with no JavaScript errors and no admission submitted. Deployment and submission checks remain outstanding.
- Four simulated iPhone error-state checks passed across the initial run and retry; camera-denied and not-found checks required retry after notification/timing failures. This does not establish live role-denial or the remaining QR journeys.
- Live web scan requests rejected an entry presented against the wrong event without changing usage. Scanning one entry from a two-ticket order left one used and one unused. Cancelling that disposable order restored availability from three to five; its remaining entry was then rejected as cancelled.
- The group-level "Used" label currently means that at least one entry was used, even when another entry remains unused. A clearer partial-use label remains a UX follow-up; admission state was checked individually.
- A dedicated Scanner system role and per-event assignments are local and need deployment. Real-middleware tests exercise the approved event-level policy and restricted scanner access. Three disposable live accounts were prepared with passwords deferred and no resource selections; the scanner account still needs its role and event assignment after deployment. Live sign-in and mobile role checks remain outstanding.
- The web scanner's "Scan Another Ticket" control now uses Vue's click binding. An intercepted browser preview verified that it clears the result and reinitializes scanning; the camera and admission response were stubbed, so this is not another physical-camera result.
