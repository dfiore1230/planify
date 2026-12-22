# Mobile look and feel

## Approved direction

Planify mobile uses a native-first visual direction:

- Follow iOS and Android platform conventions rather than copying one platform's design onto the other.
- Use organization branding for primary actions and accents, while retaining readable platform system colors for text and backgrounds.
- Preserve role-specific navigation and workflows.
- Use a consistent hierarchy for titles, metadata, actions, loading states, empty states, and errors.

## Prioritized screen inventory

1. Events, venues, and tickets
   - Standardized list cards, loading, retry, and empty states.
   - Keep primary add/create actions visually distinct and role-gated.
   - Preserve existing navigation, search, refund, delete, scan, and ticket actions.
2. Event, venue, and ticket details
   - Use clear section hierarchy and platform-native controls.
   - Keep destructive and financial actions separate and explicit.
3. Settings and onboarding
   - Improve server/account grouping and recovery guidance.
   - Keep advanced API-key configuration clearly secondary.
4. Reports
   - Continue using the reporting hierarchy established for charts and filters.
5. Accessibility and device verification
   - Support dynamic type, VoiceOver/TalkBack, 44-point/48-dp touch targets, and high-contrast states.
   - Verify phone and tablet portrait/landscape behavior.

## Implemented foundation

The mobile Events screen offers a local Compact or Editorial layout in Appearance.
Compact remains the default; Editorial adds a more spacious, typography-led
event list with event flyer images where available. It highlights the earliest
ongoing or upcoming non-archived event with a known start time and keeps the
full list below. The highlight updates approximately once per minute while the
screen is active.
The selection does not change event data or permissions.
On Android, dark mode uses dark system surfaces and readable foregrounds while
retaining the organization's action colors.

Appearance also offers an opt-in Today start screen. It shows the next
eligible event and a route to the complete Events list; Events remains the
default. The choice is independent of the event-list layout and can be
changed at any time. Today uses the same server permissions and event data as
the Events list.

Appearance also offers matching local color presets on both platforms:

- Default follows the existing System, Light, or Dark preference.
- Canvas uses warm light neutrals.
- Midnight uses deep green-black surfaces and light text.
- Studio uses cool light neutrals.

Named presets set their own light/dark appearance without overwriting the saved
Default preference. Organization logos and action colors remain unchanged.
Preset and event-layout choices persist independently on each device.
Android applies the palette through Material surfaces; iOS applies custom
surfaces to Events and the Settings background, while other native screens
follow the preset's light/dark appearance.

Android core lists use shared card and state components for loading, retry, and empty states. iOS event empty state now exposes a stable accessibility identifier for validation.
Android event, venue, and ticket detail flows now use the shared loading and retry states and remain vertically scrollable. The iOS server form validates that names are present and that URLs use HTTP(S) with a host.

Event details now lead with event artwork and essential context. Scanning is
prominent when the event grants scan permission, including on iOS when ticket
types are not present in the event response. Android scan results use a
readable surface and explicitly distinguish unconfirmed admission from an
admitted ticket. Event-specific iOS scan results stay visible until dismissed
or the next scan. These changes do not add offline scanning.
Android retains a visible retry message when a refresh fails after events have
loaded and clears the displayed list when switching servers.

### iOS Discover

Discover offers anonymous event browsing with city search, an explicit nearby
location action, a 10-100 mile or kilometer radius according to the device's
locale, and local Anytime / Today / This weekend /
Next 7 days filters. Date filters use each event's time zone. Name filtering
applies to the fetched results, not the entire directory. Cards show local dates,
location and source; previews offer the organizer's booking page and sharing.
Cards adapt to phone and tablet widths and use the selected appearance palette.
There is no fabricated event imagery or ticket pricing.

Discover uses `https://directory.planifyproject.com` rather than a user-supplied
directory. This endpoint must be deployed and configured before live discovery
works; until then the app offers a retry state. Searches can browse all
public events without sending device location. Loading, retry, no-results and
partial-results states explain what happened. Pull to refresh repeats the last
city/nearby search; tapping search uses the current city field. Date and name
filters only narrow the returned set (up to 100 events).

## Remaining manual verification

- iPhone SE/compact width and modern large iPhone: long names, long addresses, keyboard, and toolbar wrapping.
- iPad portrait and landscape: detail width, sidebar behavior, and large-text layouts.
- Android compact and tablet widths: rail/bottom navigation, card widths, keyboard, and large font scale.
- VoiceOver and TalkBack: event/venue/ticket labels, retry actions, and destructive action confirmation.

## Implemented accessibility polish

- Android color presets expose radio selection semantics and a minimum 48-dp
  row target. Theme and layout choices retain native button semantics.
- Android loading and retry states expose concise screen-reader labels.
- iOS theme and event layout use named segmented pickers; color presets use a
  native picker.
