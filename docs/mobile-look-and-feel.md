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

Android core lists use shared card and state components for loading, retry, and empty states. iOS event empty state now exposes a stable accessibility identifier for validation.
Android event, venue, and ticket detail flows now use the shared loading and retry states and remain vertically scrollable. The iOS server form validates that names are present and that URLs use HTTP(S) with a host.

## Remaining manual verification

- iPhone SE/compact width and modern large iPhone: long names, long addresses, keyboard, and toolbar wrapping.
- iPad portrait and landscape: detail width, sidebar behavior, and large-text layouts.
- Android compact and tablet widths: rail/bottom navigation, card widths, keyboard, and large font scale.
- VoiceOver and TalkBack: event/venue/ticket labels, retry actions, and destructive action confirmation.

## Implemented accessibility polish

- Android appearance choices share a flexible three-column row and expose a
  selected checkmark plus native button semantics.
- Android loading and retry states expose concise screen-reader labels.
- iOS Appearance is a named, hinted segmented picker.
