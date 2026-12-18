# 06 — Flutter design system

Source of truth: `mobile/lib/src/core/theme/` (tokens and theme) and `mobile/lib/src/ui/` (components). The tokens follow the website's v2 brand (`--tkt-primary: #FFD200`, on-primary `#111111`, Inter).

## Tokens (`tkt_tokens.dart`)

| Token | Value | Use |
|---|---|---|
| `TktColors.primary` | `#FFD200` | Primary actions, active nav, accents, prices |
| `onPrimary` | `#111111` | Text and icons on yellow |
| `background` / `surface` / `surfaceRaised` / `surfaceHigh` | `#0A0A0A` / `#141414` / `#1C1C1C` / `#262626` | Black and charcoal layers |
| `line` / `lineStrong` | white 12% / 20% | Borders and dividers |
| `text` / `textSoft` / `textMuted` | `#FFFFFF` / `#D4D4D4` / `#9A9A9A` | Text hierarchy (muted meets AA on surfaces) |
| `success` / `warning` / `danger` / `info` | `#34D399` / `#FBBF24` / `#F87171` / `#60A5FA` | Status badges |
| Spacing `TktSpace` | 4 · 8 · 12 · 16 · 24 · 32 · 48; page gutter 20 | |
| Radius `TktRadius` | 8 · 12 · 16 · 24 · pill | Inputs 12, cards 16 |
| `kTktMinTouch` | 48 | Minimum touch target |

**Typography:** Inter (Latin) and Cairo (Arabic), bundled with their OFL licenses (`assets/fonts/OFL-*.txt`), and switched by locale in `TktTheme.dark(arabic:)`. Headlines weight 800 with tight tracking; body 400 to 500. Digits stay Western in both languages, as on the website.

**Theme:** Material 3 dark (`TktTheme.dark`), via the `material_ui` package (Flutter 3.50 moved Material out of the framework). The ink sparkle is replaced by a plain ripple, and the yellow focus ring shows on inputs.

## Components (`lib/src/ui/`)

| Widget | File | Notes |
|---|---|---|
| `TktLogo` | `tkt_logo.dart` | The real website wordmark (`assets/images/logo.png`), with a semantics label |
| `TktPrimaryButton`, `TktSecondaryButton` | `buttons.dart` | 52 px tall, loading state, optional icon, full-width or intrinsic |
| `StatusBadge` (`fromVariant`) | `status_badge.dart` | Maps the API's `success`/`warning`/`danger`/default variants |
| `PriceText` | `price_text.dart` | Server `Money` only. Struck-through original price for discounts. "Free" label. |
| `TktImage` | `tkt_image.dart` | Cached network image with a branded placeholder and error fallback |
| `EventCard` (hero / regular) | `event_card.dart` | Date chip, sold-out and ended badges, location and date, "From" price |
| `TicketTypeCard` | `ticket_type_card.dart` | Name, label, description, price (with discount), availability, couple and max-per-order hints. Selection comes in Phase 2. |
| `TktTextField`, `TktPasswordField` | `inputs.dart` | Labels, server field errors, autofill hints, show/hide password |
| `PhoneField` + `kCountries` | `inputs.dart` | Country selector sheet (Egypt first, search), LTR number entry even in Arabic, emits `+<code><number>` |
| `showTktSheet` | `sheets.dart` | Rounded bottom sheet with a handle and title |
| `SkeletonBox`, `EventListSkeleton`, `RowListSkeleton` | `states.dart` | Pulsing placeholders (static when the OS asks for reduced motion) |
| `EmptyState`, `ErrorState` | `states.dart` | Icon, title, message, action. `ErrorState` maps `ApiException` to localized copy, with a "Try again" button. |
| `AppShell` | `core/router/app_shell.dart` | Material 3 `NavigationBar`: Home, Events, Tickets, Account |
| `TicketCard`, `TicketQrPanel`, `OrderCard` | `features/account/presentation/` | Feature-level composites |

## RTL / LTR
- Layout uses `EdgeInsetsDirectional`, `PositionedDirectional` and `AlignmentDirectional` throughout, so Arabic mirrors automatically (navigation order, back arrows, chips, cards).
- Content that must stay LTR in Arabic is forced: e-mail addresses, phone numbers and OTP entry.
- Verified by widget tests (`layout_and_locale_test.dart`) and by screenshots `20`–`23` in `mobile/docs/screenshots/`.

## Responsive
- Tested at 320×568 (small phone) and 430×932 (large phone) in both languages, with no overflow (widget tests), plus 390×844 screenshots.
- Single-column lists use natural heights. Two columns from 640 px. Auth forms are capped at 440 px wide.
- Text scales with the OS setting. Rows that could overflow use `Wrap`/`Expanded`. Three overflow bugs found by these tests were fixed in Phase 1.

## Accessibility
- 48 px touch targets, semantics labels on logo, cards, QR and badges, live-region error banners, and focus order follows the visual order.
- Contrast: yellow on black 14:1; muted text on surface at least 4.5:1.
