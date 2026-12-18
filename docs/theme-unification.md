# Theme unification

## Approved direction

Planify will use an adaptive, organization-branded theme model across web, iOS, and Android:

- Theme modes: `Light`, `Dark`, and `System`.
- Organization branding remains the source for primary, secondary, tertiary/accent, text, background, logo, wordmark, and button radius.
- Platform-native UI controls and surfaces remain preferred; organization colors accent actions and brand surfaces rather than overriding every control.
- Existing branding settings remain backward-compatible.
- Existing user theme preferences remain local per platform; server branding remains organization-scoped.

## Current inventory

### Web

- User preference: `localStorage.theme`, with `light`, `dark`, and `system`.
- Initial preference: applied before first render in the layout.
- Branding: light and dark logos, primary/secondary/tertiary colors, contrast-selected `on_primary`, `on_secondary`, and `on_tertiary` colors.
- Server validation: normalized hex colors and minimum 4.5:1 contrast against configured text candidates.
- Dark mode: Tailwind `dark` class plus CSS variables.

### iOS

- Branding is fetched when an instance is discovered and stored with the instance profile.
- Theme values: primary, secondary, accent, text, background, button radius, and legal footer.
- iOS currently uses the organization theme but has no explicit theme-mode persistence of its own; the system appearance is inherited by SwiftUI/system surfaces.
- Organization text/background values are not fully normalized before use.

### Android

- Branding is fetched and stored with the instance profile.
- Theme values match iOS: primary, secondary, accent, text, background, button radius, and legal footer.
- Android currently builds a single light `MaterialTheme` color scheme and does not implement a dark organization theme.
- `onPrimary`, `onSecondary`, and `onTertiary` are always white.

## Supported theme contract

The shared theme payload should remain:

```text
theme:
  primary_hex
  secondary_hex
  accent_hex
  text_hex
  background_hex
  button_radius
  legal_footer
  logo
  wordmark
  dark_logo
```

Required behavior:

- Invalid or missing organization colors fall back to platform-safe defaults.
- Primary/secondary/tertiary text colors are selected from validated black/white candidates using WCAG contrast.
- Normal text requires at least 4.5:1 contrast.
- Large text and non-text controls require at least 3:1 contrast where applicable.
- Dark mode uses the organization palette as accents, not as opaque page-wide background/text overrides.
- Light and dark logos are supported and fall back to the existing logo when a dark logo is absent.

## Migration plan

1. Add a normalized theme response that includes explicit light/dark surface roles and contrast-selected foreground colors.
2. Keep legacy fields and add fallback decoding on iOS and Android.
3. Persist web preference as `light`, `dark`, or `system`.
4. Add iOS and Android preference persistence using system appearance and the same three values.
5. Migrate mobile `ThemeDTO` decoding to validate hex values and calculate `on_*` foreground colors.
6. Expand tests to cover:
   - missing/invalid branding;
   - light/dark/system preferences;
   - contrast-safe foreground selection;
   - logo switching;
   - server, phone, tablet, and desktop surfaces.
7. Roll out in a compatibility phase: existing instances keep current branding; no migration changes persisted settings.

## Implemented mode and branding contract

- Web persists `light`, `dark`, or `system` and follows the system media query.
- iOS persists the same values in `AppSettings` and applies `preferredColorScheme`.
- Android persists the same values in `AppSettings` and applies the selected
  system/light/dark scheme with organization colors.
- `/branding.json` now exposes dark-logo, text/background, button-radius,
  legal-footer, and existing contrast-selected foreground fields where available.

## Rollout constraints

- Do not alter event, venue, ticket, or reporting workflows.
- Do not expose organization branding as a dependency of role/permission behavior.
- Preserve system High Contrast and accessibility settings.
- Test existing custom palettes, especially white/light primaries and dark/black backgrounds.
