# Changes from the AlignUI starter

Source: `alignui/alignui-nextjs-typescript-starter`, commit `f37bd913a058ceca39d5bfc2369ec420018e5716` (16 February 2025), MIT licence kept beside the components in `LICENSE`. Copied by `PK-00-P4-03`: every file of its `components/ui/`, `utils/` and `hooks/` (53 components, 4 utils, 2 hooks). The starter's `components/header.tsx` and `components/theme-switch.tsx` are its demo page, not base components, and were not copied.

## Done to every file, once

1. **Tailwind v4.** `npx @tailwindcss/upgrade@4.3.5` ran on a clean copy of the starter (its config needed one edit first: the tool cannot load `tailwindcss/defaultTheme`, so `boxShadow.none` was written out). It rewrote the class names of 31 files: `outline-none` to `outline-hidden`, `rounded` to `rounded-sm`, `!x` to `x!`, `[&>[attr]]:` to `*:[[attr]]:`, `group-has-[:placeholder-shown]` to `group-has-placeholder-shown`, the order of stacked variants, `ring` to `ring-3`. Those files are marked **v4** below.
2. **`'use client'` removed** (Next.js only): 16 files, marked **client** below.
3. **Type-only imports** (`import { type X }`), because the project compiles with `verbatimModuleSyntax`: marked **type** below.
4. **Right to left** (C6, ui-prompts 1.5): every physical class made logical (`ml/mr/pl/pr` to `ms/me/ps/pe`, `left/right` to `start/end`, `text-left` to `text-start`, `border-l` to `border-s`, `rounded-l/r/tl/bl` to `rounded-s/e/ss/es`). Marked **rtl** below; anything beyond that mapping is written out.
5. **Touch targets** (`PK-00-P4-04`, conventions C6): the class `touch-target` added once to the root of each control a person taps (button, compact button, link button, social button, button group item, checkbox, radio, switch, segmented control trigger, select trigger, both tab menus' items, pagination item and arrow, accordion trigger, colour picker swatch, the date picker's day, horizontal and vertical steppers' items): 18 files, marked **touch** below. Below 768 px the utility (in `src/styles/index.css`) gives the control a transparent `::after` of at least 44 × 44 px centred on it; the root also gets `relative` where it lacked it (11 files), as the extension's containing block, written as a class so that a caller's `absolute` (the modal's close button) wins through tailwind-merge; the look is unchanged, and from 768 px up nothing changes. Left out: `fancy-button.tsx` (both its pseudo-elements draw its sheen, and UI-2 refuses gradients on chrome, so screens do not use it), the dots of `dot-stepper.tsx` (8 px dots 18 px apart: a 44 px extension would take the taps of the dots before it) and the dismiss button of `tag.tsx` (16 px inside a 24 px tag: the extension would cover the tag's label, so a tap on the label would remove the tag). The pagination `group` variant no longer clips its items (`overflow-hidden` cut their extensions to 32 px); its end items round their own corners. The date picker's 40 px days sit next to each other, so their extensions overlap by 2 px and the later day wins that strip; `touch-target.test.tsx` checks every control of `/dev/ui` carries the class.

The tokens are not in a component file: `PK-00-P4-04` set the design style in them (see its header). Before that, `src/styles/tokens.css` was the output of `@alignui/cli` 0.0.19 (`tailwind`, primary blue, neutral gray, hex), with `@import "tailwindcss"` moved to `src/styles/index.css` and its `prefers-color-scheme` block removed, so dark comes only from the `dark` class as the components' `dark:` variant expects. `index.css` adds `tw-animate-css` (the v4 replacement of the starter's `tailwindcss-animate` plugin), the class-based `dark` variant, the v3 default border colour the upgrade tool kept, and three utilities: `mirror-rtl` (mirrors a direction icon right to left), `origin-top-end` and `origin-bottom-end` (CSS has no logical transform origin).

## Next.js to Vite

| Starter | Here |
| --- | --- |
| `next-themes` (`ThemeProvider` in `app/layout.tsx`) | `src/hooks/use-theme.tsx`: the `dark` class on `<html>`, light by default, not stored (decision 19: no switch in v1) |
| `next/font` (Inter, Geist Mono) | `src/styles/fonts.css` (`PK-00-P4-04`): the two typeface candidates self-hosted from `@fontsource` packages, named by `--font-sans` and `--font-mono` in `tokens.css` |
| `next/link` | No base component imports it (only the starter's header did); screens use React Router's `Link` |
| `TooltipProvider` around every page in `app/layout.tsx` | `src/app/providers.tsx` |
| `global.d.ts` (CSS custom properties in `style`) | `src/global.d.ts`, unchanged |
| `@/tailwind.config` read by `utils/cn.ts` | The names are listed in `cn.ts`; `cn.test.ts` keeps them equal to `tokens.css` |

## Files changed, and why

| File | Marks | Further change and why |
| --- | --- | --- |
| `accordion.tsx` | v4, client, rtl, touch | — |
| `alert.tsx` | v4 | — |
| `avatar-empty-icons.tsx` | client | — |
| `avatar-group.tsx` | rtl | `-space-x-N` written as `*:not-last:-me-N`, what v4's `space-x` does; the lint refuses `space-x-` |
| `avatar-group-compact.tsx` | rtl | Same as `avatar-group.tsx` |
| `avatar.tsx` | rtl | The badge's `origin-top-right` and `origin-bottom-right` became `origin-top-end` and `origin-bottom-end`, the corner it sits on |
| `breadcrumb.tsx` | type | — |
| `button.tsx` | v4, touch | — |
| `button-group.tsx` | v4, type, touch | `space-x-[-1.5px]` written as `*:not-last:-me-[1.5px]` |
| `checkbox.tsx` | v4, touch | The marks were centred by `left-1/2` and a physical translate; now `inset-0 m-auto`, centred in either direction |
| `color-picker.tsx` | v4, client, type, touch | The eyedropper's English label `'Eye dropper'` comes from `ar.json` (`ui.eyeDropper`) |
| `command-menu.tsx` | v4, client, type | `mt-0` on the dialog keeps it near the top now that the modal centres by margins (`PK-06-P4-04`) |
| `compact-button.tsx` | v4, type, touch | — |
| `datepicker.tsx` | v4, client, touch | Moved from `react-day-picker` 8 (no React 19 support) to 9: the v9 class names for the same look (a day's state now on the cell); the range band built with logical classes; previous and next chevrons mirrored right to left, and faded when the month cannot change; `dir` from the Radix direction provider; the line between two months no longer drawn beside the nav, which v9 puts inside `months` |
| `digit-input.tsx` | v4, type | Set left to right: a code reads that way, and the library's arrow keys expect it. Each box had the library's English label (`Please enter OTP character 1`); now `ui.digit` from `ar.json` |
| `divider.tsx` | rtl | — |
| `dot-stepper.tsx` | v4 | — |
| `drawer.tsx` | client, rtl | Slides in from its end edge (`slide-in-from-end-full`); the close button gets the Arabic label `ui.close` (it had none); `PK-00-P4-07` adds `side` (`end` by default, `start` for the app shell's navigation drawer, S1-06), which picks the overlay's placement, the border edge and the slide |
| `dropdown.tsx` | v4, client, type, rtl | The four physical `data-[side]:origin-*` classes replaced by Radix's own `--radix-dropdown-menu-content-transform-origin`; the sub-menu chevron mirrored |
| `fancy-button.tsx` | v4, type | — |
| `file-format-icon.tsx` | v4, rtl | The drawing's `foreignObject` is set left to right, so the format badge stays on the left edge the shape was drawn for |
| `file-upload.tsx` | type | `Preview` added (`PK-03-P4-02`): an uploaded image shown whole in an 80 px square on white in both themes (as it prints), or its children when there is none or the image does not load, for the logo of S1-12, since a screen styles nothing (C6) |
| `hint.tsx` | type | — |
| `horizontal-stepper.tsx` | touch | The separator chevron mirrored right to left |
| `input.tsx` | v4 | `&:not(&:has(input:focus))` written `&:not(:has(input:focus))`, as the line under it already was: the selector the CSS minifier rejected in the prototype (nested `&`); same meaning, and the minifier stays on. A disabled input's value is `text-sub-600`, as the select's, so a locked field stays readable (`PK-06-P4-04`) |
| `kbd.tsx` | v4 | — |
| `label.tsx` | client | — |
| `link-button.tsx` | v4, type, touch | A visible focus ring (`PK-02-P4-08`): the starter showed focus only as an underline, which an underlined link already has |
| `modal.tsx` | v4, rtl | The close button gets the Arabic label `ui.close` (it had none). `fullOnPhone` on `Content` (`PK-03-P4-01`): below 768 px the dialog takes the whole screen, its overlay without padding or blur and top-aligned (so the top stays reachable with the keyboard open), and no zoom, as S1-11 asks of a dialog form. The dialog is centred by its own margins (`my-auto shrink-0`), not by the overlay's `justify-center`: one taller than the screen starts at its title and scrolls whole, and on a phone it fills its sheet from the top (`PK-06-P4-04`) |
| `notification.tsx` | v4, rtl | Enters from and is swiped toward its end edge (`slide-in-from-end-full`; swipe left when right to left); the close label `'Close'` comes from `ar.json`; on a phone the closing notification slides out (the starter wrote `data-[state=open]` on that line) |
| `notification-provider.tsx` | client | — |
| `pagination.tsx` | touch | The `group` variant's root lost `overflow-hidden`, which clipped the items' touch targets; its first and last items round their own corners (7 px, inside the 8 px border); the current page is a solid accent square (`current` variant, `PK-00-P4-17`, R1 region 6), where the starter only darkened its text |
| `popover.tsx` | rtl | The arrow is drawn by rotation and `clip-path`: set left to right so its rounded corner stays on the tip |
| `radio.tsx` | v4, touch | Centred by `inset-0 m-auto`, as in `checkbox.tsx` |
| `segmented-control.tsx` | v4, client, rtl, touch | The floating background is placed from the list's start edge (`startOffset` in `use-tab-observer.ts`), not from `offsetLeft` |
| `select.tsx` | v4, client, rtl, touch | — |
| `slider.tsx` | v4, client | — |
| `social-button.tsx` | v4, type, touch | — |
| `svg-rating-icons.tsx` | — | The half star mirrored right to left, so its filled half is at the start |
| `switch.tsx` | v4, touch | The checked thumb moved by `translate-x-3` (always to the right); now `ms-3`, toward the end edge in either direction. The thumb's two layers centred by `inset-x-0 mx-auto` |
| `tab-menu-horizontal.tsx` | v4, client, rtl, touch | The underline placed from the start edge (`startOffset`), and the list scrolled to centre the active tab with right-to-left scroll values when the list reads right to left |
| `tab-menu-vertical.tsx` | v4, client, type, rtl, touch | — |
| `table.tsx` | rtl | — |
| `tag.tsx` | v4, type, rtl | — |
| `textarea.tsx` | v4, rtl | — |
| `tooltip.tsx` | v4, client, rtl | The arrow set left to right, as in `popover.tsx` |
| `vertical-stepper.tsx` | v4, rtl, touch | The arrow mirrored right to left |
| `../../utils/cn.ts` | — | Reads the text, shadow and radius names from its own lists instead of `@/tailwind.config` |
| `../../utils/polymorphic.ts` | — | `{}` default type parameters written `object` (the lint refuses `{}`) |
| `../../hooks/use-notification.ts` | client | A lint exception on `actionTypes`, which only its type uses (as the starter's ESLint allowed) |
| `../../hooks/use-tab-observer.ts` | — | Adds `startOffset`; a lint exception on the one `setMounted(true)` after mount (intended); `handleUpdate` in the effect's dependencies |

Unchanged: `badge.tsx`, `progress-bar.tsx`, `progress-circle.tsx`, `status-badge.tsx`, `utils/recursive-clone-children.tsx`, `utils/tv.ts`.
