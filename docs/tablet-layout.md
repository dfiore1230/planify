# Tablet layouts

Planify keeps the existing tab bar on compact iOS widths and bottom navigation on Android phones. At regular iOS horizontal size classes, navigation becomes a sidebar with the selected section in a detail pane. On Android, windows at least 600 dp wide use a navigation rail; narrower windows keep bottom navigation. Android content is centered and capped at 1,200 dp on wide windows.

Navigation destinations continue to follow the server-provided permissions. The tablet navigation must not expose Venues or Tickets without resource-view permission, Reports without report-view permission, or management actions without resource-manage permission.

## Layout validation

- Automated iOS UI tests cover tablet sidebar presence and role-scoped destinations; run them against an iPad Simulator.
- The Android navigation breakpoint has a focused unit test at 599 dp and 600 dp.
- Verify on iPad and Android tablets in portrait and landscape, including a narrow/resized window where available. Check event, venue, ticket, report and settings flows, keyboard/form behavior, larger accessibility text, touch targets, and role-based visibility.
- Physical-device and Android emulator/device validation is still required; no tablet device testing is implied by a successful build or unit test.

## Automated coverage added

- Android tests assert the navigation rail switches on at 600 dp and below 600 dp
  keeps phone navigation.
- Android tests assert the wide-screen content region remains capped at 1,200 dp.
- iPad UI tests cover manager sidebar destinations and scanner role visibility in
  the existing iPad role fixtures.
