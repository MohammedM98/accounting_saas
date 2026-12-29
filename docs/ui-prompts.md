# UI prompts

Version 1.0 · step `ST-05` · the prompts a frontend step hands to its session, so that 56 screens built in separate sessions look and behave as one program. Format: [brief ST-05](briefs/ST-05.md). Names come from [the conventions](conventions.md) (C1, C2, C4, C5, C6, C9), [the screens](screens.md), [package PK-00](packages/PK-00.md) and [the UI references](ui-references.md).

A frontend session is started with its step, as always ("Do step `PK-05-P4-02` from `docs/packages/PK-05.md`"). The step names its prompt; the session reads section 1 of this file, then that prompt whole, then UI-CHECK, and does only what its step says. A prompt never widens a step: where a prompt lists more than one step, the session builds the part of its own step.

## Contents

1. Shared ground (read before any prompt)
2. The prompts: UI-1, UI-2, UI-3, UI-3B, UI-4, UI-S1 … UI-S5, UI-CHECK
3. Points for the owner

---

## 1. Shared ground

### 1.1 Which prompt for which step

| Prompt | Builds | Steps |
| --- | --- | --- |
| UI-1 | The frontend project, the API client and formatting, the AlignUI base components | `PK-00-P4-01`, `PK-00-P4-02`, `PK-00-P4-03` |
| UI-2 | The design style, as tokens, and the style-guide page | `PK-00-P4-04` |
| UI-CHECK, part "Build" | The lint rule that screens style nothing themselves | `PK-00-P4-05` |
| UI-3 | The shell pieces, the app shell, the error pages and `StateBlock` | `PK-00-P4-06`, `PK-00-P4-07`, `PK-00-P4-08` |
| UI-3B | The nine page foundations, the flows F1 to F6 as clickable wireframes, the owner's approval | `PK-00-P4-09`, `PK-00-P4-10`, `PK-00-P4-11`, `PK-00-P4-12` |
| UI-4 | The other 13 shared components, after the approval | `PK-00-P4-13` to `PK-00-P4-19` |
| UI-S1 … UI-S5 | One screen of the group S1 … S5 | Stage 4 (`P4`) of PK-01 to PK-11 |
| UI-CHECK | The closing check of any frontend step | Every `P4` step, after its tests pass |

The dashboard widgets are built by `PK-09-P4-01` with UI-S4; the attachments panel by `PK-07-P4-04` with UI-S3.

### 1.2 What the prototype settled

`prototype/` is one working screen (the sales invoices list) with the AlignUI base components, right to left. The owner liked its Arabic and its layered depth. UI-1, UI-2 and UI-3 start from it rather than from nothing.

**Kept, and built for real in PK-00**

- **Depth by layers, not decoration**: a faint grey page ground; the sidebar on that ground; the content in one raised white panel with a large radius, a hairline ring and a small neutral shadow; inside it, an inset grey tray that holds raised white tiles (the statistics strip); the pager footer in the weak grey at the panel's bottom; the bulk bar floating over the table with a medium shadow. Borders are hairlines (`stroke-soft-200`); shadows are AlignUI's `regular-xs`, `regular-sm` and `regular-md` only.
- **Sidebar**: company card at the top, search with its shortcut hint, groups with small muted labels, one line icon per item, the active item raised on white with a hairline ring and a short accent bar on its outer (start) edge, count badges with their meaning for screen readers, the subscription card at the bottom.
- **Table**: rows of 44 px, a muted header, thin row dividers, the selected row tinted with the accent's 10 % alpha and a thin accent bar on its start edge, a double rule above the totals row (the ledger convention), an empty cell shown as "—" in the soft text colour, user text inside `<bdi>`, numbers in a `num` class with tabular figures and `dir="ltr"`.
- **Buttons**: one solid primary action per screen; everything else outlined (`stroke`) or ghost, in the `xsmall` size in toolbars.
- **Copy**: short Arabic labels, no exclamation marks, the comparison line under each figure, an empty state that says what to try next.
- **Proposals, not decisions**: the accent (ink teal) and the typeface (IBM Plex Sans Arabic) are candidates for the owner's choice in `PK-00-P4-12`.

**Not carried over** (each is a rule of the plan the prototype broke on purpose to move fast)

- `lib/format.ts` turns money into a `Number`. The real `lib/money.ts` formats the string without arithmetic (R-09).
- `DataTable` sorts and filters in the browser. The real one asks the server (`sort`, `page`, `filter[…]`, conventions C4).
- Arabic text written inside components. The real text lives in `locales/ar.json` (C1).
- Tailwind 3.4 and `tailwind.config.ts`; oxlint; the CSS minifier turned off. The real project is on Tailwind v4, ESLint, and the minifier on (`PK-00-P1-01`).
- The page title inside the top bar. In the real shell the top bar holds the company, the switches and the user menu; the title belongs to the page's `PageHeader` (S1-06 part 1 of the screens).

### 1.3 The page foundations

Nine files in `src/components/shared/layout/`, built in UI-3B. Every screen sits on one of them. A foundation owns the regions, their order, their spacing and what moves on a phone; a screen only fills the regions.

| Foundation | Regions, from top to bottom | Screen kinds that use it |
| --- | --- | --- |
| `AuthPage` | Product name; one centred card on the page ground with title, form, the link under it | Public forms |
| `ListPage` | `PageHeader`; toolbar (`FilterBar`, "عرض الإحصاءات", export, the one main action); statistics strip; `DataTable` with its bulk bar; pager | Lists; lists with a dialog form; two-pane and master-detail lists (two `DataTable`s side by side, the second one a page of its own on a phone); a read-only matrix |
| `FormPage` | `PageHeader` with the main action; message area; sections in one column; bottom bar on a phone; the unsaved-changes guard on every move inside the app and on closing the tab (decision 93) | Simple forms |
| `DocumentFormPage` | `PageHeader` with state and the unsaved mark; message area; header fields in a grid; lines area (`LinesEditor`); `TotalsPanel` at the end side under the lines; attachments area; bottom bar on a phone with the totals fixed above it | Document forms with lines |
| `DocumentViewPage` | `PageHeader` with state and the actions the API's `can` allows; banners; information grid; lines (`DataTable`); `TotalsPanel`; related sections; "السجل" link; print | Document views; detail pages with action dialogs |
| `ReportPage` | `PageHeader` with print and export; report bar (filters and "عرض"); figure strip; `DataTable` with the API's totals row, no checkbox, no bulk bar; pager when the report pages | Reports |
| `TreePage` | `PageHeader`; `FilterBar`; `DataTable` in tree mode; the count line under it | Tree lists |
| `SettingsPage` | `PageHeader`; message area; tabs (each tab its own route); the tab's sections; "حفظ" at the end of the tab | Settings forms with tabs; step pages |
| `DashboardPage` | `PageHeader`; filter row; strip of figures; a grid of widgets | Dashboards; the reports index (a grid of link cards) |

**Dialog forms.** A form inside a dialog (branches, taxes, cash accounts, currencies and rates, years, cost centers, plans, the cheque actions, the subscription request) is AlignUI's `modal.tsx` with `FormField`s in one column; its footer holds the main action first (at the start side) and "إلغاء"; a server error shows inside the dialog, not under it; Escape closes it unless it is saving. It is shown once on `/dev/foundations/list` (UI-3B) and never restyled by a screen.

### 1.4 From a screen file to code

Every screen file has the same eight parts ([S1](screens/S1.md), section 1). This is how each part becomes code.

| Screen part | Becomes |
| --- | --- |
| Head: route, who | A route in `app/router.tsx` guarded by `can(ability)`; a route the user may not open shows the 403 page |
| 1. Layout | The foundation of 1.3 and the order of its regions; the phone notes go to the foundation's phone behaviour, never to screen classes |
| 2. Fields | A Zod schema in `schema.ts` (types and required as in the table; the server's rules are not repeated, its `422` answers them) and one `FormField` per row with the input the row names |
| 2. Columns | A `Column[]` list (UI-4) with the row's API field as `key`, its Arabic label as a translation key, and its type |
| 3. Actions | One TanStack Query mutation per API call in `api.ts`; a button per action shown only for its ability; the success and error columns as written |
| 4. States | `StateBlock` for loading, empty and error; the read-only rule of the row |
| 5. API | Typed query hooks in `api.ts`, one per endpoint; response types follow the response fields listed; money fields typed `Money` (a string) |
| 6. Filters | `FilterBar` fields and the URL parameters they write |
| 7. Keyboard | The shared components' keys first; only what the screen adds is coded in the screen |
| 8. Acceptance examples | The screen's tests, one `it(…)` per line, named as the line |

**Field and column types to components**

| Type in part 2 | Form input | `DataTable` column type |
| --- | --- | --- |
| `text`, `email`, `phone`, `number` | AlignUI `input.tsx` (`dir="ltr"` for email, phone, codes, numbers) | `text`, or `code` for a document number or account code |
| `password` | AlignUI `input.tsx` with the show button | — |
| `date` | `DateInput` | `date` |
| `money` | `MoneyInput` | `money` |
| `rate`, `percent` | AlignUI `input.tsx`, `dir="ltr"`, kept as a string | `text` with `dir="ltr"` (a `money` column only for amounts) |
| `bool` | AlignUI `switch.tsx` or `checkbox.tsx` | `status` with the word, never an icon alone |
| `select` | AlignUI `select.tsx` | `text` or `status` |
| `picker` | `EntityPicker` | `code` and `text` |
| `file` | AlignUI file input inside `FormField` | — |
| state of a document | — | `status` (through `StatusBadge`) |

### 1.5 The fixed rules every prompt repeats

These hold in every prompt below; a prompt adds to them and never relaxes them.

- **Right to left.** `<html lang="ar" dir="rtl">`. Logical properties only (`ms-`, `me-`, `ps-`, `pe-`, `start-`, `end-`, `text-start`); never `ml-`, `mr-`, `pl-`, `pr-`, `left-`, `right-`, `text-left`. The sidebar is on the right. Icons that show direction (chevrons, back and next arrows, the sidebar toggle, undo, reply) are mirrored on the icon only; others (search, download, clock, check, printer) are not. Amounts, codes, dates, phone numbers and emails sit in `dir="ltr"` inside Arabic text; signed figures like `+12%` sit in `<bdi dir="ltr">`; user text sits in `<bdi>`. Tables read from the right.
- **Amounts.** Shown with the currency's decimal places, from the API's string, never recalculated. An amount column is flush right with tabular figures, so the decimal points line up; in a right-to-left table that is the column's start edge, the same edge as its header (conventions C6; this wins over "align to the end" in unslop's `rtl.md` which the screen files also follow since ST-07). The currency is named once, in the column header or beside the total. A negative amount is shown with a leading minus in `dir="ltr"` (`-30.25`), in the normal text colour; zero is `0.00`, never blank; an empty amount is "—". A totals row sits under a double rule, in the label weight. A balance that should be zero and is not (the difference of an entry, an unbalanced trial balance) is shown in the error colour with its word ("غير متوازن") and the amount; when it is zero it is shown quietly as `0.00`.
- **No calculation on screen.** Every total, balance, difference, running balance, percentage and count comes from the API. A form shows a running total only from its `POST …/preview`. No `Number(`, `parseFloat`, `+`, `-`, `*` or `/` on a `Money` value (the lint refuses it).
- **Four states and read-only.** Loading is a skeleton in the page's own shape; empty has its text and its next action; error has "إعادة المحاولة"; then the data. A posted document, a locked period and a read-only company show their read-only state and hide every write button.
- **Roles.** A button for an action the role may not do is not shown (`can(ability)`); a route the role may not open shows the 403 page.
- **Errors.** A `422` beside its field, with a summary at the top that moves focus to the first field in error; a `409` or `423` as a message at the top; a failed save keeps every typed value.
- **Document forms are keyboard first.** Focus starts on the first field; Tab moves in visual order; Enter in the last editable cell of the last line adds a line; a picker finds by code or by name as you type; Ctrl+S saves the draft; the confirmation of a posting or approval opens with focus on "إلغاء".
- **Print.** A4, right to left, through `PrintLayout`: the company's name, details and logo from the settings at the top, the document title and number, the body, the table header repeated on every page, the totals after the last line and never split from it, the page number "صفحة n من m" at the bottom. A chart is never printed; its table view is.
- **Accessibility.** Text contrast at least 4.5 to 1, control and icon contrast at least 3 to 1, a visible focus ring, a label on every field, an Arabic `aria-label` on every icon-only button, errors beside the field and linked to it, targets at least 44 px on a phone, movement off under `prefers-reduced-motion`, a state never shown by colour alone.
- **Arabic type.** No letter spacing on Arabic, no uppercase labels, no italic, no tatweel; hierarchy by size and colour, two weights. Arabic punctuation (`،` `؛` `؟`), no full stop on labels and buttons. Words from the glossary (C9) only.
- **Three layers.** A screen composes shared components (layer 3) and base components (layer 2), and writes only layout classes (grid, flex, gap, width, column span, order). It never imports a Radix package, defines a `tv()` block, writes a colour, size, spacing, typeface or shadow class, or passes such a class to a component. A screen that needs something no shared component does adds it to the shared component first, in that component's own file, with its test, in the same step.
- **Refused by name** (UI-2 lists them; UI-CHECK looks for them): purple or violet gradients and any gradient on chrome, glows, glass panels, gradient text, emoji as icons or labels, "جديد ✨" badges, pulsing dots, uppercase tracked labels, decorative charts, a second accent, colour used where it means nothing.

---

## 2. The prompts

### UI-1 The frontend project and the AlignUI base

Steps: `PK-00-P4-01` (the project), `PK-00-P4-02` (API client, formatting, permissions, mocks), `PK-00-P4-03` (the base components). The session does the part of its own step.

#### Purpose

Create `frontend/`, the React app every screen will sit in, with its tools, its right-to-left setup, its API client and money formatting, and the AlignUI base components copied in as source and made right-to-left safe. It starts from `prototype/`: the base components there are already a working right-to-left copy; the real project takes the starter's originals, carries the prototype's direction fixes over, and records every change.

#### Read first

- `CLAUDE.md`; conventions C1, C2 (the JSON money rule), C4, C5, C6 (the three layers and the AlignUI rules); section 1 of this file.
- [PK-00](packages/PK-00.md): section 1 "Frontend pieces" and "Automation", section 2 (the last six examples), and the step being done.
- `prototype/README.md`, `prototype/src/components/ui/`, `src/utils/`, `src/hooks/`, `src/styles/globals.css`, `src/lib/format.ts`, `src/main.tsx`.
- The MIT starter `alignui/alignui-nextjs-typescript-starter` (its `components/ui/`, `utils/`, `hooks/`, `tailwind.config.ts`, licence) and the public AlignUI docs for each component.
- `.claude/skills/unslop/references/rtl.md`; [S1](screens/S1.md) section 1.2 and the `GET /api/v1/me` description of the app shell.

#### Build

- **`PK-00-P4-01`.** Vite, React and TypeScript in `frontend/`; Tailwind v4 through its Vite plugin; React Router; TanStack Query (one `QueryClient`, retries off for 4xx); React Hook Form with Zod; `react-i18next` with `src/locales/ar.json` as the only language; `<html lang="ar" dir="rtl">` in `index.html` and Radix's `DirectionProvider` set to `rtl` in `app/providers.tsx`. ESLint with the project rules of the step (no `dangerouslySetInnerHTML` or `innerHTML`; no `parseFloat`, `Number(` or arithmetic on a value typed `Money`; no physical left or right classes), each with a fixture in `eslint-fixtures/` that the lint must refuse. Scripts `lint`, `typecheck`, `test` (Vitest, Testing Library, MSW) and `build`. The path alias `@/` to `src/`.
- **`PK-00-P4-02`.** `lib/api.ts` (the CSRF cookie before the first write, cookies sent, the C4 error shape parsed to `{status, code, message, errors}`, one retry of a `419`, a `401` sent to `/login?return=…`, a `403` with `two_factor_required` sent to `/account/two-factor` unless already there); `lib/money.ts` (type `Money = string & {}`: a plain string at run time and to TypeScript, written with `& {}` so that TypeScript keeps the name `Money` through arrays, callbacks and generics and the lint of `PK-00-P4-01` can follow every money value; `formatMoney(amount, decimalPlaces)` with `Intl.NumberFormat('en-US', { minimumFractionDigits, maximumFractionDigits })` given the string itself, which keeps its exact decimals and rounds half away from zero, so `1250.0000` ILS shows `1,250.00` and `1.0005` JOD `1.001`, with no `Number`); `lib/date.ts` (`dd/mm/yyyy` from `YYYY-MM-DD` by string; moments in `Asia/Hebron` through `Intl.DateTimeFormat`); `lib/permissions.ts` (`can(ability)` from `abilities` of `GET /api/v1/me`); the MSW handlers with one `/me` answer per role (owner, accountant, data entry, viewer, platform owner) and one read-only company, field for field as the app shell's API part describes.
- **`PK-00-P4-03`.**
  1. Run `npx @alignui/cli tailwind` to get AlignUI's Tailwind v4 theme into `src/styles/` (the raw token file; UI-2 adjusts it).
  2. Copy every base component, util and hook of the starter into `src/components/ui/`, `src/utils/`, `src/hooks/`, with its licence file. Copy unchanged first and see each render (C6, "Restyling, in this order").
  3. Adapt once from Next.js to Vite: `next/link` to the router's `Link`, `next-themes` to a small `ThemeProvider` (class `dark` on `<html>`), `next/font` to CSS font faces, every `'use client'` removed. Move the class names to Tailwind v4 with `npx @tailwindcss/upgrade` where the starter's 3.4 syntax differs.
  4. Make each file right-to-left safe: logical classes; directional icons mirrored by a class on the icon; Radix components given `dir` from the provider. Compare each file with the prototype's copy and take its fixes.
  5. Fix, in the component's own file, the selector the CSS minifier rejected in the prototype; the minifier stays on.
  6. Build `/dev/ui` (`app/dev/UiGallery.tsx`), registered only when `import.meta.env.DEV` or `VITE_SHOW_DEV_PAGES=1`: every base component, each in Arabic, in light and in dark.
  7. Write `src/components/ui/CHANGES.md`: one line per file changed from the starter, with what and why.

#### Rules

- Section 1.5 in full. Arabic only in `ar.json`, keys grouped by area (`shell.`, `errors.`, `dev.`).
- No colour, size or font value outside `src/styles/`. This prompt adds no token of its own: tokens are UI-2's.
- Base components are imported `import * as Button from '@/components/ui/button'` and used as `<Button.Root>`; a variant is added only inside the component's `tv()`.
- Icons from `@remixicon/react` only.
- Dev pages and MSW never reach a production build.
- Exact versions in `package.json`, the lock file committed.
- Copied lines are not counted in the step's size (PK-00); everything else is the smallest complete change (`ponytail`).

#### States

- `/dev/ui`: each base component in its default, hover, focus (visible ring), disabled, error and loading states where it has them; light and dark; a long Arabic label ("كشف حساب عميل أو مورد") and a mixed line ("فاتورة SI-2026-00042 بمبلغ 1,250.00 ILS").
- `lib/api.ts`: each status of C4 (401, 403, 404, 409, 419, 422, 423, 429, 500) and a network failure (offline).
- The mocks: each of the six `/me` answers.

#### Check

- The step's tests, written first and seen to fail.
- `cd frontend && npm run lint && npm run typecheck && npm test -- --run && npm run build`, then `./scripts/check.sh`.
- `grep -rnE "(^|[ \"'\`:])-?((m[lr]|p[lr]|left|right|border-[lr]|rounded-[lr]|rounded-[tb][lr]|space-x)-|text-(left|right)\b)" frontend/src/components/ui` prints nothing (the ESLint rule of `PK-00-P4-01` is the real guard; the grep is a second look at copied code).
- Screenshots of `/dev/ui` with `npm run dev` running: `npx playwright screenshot --full-page --viewport-size "1440,900" http://localhost:5173/dev/ui shots/ui-1440.png`, the same at `"390,844"`, and both again with `--color-scheme dark`. Read each one: nothing mirrored wrongly, no clipped Arabic marks, no physical alignment.

#### Hand back

The step's files; the last lines of `./scripts/check.sh`; the four screenshot paths; `CHANGES.md`; any base component the 14 shared components will need that the starter lacks (named, not built); any version that had to differ from the plan, with the reason.

### UI-2 The design style, as tokens only

Step: `PK-00-P4-04`.

#### Purpose

Give the program its face once, in tokens, so that every screen built later looks like the same program. Start from what the prototype settled (section 1.2): its layered depth, its neutral ramp, its density. Offer the owner two candidates for the accent and two for the typeface; the owner chooses in `PK-00-P4-12`. Change tokens only: no component file is edited to change a colour.

#### Read first

- Conventions C6, "Design principles every screen follows"; `docs/ui-references.md` R1 and "Prototype"; section 1 of this file.
- `prototype/src/styles/globals.css` and `prototype/tailwind.config.ts` (the tokens the owner saw).
- `.claude/skills/unslop/SKILL.md` ("Direction"), `references/tokens.md`, `references/rtl.md`, `references/signs.md`.
- `.claude/skills/ui-ux-pro-max/SKILL.md`: run its design-system search (`python3 scripts/search.py "accounting bookkeeping SaaS dense tables arabic" --design-system --density 8 --variance 3 --motion 2`) for the checklist and the UX rules, not for its colours; then `references/pro-rules.md` and `references/quick-reference.md`. Use `frontend-design` too when the session has it.
- The `dataviz` skill (its palette method and validator); [S4](screens/S4.md) section 1.3 (the job of each chart colour).

#### Build

1. **Direction.** Write the five lines of `unslop` into `docs/ui-references.md`, under a new heading "Direction" after R1. Start from this draft and change a line only with a reason from the product:
   - Product: cloud bookkeeping in Arabic for small and medium businesses, used all day by an accountant and a data-entry clerk.
   - Character: exact, calm, a little warm.
   - World: the ledger book and its ruled paper, ink, the stamped and signed voucher.
   - Moments: the difference line of an entry reaching `0.00` before posting; the dashboard's charts.
   - Signature: the ledger's double rule above every totals row.
2. **Tokens**, in `src/styles/tokens.css` as Tailwind v4 theme variables, keeping AlignUI's semantic names so the base components need no edit:
   - **Neutral ramp**: the prototype's grey ramp, or a ramp tinted slightly toward the world line (ink, paper); the surfaces `bg-white-0`, `bg-weak-50`, `bg-soft-200`, the strokes `stroke-soft-200`, `stroke-sub-300`, the texts `text-strong-950`, `text-sub-600`, `text-soft-400`, and their dark-theme values.
   - **One accent**, as `primary-base`, `primary-darker`, `primary-dark` and the alphas `primary-alpha-10`, `-16`, `-24`. Two candidates: A, the prototype's ink teal; B, one more chosen from the world line, of another hue family, neither purple nor violet nor the orange of R1. Both reach 4.5 to 1 for white text on the accent and for accent text on white. The accent is used for the primary action, selection, the current page and the active navigation item only.
   - **Meaning colours**: `error`, `warning`, `success`, `information` from AlignUI's state families, and `locked` as an alias of AlignUI's `faded` family (a locked period, a posted document, a read-only company). Each is used only with its word.
   - **Type**: two candidates, each an Arabic face drawn for interfaces with its matching Latin and a mono for codes and figures. A: IBM Plex Sans Arabic, IBM Plex Sans, IBM Plex Mono (the prototype's). B: Noto Sans Arabic, Noto Sans, Noto Sans Mono. Self-hosted from `@fontsource` packages in `src/styles/fonts.css`, so no font host enters the security policy (SB-10). Amounts use the interface face's tabular figures; the mono is offered for codes and numbers columns, and the owner sees both.
   - **Sizes**: AlignUI's scale (`title-h1` … `title-h6`, `label-*`, `paragraph-*`, `subheading-*`), with Arabic sizes: table text at least 14, form and reading text at least 15, captions at least 13; line height at least 1.6 for body and 1.3 for headings; letter spacing 0 on every size, including `subheading-*`, which also loses its uppercase.
   - **Spacing**: a 4 px scale. **Radius**: about 8 on controls, 12 to 16 on panels (R1). **Shadows**: `regular-xs`, `regular-sm`, `regular-md`, neutral and small. **Table density**: a row of 44 px on a desktop, header and cells with the same start padding, a card per row on a phone. **Focus ring**: one token, visible on every surface in both themes.
   - **Chart colours**: `chart-series-1`, `chart-series-2`, a one-hue ramp for ranked bars, `chart-loss`, and the axis and grid strokes, run through the `dataviz` validator in light and dark.
3. **`/dev/style`** (`app/dev/StyleGuide.tsx`): every token with its name (the page reads the CSS variables, it types no value); the two accents side by side, each on the same sample (an active navigation item, the primary button, a selected table row, the current page in the pager, a focus ring); the two typefaces side by side on the specimen lines (below); a dense sample table with a money column, a negative, a zero, a totals row and an unbalanced difference; the meaning colours each with its word; a two-series column chart and a one-hue ranked bar with the validator's result.
4. **Refused, written into the style guide's footer as the list UI-CHECK looks for**: the list of section 1.5, "Refused by name".

Specimen lines for both typefaces: "مرتجعات المشتريات"، "كشف حساب عميل أو مورد"، "شيكات برسم التحصيل"، "سيُرحَّل القيد بتاريخ 15/03/2026 في فترة «آذار 2026»"، "فاتورة SI-2026-00042 بمبلغ 1,250.00 ILS"، "-30.25"، "+12%"، a ten-word paragraph, and the glossary words of C9.

#### Rules

- Section 1.5 in full. Values live in `src/styles/` only; a component file is never edited to change a colour, a size or a face.
- One accent. No gradient, glow or glass. Shadows small and neutral, never tinted.
- No letter spacing and no uppercase on any Arabic text; no italic Arabic.
- The dark theme keeps working in tokens and on the dev pages; whether users get a theme switch is the owner's choice (section 3).
- The direction lines are written from the product, never from a trend; the words clean, modern, sleek, minimal and premium are not used.

#### States

On `/dev/style`, in light and in dark: each surface with each text colour; focus, hover, selected, disabled; each meaning colour with its word; the unbalanced difference and the balanced `0.00`; the chart samples with their table view.

#### Check

- `frontend/src/styles/tokens.test.ts` first: every text and surface pair reaches 4.5 to 1, the focus ring and every icon or state colour that carries meaning 3 to 1 (hairline borders are decoration and keep their quiet value), no colour value outside `src/styles`, no letter spacing on Arabic text.
- The `dataviz` validator on the chart colours, light and dark, passing.
- `./scripts/check.sh`.
- Screenshots of `/dev/style` at `"1440,900"` and `"390,844"`, light and dark (the commands of UI-1), read against the direction lines.
- The `ui-ux-pro-max` pre-delivery checklist on the page.

#### Hand back

The five lines; the two accents and two typefaces with one sentence each on why; the contrast results; the validator output; the screenshots; the exact choice the owner makes in `PK-00-P4-12`.

### UI-3 The app shell and the error pages

Steps: `PK-00-P4-06` (shell pieces), `PK-00-P4-07` (S1-06 the app shell), `PK-00-P4-08` (S1-14 the error pages and `StateBlock`).

#### Purpose

Build the frame every signed-in screen sits in, S1-06, and the pages shown when something fails, S1-14, in the structure of R1 mirrored for Arabic and in the layers the prototype settled. They run on the mocked `GET /api/v1/me` until PK-01 serves it.

#### Read first

- [S1](screens/S1.md): section 1, S1-06 and S1-14 in full (all eight parts).
- Conventions C5 (the ability table) and C6 ("Shell pieces", "Dashboards and page layouts").
- `docs/ui-references.md` R1, "Sidebar" and "Content".
- `prototype/src/components/shared/layout/sidebar.tsx`, `top-bar.tsx` and the outer frame of `src/features/sales-invoices/page.tsx` (ground, panel, drawer).
- PK-00 section 2 (the shell examples) and the step being done; the public structure of AlignUI's dashboard templates (sidebar, header), not their code.

#### Build

- **`PK-00-P4-06`.** One file each in `components/shared/layout/`, built from base components only, each taking its data as props and each with its skeleton:
  - `Sidebar`: the prototype's structure (company card, search, groups with muted labels, items with one icon, the active item raised with its accent bar on the start edge, count badges with a screen-reader meaning, the subscription card at the bottom). Sections and items come from props; a section with no item is not drawn; a count is drawn only when given.
  - `TopBar`: across the content panel, from start to end: the sidebar toggle (phone and tablet), the company name, `BranchYearSwitch`, `UserMenu` at the end.
  - `UserMenu`: the user's name and role, "حسابي", "تسجيل الخروج".
  - `BranchYearSwitch`: two selects; the choice kept in the browser per user id, never sent to the server; hidden while no list is given.
- **`PK-00-P4-07`.** `app/layout/AppShell.tsx`: the page ground, the sidebar on the start side, the content panel with the top bar, the banners, then the page. `navigation.ts` holds the navigation table of S1-06 part 1 as data (section, item key, route, ability, icon) and filters it with `can`; `home.ts` picks the first item the user may open; the platform owner gets the platform navigation only. The three banners in their order (read-only company with "تجديد الاشتراك" for `subscription.manage`, trial days left, email not verified). The skip link "انتقل إلى المحتوى" as the first Tab stop. The drawer below the tablet width, opening from the start side, with the switches at its top. The keys of S1-06 part 7 (Up and Down between items, Left opens and Right closes a section, `/` to the page's search, Escape). `/` sends home; a `401` to `/login` with the return path; `require_two_factor` without two-factor to `/account/two-factor`; a read-only company makes `can` false for every ability that writes except `subscription.manage` and `data.export` (V-33 keeps the subscription routes and export open), so every other write button disappears in one place; a test covers both the hidden and the kept abilities.
- **`PK-00-P4-08`.** `StateBlock` (UI-4 gives its contract) and `app/errors/ErrorPage.tsx` with the five variants of S1-14: 403, 404, 500 (the generic message, no code line), offline, subscription expired ("تجديد الاشتراك" only for `subscription.manage`); the `*` route; `ErrorBoundary` showing the variant when a page fails to load; focus moved to the variant's heading; each variant inside the shell and on a plain page.

#### Rules

- Section 1.5 in full. The shell pieces are not among the 14 shared components (C6) and use base components only.
- No Arabic in the components: labels from `ar.json`, the navigation's items by key.
- No count, figure or state invented: what the API does not give yet is not drawn.
- The accent marks the active item and nothing else in the shell.
- The content panel and its depth are drawn once, here; no screen draws its own panel.

#### States

The shell's skeleton while `/me` loads; each of the six mocked users (owner, accountant, data entry, viewer, platform owner, read-only company); each banner; the drawer open and closed; the switches hidden and shown; the five error variants inside the shell and on a plain page; `StateBlock` loading, empty and error.

#### Check

- The step's tests first (named in PK-00), seen to fail, then passing; `./scripts/check.sh`.
- Screenshots of the shell for each mocked user at `"1440,900"` and `"390,844"`, and of each error variant, read against S1-06 part 1 item by item.
- By keyboard only: the skip link, the sidebar's keys, the drawer, Escape, the user menu.
- UI-CHECK on the result.

#### Hand back

The step's files; the last lines of `./scripts/check.sh`; the screenshots; the navigation table as built, compared with S1-06 part 1; anything S1-06 or S1-14 left open.

### UI-3B The page foundations and the flows

Steps: `PK-00-P4-09` (list, report, dashboard, the statistics strip), `PK-00-P4-10` (simple form, document form, document view, tree, settings, the public card page), `PK-00-P4-11` (flows F1 to F6), `PK-00-P4-12` (the owner's approval).

#### Purpose

Build the nine foundations of section 1.3 with placeholder data, link them into the six flows of plan section B11 as clickable wireframes, and show the owner the style, the foundations and the flows before any shared component is built on them. Changing them now costs minutes; later it costs a pass over every screen (plan B3).

#### Read first

- Section 1 of this file, above all 1.3.
- `docs/ui-references.md` R1 (every region) and R2; conventions C6 (the five pattern screens).
- Plan section B11 (the flows and the life of each document).
- The layout part of each pattern screen: the users list and the user form in [S1](screens/S1.md); the journal entry form, the journal entry view and the general ledger in [S2](screens/S2.md); [S3](screens/S3.md) section 1.1 (statistics strip and bulk bar); [S4](screens/S4.md) section 1.3 (charts on dashboards).
- `prototype/src/features/sales-invoices/page.tsx`, `components/shared/stats-strip.tsx`, `bulk-bar.tsx`.

#### Build

- **`PK-00-P4-09`.** `ListPage`, `ReportPage`, `DashboardPage` and `StatsStrip` (the prototype's inset tray with up to four raised tiles; each tile a label, a figure, a unit, and the comparison "عن الفترة السابقة" with the change in `<bdi dir="ltr">`; figures from props; two a row on a phone). `ReportPage`'s report bar is the one every report copies: date range with three quick choices, branch, cost center, the currency view (disabled "عملة الأساس"), the subject (account or party) when the report has one, and "عرض". Shown on `/dev/foundations/list`, `/report`, `/dashboard`; the list page also shows one dialog form (section 1.3).
- **`PK-00-P4-10`.** `AuthPage`, `FormPage`, `DocumentFormPage`, `DocumentViewPage`, `TreePage`, `SettingsPage`, each on `/dev/foundations/*`. Each region is a named slot (`header`, `toolbar`, `strip`, `table`, `lines`, `totals`, `aside`, `actions`), and the foundation owns its spacing and its phone behaviour (the bottom bar of the forms, the totals fixed above it on a document form, tabs that scroll sideways).
- **`PK-00-P4-11`.** `/dev/flows/f1` … `/f6`: each page of a flow is a foundation filled with placeholder data from MSW, names the screen code it stands for, and links to the next page as plan B11 lists it. No real screen is built.
- **`PK-00-P4-12`.** `frontend/e2e/design-review.spec.ts` takes the screenshots of every dev page at 1440 and 390 wide with the chosen accent and typeface, and of the style guide, one list page and one document form with each of the four accent and typeface pairs, into `docs/design-review/`. The owner sees them, chooses, and asks for changes; the choice is set in the tokens, changes are made in tokens or foundations only, and the screenshots are taken again until the owner approves. The date, the accent and the typeface go into conventions C6 under "Decided by the owner".

Placeholder data looks real: Arabic company and party names, invoice numbers like `SI-2026-00042`, amounts of different lengths with a negative and a zero, a draft, a posted and a reversed state, a locked period.

#### Rules

- Section 1.5 in full. A foundation is built from base components and the shell pieces; it holds no business logic and no endpoint.
- Every region of R1 that our program uses has its place (R1, "How we use it"); what R1 marks "not used" is not built.
- One primary action per page, in the `PageHeader` or the toolbar, never both.
- Placeholder figures are typed as the API's strings and are never computed in the page.
- The approval is the owner's, or is given under the owner's delegation and recorded as such: nothing after `PK-00-P4-12` starts before it is recorded.

#### States

For each foundation: loading (its own skeleton), empty (with its next action), error (with retry), data, read-only; on the document form also saving and unsaved changes; on the list also rows selected with the bulk bar and the strip hidden.

#### Check

- The step's tests first; `npx playwright test e2e/flows.spec.ts --trace off` for `PK-00-P4-11`; `./scripts/check.sh`.
- Screenshots of each foundation and each flow page at 1440 and 390, read side by side: the same header, the same spacing, the same table, the same buttons on every page.
- UI-CHECK on the result.

#### Hand back

The step's files; the screenshots; for `PK-00-P4-12`, the owner's choice and date as written into C6, and the list of changes asked and made.

### UI-4 The 14 shared components

Steps: `PK-00-P4-13` (`PageHeader`, `StatusBadge`, `ConfirmDialog`, `Toast`), `PK-00-P4-14` (`FormField`, `MoneyInput`, `DateInput`), `PK-00-P4-15` (`DataTable` part 1), `PK-00-P4-16` (`DataTable` part 2, `FilterBar`), `PK-00-P4-17` (`EntityPicker`), `PK-00-P4-18` (`LinesEditor`), `PK-00-P4-19` (`TotalsPanel`, `PrintLayout`). `StateBlock` is built earlier, in `PK-00-P4-08` (UI-3), with the contract below.

#### Purpose

Build, after the owner's approval, the 14 components every screen calls, one file each in `src/components/shared/`, from base components only, so that no screen styles a button or builds a table by itself. Each shows every state on `/dev/components`.

#### Read first

- Conventions C6 ("The 14 shared components", "Tables", "Forms"); section 1 of this file.
- [S1](screens/S1.md) section 1.1 (types and components) and 1.2; the fields and columns tables of the pattern screens (the users list, the user form, the journal entry form, the journal entry view, the general ledger).
- `prototype/src/components/shared/data-table.tsx`, `bulk-bar.tsx`, `document-status.tsx`.
- AlignUI's base components in `src/components/ui/` and the public description of AlignUI's data table (TanStack Table on `table.tsx`).

#### Build

Every component takes its texts as translation keys or as already-translated props, and its data as props; none calls an endpoint except `DataTable`, `EntityPicker` and `PrintLayout` (for the company header).

| Component | Contract | Keyboard and access |
| --- | --- | --- |
| `PageHeader` | `title`, optional `line`, `status` (a `StatusBadge`), `unsaved` (shows "تغييرات غير محفوظة"), `mainAction`, `actions`, `menu`. One main action at most | The title is the page's `h1`; focus lands on it after navigation |
| `StatusBadge` | `kind` (`entry`, `invoice`, `voucher`, `cheque_in`, `cheque_out`, `period`, `year`, `subscription`, `user`, `record`) and `state`; the word from `ar.json` (S3 section 1.2, S5 section 1.3), the soft colour from the meaning tokens, plus `overdue` beside an invoice state | Never colour alone: the word is the badge |
| `ConfirmDialog` | `title`, `body` (the sentence of what will happen, with numbers from the API), `confirmLabel`, `tone` (`neutral`, `error`), `onConfirm` (async, busy while it runs), optional `typeToConfirm` (the company's name, for a block) | Focus on "إلغاء"; Escape cancels; Enter on the confirm button confirms |
| `Toast` | `show({ message, tone })`, closes by itself after a few seconds | `aria-live="polite"`; never for an error that needs action (that goes to the message area) |
| `StateBlock` | `state`: `loading` with a `shape` (`list`, `form`, `document`, `report`, `tree`, `cards`), `empty` with `text` and `action`, `error` with `message` and `onRetry` | The error's retry is a real button; loading is `aria-busy` |
| `FormField` | `name` (the form field and the server error key), `label`, `hint`, `required`; wraps any layer-2 control or `MoneyInput`, `DateInput`, `EntityPicker`; shows the field's error from React Hook Form or from the server's `errors` | Label linked to the control; error linked by `aria-describedby`; focusable from the error summary |
| `MoneyInput` | `value: Money`, `onChange(Money)`, `currency: { code, decimal_places }`; accepts digits, one point and a leading minus only where allowed; at most four decimals; pads to the currency's places on blur by string; never a number | `dir="ltr"`, `inputMode="decimal"`, tabular figures, the currency code beside it |
| `DateInput` | `value: 'YYYY-MM-DD'`, `onChange`; shows and accepts `dd/mm/yyyy`; a calendar popover with Arabic month names, weeks from Saturday | Typing works without the calendar; the calendar's arrows mirrored |
| `EntityPicker` | `endpoint`, `params` (fixed filters such as `filter[postable]=1`), `value` (id), `onChange(entity)`, `display` (`code` and `name` fields), optional `createAction` ("عميل جديد" with `returnTo`) | Opens on typing or Alt+Down; searches the server with `search=` after typing stops; finds by code or by name; Enter picks, Escape closes; code in `dir="ltr"` |
| `LinesEditor` | `name` (the React Hook Form field array, `lines`), `columns` (each a key, a header, a control from the table of section 1.4, a width, `readOnly`, `visible(line)`, `under`: drawn in the cell of the column before it, in the table only, decision 157), `newLine()`, `minLines`, `rowMenu` ("تكرار السطر", "حذف السطر"); shows the server error of `lines.n.field` on its cell; read-only cells show what the preview returned | Tab in visual order; Enter in the last editable cell of the last line adds a line and focuses its first editable cell; Up and Down to the same cell of the next line when no picker is open; Ctrl+Delete removes a line; holds no arithmetic |
| `TotalsPanel` | `rows: { label, amount: Money \| null, currency, emphasis?: 'total' \| 'difference' }[]` and `balanced?: boolean` from the API (the preview's `balanced`, a report's own flag); when `balanced` is false the `difference` row shows the error colour and the word "غير متوازن", otherwise it shows quietly; the panel never inspects an amount to decide | Amounts flush right in one column; announced politely when they change |
| `PrintLayout` | `title`, `number`, `status`, `children`, optional `footer`; the company's name, details and logo from `company_header` of `GET /api/v1/me` and `GET /api/v1/settings/logo` when `has_logo` is true (decision 45; never `GET /api/v1/settings`, which is the owner's only); `src/styles/print.css` for A4 | The print rules of section 1.5 |
| `FilterBar` | `fields`: `search`, `select`, `dateRange` (with the three quick choices), `picker`, `toggle`; each writes its URL parameter (`search`, `filter[…]`) and sends the table to page 1; "مسح التصفية"; on a phone one "تصفية" button opening a sheet | Search waits for typing to stop; `/` focuses search |
| `DataTable` | Specified in full below | Rows are links: Enter opens; the checkbox is for the bulk bar only |

**`DataTable`, in full.** It wraps AlignUI's `table.tsx` with TanStack Table in manual mode: the server sorts, filters and pages.

```ts
type ColumnType = 'text' | 'money' | 'date' | 'status' | 'code' | 'actions';

type Column<Row> = {
  key: string;                       // the API field, dotted for nested: 'partner.name'
  header: string;                    // translation key: 'invoices.columns.total'
  type: ColumnType;
  sortable?: boolean;                // sends sort=key, then sort=-key
  width?: 'xs' | 'sm' | 'md' | 'lg' | 'fill';
  currency?: 'base' | ((row: Row) => { code: string; decimal_places: number }); // money: the base currency of /me, or per row
  status?: StatusKind;               // status: the word set of StatusBadge
  href?: (row: Row) => string;       // code or text: a link inside the cell
  actions?: (row: Row) => RowAction[]; // actions: the row menu, already filtered by can()
};

type DataSource<Row> =
  | {
      queryKey: readonly unknown[];
      endpoint: string;              // '/api/v1/invoices'
      params?: Record<string, string>; // fixed filters: { 'filter[type]': 'sales_invoice' }
    }
  | { rows: Row[] };                 // rows already in hand (the import check, S5): paged in the browser, never sorted there

type BulkAction = {
  key: string;
  label: string;                     // translation key
  icon: RemixiconComponentType;
  tone?: 'neutral' | 'error';
  enabled?: (rows: unknown[]) => boolean; // e.g. every ticked row is a draft
  run: (ids: number[]) => Promise<BulkResult>; // the bar reports done and failed rows
};

type DataTableProps<Row> = {
  caption: string;                   // translation key, read by screen readers
  columns: Column<Row>[];
  source: DataSource<Row>;
  perPage?: 25 | 100;                // 100 for reports that page lines
  rowHref?: (row: Row) => string;
  bulkActions?: BulkAction[];        // none: no checkbox column
  totals?: boolean;                  // shows meta.totals under a double rule
  empty: { text: string; action?: React.ReactNode };
  tree?: TreeOptions;                // added by the step of the first tree screen (section 3)
};

// A report row may carry `row_kind` from the API: 'opening', 'closing', 'page_opening', 'group',
// 'subtotal' or 'line'. DataTable draws each kind in its weight (label weight, double rule above a
// subtotal) and never computes one.
```

Inside it, and nowhere else: the request (`page`, `per_page` 25 by default and 100 at most, `sort`, the source's `params` and the URL's `filter[…]` and `search`); the four states through `StateBlock`; the pager from `meta.total` ("الصفوف في الصفحة", the pages, "1–25 من 30"); money columns flush right in `dir="ltr"` with tabular figures and the currency in the header; dates `dd/mm/yyyy`; status through `StatusBadge`; user text in `<bdi>`; an empty cell as "—"; the selected row's tint and bar; the floating bulk bar with the count, the passed actions and "إلغاء التحديد", ticking kept for the current page only; the totals row from `meta.totals`; the choice of visible columns ("الأعمدة"), kept in the browser per user; on a phone, each row as a card with the first three columns and the first money column.

A screen declares a table in under twenty lines:

```tsx
const columns: Column<Invoice>[] = [
  { key: 'number', header: 'invoices.columns.number', type: 'code', sortable: true },
  { key: 'invoice_date', header: 'invoices.columns.date', type: 'date', sortable: true },
  { key: 'partner.name', header: 'invoices.columns.customer', type: 'text', width: 'fill' },
  { key: 'total', header: 'invoices.columns.total', type: 'money', currency: 'base', sortable: true },
  { key: 'status', header: 'invoices.columns.status', type: 'status', status: 'invoice' },
];

export function SalesInvoicesTable() {
  return (
    <DataTable caption='invoices.sales.caption' columns={columns}
      source={{ queryKey: ['invoices', 'sales'], endpoint: '/api/v1/invoices', params: { 'filter[type]': 'sales_invoice' } }}
      rowHref={(r) => (r.status === 'draft' ? `/sales-invoices/${r.id}/edit` : `/invoices/${r.id}`)}
      bulkActions={[printSelected, exportSelected, deleteDrafts]} empty={{ text: 'invoices.sales.empty' }} />
  );
}
```


#### Rules

- Section 1.5 in full. A shared component imports only from `components/ui/`, `utils/`, `hooks/`, `lib/` and other shared files; it never imports a Radix package directly.
- One file per component (`DataTable` may keep its parts in `data-table/`); a new need is a new prop or variant in that file, with its test.
- No component calculates money; `TotalsPanel` and the totals row show what they are given.
- `/dev/components` (`app/dev/Components.tsx`) shows each component in every state with realistic Arabic data; after `PK-00-P4-19` it shows all 14 and the owner has seen it.

#### States

Each component's own states on `/dev/components`: `DataTable` loading, empty, error, data, sorted, paged, rows ticked with the bulk bar, a failed bulk row, the totals row, the phone cards; `EntityPicker` closed, searching, results, no match, error; `LinesEditor` two empty lines, many lines, a line in error, read-only cells; `MoneyInput` empty, typed, a fifth decimal refused, read-only; `ConfirmDialog` idle and busy; `TotalsPanel` balanced and not; `PrintLayout` one page and three pages.

#### Check

- The step's tests first (named in PK-00), seen to fail; `./scripts/check.sh`; `npx playwright test e2e/print.spec.ts --trace off` for `PK-00-P4-19`.
- The example screen above compiles and is under twenty lines.
- Screenshots of `/dev/components` at 1440 and 390; keyboard only through each component.
- UI-CHECK on the result.

#### Hand back

The step's files; the last lines of `./scripts/check.sh`; the screenshots; each prop added beyond this contract, with its reason.

### UI-S1 A foundation screen

Steps: the `P4` steps of PK-01, PK-02 and PK-03 that build a screen of [S1](screens/S1.md).

#### Purpose

Build one foundation screen from its part of `docs/screens/S1.md`: sign-in and registration, the user's account, users and roles, branches, company settings, the audit log. S1-08 is the pattern for every list and S1-09 for every simple form: the owner approves each before other screens copy it (conventions C6).

#### Read first

- Section 1 of this file, then UI-4 (the contracts) and UI-CHECK.
- [S1](screens/S1.md) section 1 and the screen's part, all eight parts; the rules it names in [rules](rules.md); the step in its package file.
- For a list or a simple form that is not a pattern screen: the built S1-08 or S1-09, to copy their structure.

#### Build

Follow section 1.4 part by part: route and guard, `schema.ts`, `api.ts`, `Page.tsx` on its foundation, the keys in `ar.json`, the tests from part 8.

| Screen | Foundation | Shared components | Special cases |
| --- | --- | --- | --- |
| S1-01 Login | `AuthPage` | `FormField`, `StateBlock` | The password is cleared after a failed attempt; `429` shows the wait from `Retry-After`; a correct password with two-factor goes to S1-05 |
| S1-02 Register company | `AuthPage`, two sections | `FormField` | The base currency select states that it can change in S1-12 only until the first posted entry (V-09); F2 starts here |
| S1-03 Forgot password | `AuthPage` | `FormField` | The same answer whether the email exists or not |
| S1-04 Reset password | `AuthPage` | `FormField` | Token and email from the URL, never shown |
| S1-05 Two-factor challenge | `AuthPage` | `FormField` | Code in `dir="ltr"` with `autocomplete="one-time-code"`; the recovery-code switch |
| S1-07 My account | `SettingsPage`, four tabs | `FormField`, `DataTable` (sessions), `StatusBadge`, `ConfirmDialog`, `Toast` | The QR code and setup key; recovery codes shown once with "نسخ" and "تنزيل", never kept in the query cache; "إيقاف التحقق الثنائي" hidden when the company requires it |
| S1-08 Users list | `ListPage` (pattern) | `PageHeader`, `FilterBar`, `DataTable`, `StatusBadge`, `ConfirmDialog` | The pattern list: approved by the owner before other lists copy it |
| S1-09 User form | `FormPage` (pattern) | `PageHeader`, `FormField`, `StatusBadge`, `ConfirmDialog`, `Toast` | The pattern simple form: approved by the owner before other forms copy it |
| S1-10 Roles | `ListPage`, read-only | `PageHeader`, `CheckMatrix` (in `DataTable`'s folder, decision 61) | Cells "نعم" with a check icon or "—"; grouped rows; the user count links to the users list filtered by role; one card per role on a phone |
| S1-11 Branches | `ListPage` with a dialog form | `PageHeader`, `FilterBar`, `DataTable`, `FormField`, `StatusBadge`, `ConfirmDialog`, `Toast` | The dialog form of section 1.3; the main branch cannot be turned off |
| S1-12 Company settings | `SettingsPage`, three tabs | `FormField`, `DataTable` (numbering, read-only), `EntityPicker` (default taxes), `ConfirmDialog`, `Toast` | The logo upload with its type and size told first; the numbering tab opens on the shell's year; the base currency disabled once locked; the F2 link |
| S1-13 Audit log | `ListPage`, read-only | `PageHeader`, `FilterBar`, `DataTable`, `StatusBadge` | Opens on the last 7 days, range at most 92; opened from a document's "السجل" link with its filter; old and new values shown side by side in `<bdi>` |

#### Rules

- Section 1.5 in full. The public screens have no shell and no sidebar; they never show whether an email exists.
- Passwords, codes and recovery codes are never logged, never kept in the query cache and cleared from the form after use.
- The read-only company: S1-07 hides only the profile tab's save; the password, two-factor and sessions actions stay, because V-33 exempts them (its part 4; owner's decision 3).

#### States

The four states of S1 section 1.2 and the screen's part 4; on the auth pages also submitting and too many attempts; on forms also saving, unsaved changes and the `422` summary.

#### Check

UI-CHECK in full, with the screen's part 8 as its tests.

#### Hand back

UI-CHECK's report for the screen.

### UI-S2 An accounting screen

Steps: the `P4` steps of PK-04 and PK-05.

#### Purpose

Build one accounting screen from its part of `docs/screens/S2.md`: the chart of accounts, currencies and rates, fiscal years and periods, journal entries, cost centers, the general ledger. Three pattern screens are here, approved by the owner before others copy them: S2-06 for every document form, S2-07 for every document view and print, S2-09 for every report.

#### Read first

- Section 1 of this file, then UI-4 and UI-CHECK.
- [S2](screens/S2.md) and the screen's part, all eight parts, and the endpoint descriptions it points at (the accounts in S2-01, the currencies and the latest rate in S2-03); [S1](screens/S1.md) section 1 for the shared rules; conventions C2 (money and rates) and C4 (the error shape); rules section 6 (each error code, its status and its Arabic message); the rules the screen names; the step in its package file.
- For a document form, view or report: the built list and simple-form pattern screens of S1.

#### Build

Follow section 1.4 part by part.

| Screen | Foundation | Shared components | Special cases |
| --- | --- | --- | --- |
| S2-01 Chart of accounts | `TreePage` | `PageHeader`, `FilterBar`, `DataTable` in tree mode, `DateInput`, `StatusBadge`, `ConfirmDialog` | Tree mode is added to `DataTable` first (children loaded when a group opens, each with its skeleton and retry, the chevron mirrored); a search turns the tree into a flat paged list with each account's path; no "تعطيل" or "حذف" on a system account; the F2 link |
| S2-02 Account form | `FormPage` | `PageHeader`, `FormField`, `EntityPicker` (parent), `ConfirmDialog`, `Toast` | Opened with `parent_id`; type, group, normal balance and currency disabled with their line once the account has postings |
| S2-03 Currencies and rates | `ListPage`, two panes | `PageHeader`, `DataTable` (two), `FormField`, `DateInput`, `StatusBadge`, `ConfirmDialog` | Rates in `dir="ltr"` with eight decimals kept as strings; the base currency's pane says "سعر عملة الأساس 1 دائماً"; on a phone the rates are their own route with a back arrow pointing to the start |
| S2-04 Fiscal years and periods | `ListPage`, master-detail | `PageHeader`, `DataTable` (two), `FormField`, `DateInput`, `StatusBadge`, `ConfirmDialog` | One action per period row (lock the first open, open the last locked); the year-close dialog lists the failing check and disables its button; locked shown with the `locked` meaning colour and its word |
| S2-05 Journal entries list | `ListPage` | `PageHeader`, `FilterBar`, `DataTable`, `StatusBadge`, `ConfirmDialog` | A draft opens the form, a booked entry the view; a draft shows "مسودة" and "—" for its number; the shell's branch and year as default filters |
| S2-06 Journal entry form | `DocumentFormPage` (pattern) | `PageHeader`, `FormField`, `DateInput`, `EntityPicker` (account, partner, cost center), `LinesEditor`, `MoneyInput`, `TotalsPanel`, `StatusBadge`, `ConfirmDialog`, `Toast` | Below |
| S2-07 Journal entry view and print | `DocumentViewPage` (pattern) | `PageHeader`, `DataTable` (lines), `TotalsPanel`, `StatusBadge`, `ConfirmDialog`, `PrintLayout`, `Toast` | Actions by the API's `can`; the reversal dialog with its sentence; each line links to the ledger; the source document's number links to it; print and PDF |
| S2-08 Cost centers | `TreePage` with a dialog form | `PageHeader`, `FilterBar`, `DataTable` in tree mode, `FormField`, `EntityPicker` (parent), `StatusBadge`, `ConfirmDialog` | The empty state explains what cost centers are for |
| S2-09 General ledger | `ReportPage` (pattern) | `PageHeader`, `FilterBar` (the report bar), `DataTable` with totals, `DateInput` | Below |

**S2-06, the document-form pattern.**

- The `LinesEditor` columns, in order from the start: #, account, partner (visible when the account is a control account), cost center, line description, currency, rate (visible when the currency is not the base), debit, credit, base debit and base credit (read-only, from the preview). The account picker sends `filter[postable]=1&filter[exclude_reserved]=1`; the cost-center picker `filter[postable]=1`.
- The preview: `POST /api/v1/journal-entries/preview` 400 ms after an account, currency, rate or amount changes, with the whole form; one request at a time (a newer one cancels the older); its `lines[].base_debit`, `base_credit`, `total_debit`, `total_credit`, `difference` and `rounding_line` fill the read-only cells and the `TotalsPanel` as given. A line the server cannot read yet is left out by the server; the screen never fills a gap itself.
- The keys of part 7, among them: typing a debit empties the credit of that line and the other way round; `=` in an empty debit or credit cell writes the last preview's `difference` (the server's string, with its sign turned by choosing the side, never a calculation); Ctrl+Enter opens the posting confirmation.
- Posting saves first (`POST` or `PUT`), stops on a failed save, then opens the `ConfirmDialog` with the sentence of part 3, its numbers from the last preview, then calls `…/post`.
- Errors: a `422` carries `errors` keyed by field, with `lines.{n}.{field}` where `n` is the 0-based index in the sent `lines` array; each shows on its cell and in the summary. A `409` or `423` (rules section 6 gives each code's status) goes to the message area, except that a code whose `errors` names a field (as `period_locked` names `entry_date`) shows beside that field too. The Arabic text is the API's `message`; the screen adds none.
- The attachments panel arrives with PK-07 and is placed by its step, not here.

**S2-06 decisions every document form copies.** Where the screen file leaves a choice, take this one:

- **Data the lines need.** The account picker's rows carry `code`, `name_ar`, `is_control` and `currency` (S2-01's `GET /api/v1/accounts`). The currencies list (`GET /api/v1/currencies`) is loaded once per form and gives `is_base` and `decimal_places`; the base currency is the one with `is_base`, its rate is sent as `1` and its rate cell is not shown. `MoneyInput` on a line takes that line's currency.
- **When a field changes.** A new account sets the line's currency to the account's currency, else the base, and clears a partner the new account does not take; typed amounts stay. A new currency, or a new entry date, fetches `GET /api/v1/exchange-rates/latest` for each foreign line whose rate the user did not type; a typed rate is kept. With no rate for the date the cell stays empty with the hint "لا يوجد سعر لهذا التاريخ", and the save answers `rate_required`.
- **Conditional columns.** The partner and rate columns are shown when at least one line needs them; on a line that does not, the cell shows "—" and Tab skips it.
- **The preview.** It runs 400 ms after an account, currency, rate, amount or the entry date changes, not while every line is still empty, and not during a save or a posting. Each request carries the lines in their current order; the answer's `line_no` is the 1-based position in that order. A newer request cancels an older one, and an answer for an order that has changed since (a line added, removed or duplicated) is dropped. On edit the form is filled from `GET`, including the base cells and totals, and one preview runs at once for the difference and the rounding line. A failed preview keeps the last answer in the base cells and the totals, marked "المجاميع غير محدَّثة" with "إعادة المحاولة".
- **The `=` key.** It works on a line in the base currency only, when the last preview is current: it writes the preview's `difference` without its sign into the side that brings the difference to zero (credit when the debit is larger, debit when the credit is larger). On a foreign line, or while a preview is pending, it does nothing.
- **Posting.** Ctrl+Enter is the same as "ترحيل"; "ترحيل" is shown only for `journal.post` and is not disabled by an unbalanced preview (the server answers `entry_unbalanced`). After the save, one preview of the saved entry runs and its numbers fill the sentence; N counts the saved lines; a rounding line is named after them as its own phrase; the period's name comes from the preview's `period` (section 3, point 13). Cancelling the confirmation leaves the saved draft on `/journal-entries/:id/edit` with "تم حفظ المسودة"; a `422` from `…/post` shows like a save's.
- **Unsaved changes.** The form is compared with the last saved or loaded values; a new form with two empty lines is not changed. The guard covers navigation inside the app and closing or reloading the tab; the redirect after `entry_not_draft` skips it.
- **Line menu.** "تكرار السطر" copies every field of the line, amounts included, right under it; "حذف السطر" is hidden on the last remaining line; "حذف المسودة" is hidden until the entry has an id.
- **Focus.** A new entry starts on the date; a draft on the account cell of the first line with no account, else on the date.
- **Numbers.** Western digits, a thousands separator, a leading minus in `dir="ltr"`, the currency's places, dates `dd/mm/yyyy` in the sentence as well.
- **Phone.** Below the shell's tablet width the lines are cards and Up and Down do not apply; the bottom bar holds "حفظ كمسودة", "ترحيل" and the menu.
- **Tests.** Each acceptance example of part 8 is a Vitest test with Testing Library and MSW; the keyboard rules of part 7 are tested in the same file; flow F6 is a Playwright test once the general ledger exists.

**S2-09, the report pattern.** The report bar of `ReportPage` with the account and "عرض" that applies the filters to the URL, so a ledger can be reloaded and shared; the account strip with its four figures from the API; the opening row, the lines, the closing row; the running balance from the API; the next page continues from the API's `page_opening_balance`; print through the PDF, export to Excel; on a phone the filters in a sheet.

#### Rules

- Section 1.5 in full. Money and rates stay strings from the input to the request.
- The base columns, the totals and the difference are read-only and come from the preview only.
- A booked entry is never editable: its edit route redirects to the view (R-02).
- The posting confirmation always says what will be booked, in words and numbers.

#### States

The four states and part 4 of the screen; on the form also two empty lines on a new entry with focus on the date, saving, unsaved changes, a preview that failed (the totals keep the last answer and say so), and the read-only redirect; on the view the posted, reversed and reversing banners; on the report a range over 366 days refused, and no account chosen yet.

#### Check

UI-CHECK in full. For S2-06, S2-07 and S2-09 also the owner's approval of the pattern, with the screenshots at 1440 and 390.

#### Hand back

UI-CHECK's report; for a pattern screen, the owner's approval or the changes asked.

### UI-S3 A trade screen

Steps: the `P4` steps of PK-06, PK-07 and PK-08.

#### Purpose

Build one trade screen from its part of `docs/screens/S3.md`: parties, taxes, cash boxes and banks, invoices, returns, vouchers, cheques, the statement of account, debt aging. Its forms copy the document-form pattern of UI-S2, its views the document-view pattern, its reports the report pattern, and its lists the list pattern of UI-S1, through the same foundations and shared components; nothing is designed again.

#### Read first

- Section 1 of this file, then UI-4 and UI-CHECK.
- [S3](screens/S3.md) section 1 (the statistics strip, the bulk bar, the documents and their badges, the flows F3 to F5) and the screen's part; [S1](screens/S1.md) section 1; rules section 4 for the entry each document books; the step in its package file.
- The built pattern screen the screen copies.

#### Build

Follow section 1.4 part by part. Every list of S3 follows S3 section 1.1: the toolbar with "عرض الإحصاءات", the statistics strip from `meta.stats` through `StatsStrip`, the bulk bar from the screen's `bulkActions` (print, export, delete drafts only).

| Screen | Foundation | Shared components | Special cases |
| --- | --- | --- | --- |
| S3-01 Parties list | `ListPage` | `PageHeader`, `FilterBar`, `DataTable`, `StatusBadge`, `ConfirmDialog` | The kind from the URL; balances from the API in the base currency |
| S3-02 Party form | `FormPage` | `PageHeader`, `FormField`, `MoneyInput` (credit limit), `EntityPicker`, `ConfirmDialog`, `Toast` | Opened with `returnTo` from a document form; back there with the new party picked |
| S3-03 Taxes | `ListPage` with a dialog form | `PageHeader`, `FilterBar`, `DataTable`, `FormField`, `EntityPicker` (accounts), `StatusBadge`, `ConfirmDialog` | The rate as a percent string |
| S3-04 Cash boxes and bank accounts | `ListPage` with a dialog form | `PageHeader`, `FilterBar`, `DataTable`, `FormField`, `EntityPicker`, `StatusBadge`, `ConfirmDialog` | Balances per account in its own currency, no total across currencies |
| S3-05 Sales invoices list | `ListPage` | `PageHeader`, `FilterBar`, `DataTable`, `StatusBadge`, `ConfirmDialog` | The four figures; "المتأخرة فقط"; the badge متأخرة beside the state; the row menu by state |
| S3-06 Sales invoice form | `DocumentFormPage` | `PageHeader`, `FormField`, `DateInput`, `EntityPicker`, `LinesEditor`, `MoneyInput`, `TotalsPanel`, `StatusBadge`, `ConfirmDialog`, `Toast` | Lines and totals from `POST /api/v1/invoices/preview`; the credit warning in the message area and in the confirmation; "عميل جديد" through `returnTo`; the attachments panel |
| S3-07 Purchase invoices list | `ListPage` | as S3-05 | "رقم فاتورة المورد"; its four figures |
| S3-08 Purchase invoice form | `DocumentFormPage` | as S3-06 | The supplier's invoice number; the account picker without cheque, cash and control accounts; no credit warning |
| S3-09 Invoice view and print | `DocumentViewPage` | `PageHeader`, `DataTable`, `TotalsPanel`, `StatusBadge`, `PrintLayout` | A sales invoice prints as "فاتورة ضريبية" with both tax numbers and `total_in_words` from the API under the total; one screen for the four invoice types; paid, returned and open from the API; the returns section; "تسجيل سند قبض" or "تسجيل سند صرف"; "إنشاء مرتجع" |
| S3-10 Returns list | `ListPage` with the dialog "اختر الفاتورة" | `PageHeader`, `FilterBar`, `DataTable`, `EntityPicker`, `StatusBadge`, `ConfirmDialog` | The return type from the URL; the original invoice linked |
| S3-11 Return form | `DocumentFormPage` | `PageHeader`, `FormField`, `DateInput`, `LinesEditor`, `TotalsPanel`, `StatusBadge`, `ConfirmDialog`, `Toast` | One line per original line, the quantity the only input, sold, returned and returnable from the API; a line with nothing left disabled |
| S3-12 Vouchers list | `ListPage` | `PageHeader`, `FilterBar`, `DataTable`, `StatusBadge`, `ConfirmDialog` | Receipt and payment in one list, the type from the URL |
| S3-13 Receipt voucher form | `DocumentFormPage` | `PageHeader`, `FormField`, `DateInput`, `EntityPicker`, `LinesEditor` (allocations, cheques), `MoneyInput`, `TotalsPanel`, `StatusBadge`, `ConfirmDialog`, `Toast` | Two line areas, allocations and cheques; opened with an invoice already allocated; the unallocated rest from the preview |
| S3-14 Payment voucher form | `DocumentFormPage` | as S3-13 | Outgoing cheques; opened with a purchase invoice |
| S3-15 Voucher view and print | `DocumentViewPage` | `PageHeader`, `DataTable`, `DateInput` (reversal date), `TotalsPanel`, `StatusBadge`, `ConfirmDialog`, `PrintLayout` | The reversing voucher made from here; each cheque links to its detail |
| S3-16 Cheques list | `ListPage` | `PageHeader`, `FilterBar`, `DataTable`, `StatusBadge` | Incoming and outgoing tabs; "مستحق" beside a due cheque; row actions open the cheque's dialogs; no bulk move of a cheque |
| S3-17 Cheque detail and actions | `DocumentViewPage` with action dialogs | `PageHeader`, `DataTable` (history, settled invoices), `FormField`, `DateInput`, `EntityPicker` (bank), `StatusBadge`, `ConfirmDialog` | Only the actions its state allows; each dialog's sentence of what will be booked comes from the API; the history as `DataTable` rows in date order, a vertical list on a phone; "لا يمكن التراجع عن هذه الحركة" |
| S3-18 Statement of account | `ReportPage` | `PageHeader`, `FilterBar` (the report bar), `DataTable` with totals | One party in one chosen currency, with the base closing balance beside it ([S4](screens/S4.md) section 1.2) |
| S3-19 Debt aging | `ReportPage` | `PageHeader`, `FilterBar`, `DataTable` with totals | One row per party, the aging columns from the API, the kind and currency from the URL |

`AttachmentsPanel` is built once by `PK-07-P4-04` in `features/attachments/` from the shared components, and placed by each document form and view that the screen file says has one.

#### Rules

- Section 1.5 in full. The state words are those of S3 section 1.2, through `StatusBadge`.
- Never a bulk approve, post, reverse or cheque move.
- Every confirmation of an approval, a posting or a cheque event says what will be booked, with the API's numbers.
- Amounts of two currencies are never added on screen; a list in several currencies shows each amount with its code and no total.

#### States

The four states and part 4 of the screen; the read-only states of an approved, paid, cancelled or posted document; the statistics strip hidden; the bulk bar with a failed row; on cheques each state with its actions.

#### Check

UI-CHECK in full, and the flow the screen belongs to (F3, F4 or F5) clicked from its first page to its last once the package's screens exist.

#### Hand back

UI-CHECK's report.

### UI-S4 A report screen

Steps: the `P4` steps of PK-09, among them `PK-09-P4-01`, which builds the six dashboard widgets.

#### Purpose

Build one report screen from its part of `docs/screens/S4.md`: the dashboard, the reports index, the trial balance, the income statement, the balance sheet, the account statement, the tax report. Every report copies the report pattern of UI-S2 and its report bar; the dashboard is built from widgets.

#### Read first

- Section 1 of this file, then UI-4 and UI-CHECK.
- [S4](screens/S4.md) section 1 in full (which lines a report reads, the currency rule, charts, abilities, flow F6) and the screen's part; [S1](screens/S1.md) section 1; the `dataviz` skill; the step in PK-09.
- The built general ledger, the report every report copies.

#### Build

Follow section 1.4 part by part.

**The widgets** (`PK-09-P4-01`): `StatTile`, `MonthColumnsChart`, `MonthLineChart`, `RankedBars`, `CountList`, `DueList` and their `TableView`, one file each in `src/components/shared/widgets/`, with the chart library that `PK-09-P1-01` writes into conventions C6 (the proposal is Recharts, which draws in SVG). Each takes its data as props, draws the numbers it gets and adds none; one value axis; a legend only for two series, with a direct label on the last point; months from the start side (right) to the end, the value axis on the start side; Arabic month names; colours from UI-2's chart tokens only; a tooltip on hover and focus with the API's value and its currency; "عرض كجدول" with the same rows; a loss carries its word. Charts are never printed.

| Screen | Foundation | Shared components | Special cases |
| --- | --- | --- | --- |
| S4-01 Dashboard | `DashboardPage` | `PageHeader`, `FilterBar` (year, branch, three quick choices), `StatTile`, `MonthColumnsChart`, `MonthLineChart`, `RankedBars`, `CountList`, `DueList`, `DataTable` | The widgets in the order of part 1; links shown by ability; cheques due listed with each amount's own currency and no total; "تحديث" |
| S4-02 Reports index | `DashboardPage`, a grid of link cards | `PageHeader` | Eight cards in their groups, each shown for the ability of its report; a card is a link; the search filters the cards in the browser (the one filter on screen that does not ask the server, because the cards are not data) |
| S4-03 Trial balance | `ReportPage` | `PageHeader`, `FilterBar`, `DataTable` with totals | Level and "استبعاد قيد إقفال السنة"; the unbalanced warning in the error colour with its word; a row opens the general ledger for that account and range; "إقفال الفترة" for `periods.lock` when the range is one period |
| S4-04 Income statement | `ReportPage` | `PageHeader`, `FilterBar`, `DataTable` with subtotals, `MonthColumnsChart` | One chart, profit above and below its zero line, with its table view; the comparison column from the API |
| S4-05 Balance sheet | `ReportPage` | `PageHeader`, `FilterBar`, `DataTable` with subtotals | As of one date; the line for the profit of years not yet closed |
| S4-06 Account statement | `ReportPage` | `PageHeader`, `FilterBar`, `DataTable` with totals | The account's own currency when it has one, with the base closing balance beside it |
| S4-07 Tax report | `ReportPage` | `PageHeader`, `FilterBar`, `DataTable` with totals | Two tables (sales, purchases) and the ledger check; a tax row opens to its invoices through `DataTable`'s tree mode, paged by 100 |

#### Rules

- Section 1.5 in full; [S4](screens/S4.md) section 1.2 for every currency on screen.
- A cost-center filter shows "التقرير مصفّى بمركز تكلفة، فقد لا يتوازن" instead of the unbalanced warning.
- A statement over 1,000 rows is refused by the server; the screen shows its message and asks for a lower level.
- No decorative chart: a chart is drawn only where S4 places one.

#### States

The four states; no subject chosen yet; a range over 366 days refused; the unbalanced warning; a chart with no data (its empty text, not an empty axis); the table view of each chart.

#### Check

UI-CHECK in full; for the widgets also the `dataviz` validator in light and dark and the `ui-ux-pro-max` checklist; flow F6 clicked from the journal entry to locking the period once PK-09's screens exist.

#### Hand back

UI-CHECK's report; for `PK-09-P4-01`, the chart library as written into C6 and the validator's output.

### UI-S5 A platform screen

Steps: the `P4` steps of PK-10 and PK-11.

#### Purpose

Build one platform screen from its part of `docs/screens/S5.md`: the company's own subscription, the import of opening balances, the export of its data, and the four screens of the platform owner.

#### Read first

- Section 1 of this file, then UI-4 and UI-CHECK.
- [S5](screens/S5.md) section 1 (two kinds of screen, the owner never sees a company's books, the subscription words) and the screen's part; [S1](screens/S1.md) section 1; the step in its package file.
- For S5-04, the widgets built in PK-09.

#### Build

Follow section 1.4 part by part.

| Screen | Foundation | Shared components | Special cases |
| --- | --- | --- | --- |
| S5-01 Subscription | `DocumentViewPage` as a detail page | `PageHeader`, `DataTable` (plans, history), `FormField`, `StatusBadge`, `ConfirmDialog`, `Toast` | The usage meters (users, branches) as a meter list: used against the limit, "3 من 5", "بلا حد" with no bar, "وصلت إلى الحد" at the limit; the request dialog; works when the company is read-only |
| S5-02 Data import | `SettingsPage` as a step page | `PageHeader`, `DataTable` (years, rows, errors), `FormField` (file), `ConfirmDialog` | Steps: choose the year, upload, check, import; the check's four figures and its errors by row number from the API; the rows given to `DataTable` as a `rows` source, paged in the browser because the check returns them once; the confirmation's sentence from the API |
| S5-03 Data export | `SettingsPage` as a request page | `PageHeader`, `DataTable` (recent exports), `FormField` (with attachments), `StatusBadge` | A running export asks again every 5 seconds until ready or failed, and stops when the page closes; works when the company is read-only |
| S5-04 Owner dashboard | `DashboardPage` | `PageHeader`, `StatTile`, `MonthColumnsChart`, `CountList`, `DueList` | Recurring revenue per plan currency, never added across currencies; no figure of any company's books |
| S5-05 Companies list | `ListPage` | `PageHeader`, `FilterBar`, `DataTable`, `StatusBadge` | Company state and subscription state as two badges |
| S5-06 Company detail | `DocumentViewPage` with action dialogs | `PageHeader`, `DataTable` (history, platform events), `FormField`, `DateInput`, `StatusBadge`, `ConfirmDialog` | The block asks the company's name typed again (`typeToConfirm`); the meters of S5-01; never a link into the company's data |
| S5-07 Plans | `ListPage` with a dialog form | `PageHeader`, `DataTable`, `FormField`, `MoneyInput` (prices), `StatusBadge`, `ConfirmDialog`, `Toast` | Prices in the plan's own currency |

The meter list of S5-01 and S5-06 is built once, as a widget file in `src/components/shared/widgets/`, by the step of the first screen that needs it, from base components and the `dataviz` method.

#### Rules

- Section 1.5 in full. The platform screens sit in the platform navigation of the shell, have no branch or year switch, and call only `/api/v1/platform/…`.
- The platform owner's screens show no account, entry, party, document or amount of a company's books.
- The subscription words are those of S5 section 1.3.

#### States

The four states; the read-only company on S5-01 and S5-03; each subscription state; an import with errors, with no errors, and done; an export running, ready, failed and expired; a blocked company.

#### Check

UI-CHECK in full; for the platform screens, also a company user opening the route gets the 403 page.

#### Hand back

UI-CHECK's report.

### UI-CHECK The closing check of a screen step

Step: every frontend step closes with it. `PK-00-P4-05` builds the lint rule of line 8 once.

#### Purpose

One check, the same for every screen, so that a screen built in its own session cannot drift from the others. A step is not done until every line below has passed or the step's report says which line did not and why.

#### Read first

- Section 1.5 of this file; the screen's part in its screen file; its package step.
- `.claude/skills/ui-ux-pro-max/references/pro-rules.md` (the pre-delivery checklist) and `references/quick-reference.md` (the web rules).
- `.claude/skills/unslop/references/rtl.md` first, then `references/signs.md` and the checklist at the end of `.claude/skills/unslop/SKILL.md`.

#### Build

`PK-00-P4-05` adds `frontend/eslint-rules/screen-styles.js` to the lint. It fails when a file under `src/features/`:

- imports a package `@radix-ui/*`;
- defines a `tv()` block;
- writes a class outside the layout set (grid, flex, gap, width, column span, order): a colour (`bg-`, `text-` with a colour, `border-` with a colour, `ring-`, `fill-`, `stroke-`), a size (`text-xs` … `text-title-*`, `h-`, `size-` beyond layout), spacing (`p-`, `m-` and their logical forms), a typeface, a weight, a radius or a shadow;
- passes any of those classes in `className` to a base or shared component.

It also fails when a file in `components/shared/` imports a Radix package directly. Each case has a fixture in `eslint-fixtures/features/` that the lint must refuse, and a fixture with `grid`, `gap-4` and `col-span-2` that it must accept.

#### Rules

- Run the lines in order; fix what a line finds and run that line again before the next.
- Never weaken a test, a lint rule or a fixture to pass. A rule that is wrong is changed in its own commit with the reason.
- A finding that belongs to a shared component is fixed in that component, with its test, not in the screen.

#### States

The check covers, for the screen: loading, empty, error, data, read-only, and each role's view.

#### Check

1. **Real API.** The screen works on the real backend with seeded data (`php artisan migrate:fresh --seed`, the demo company) and with none (a newly registered company): every endpoint of part 5 answers, the empty state shows its next action.
2. **Screenshots** at 1440 and 390 wide, with `frontend/e2e/design-review.spec.ts` given the screen's route (`SCREENSHOT_ROUTES=/the/route`), in light; read each one and compare it with part 1 of the screen file, region by region, and with the pattern screen it copies.
3. **The `ui-ux-pro-max` pre-delivery checklist**, every line.
4. **An `unslop` audit**: read `rtl.md`, list every sign of `signs.md` found, one line each with where it lives, and fix them; on a screen with no signs, say so and change nothing.
5. **Keyboard only**: reach and use every action of part 3, in the order of part 7, with the focus always visible.
6. **Each role**: sign in as owner, accountant, data entry and viewer (and the platform owner where it applies) and as a read-only company; the right buttons are present and the others absent, and a route the role may not open shows the 403 page.
7. **`./scripts/check.sh`** ends with `ALL CHECKS PASSED`.
8. **The scan** of `PK-00-P4-05` passes on the screen's files: no Radix import, no `tv()`, no colour, size, spacing or typeface class, no restyled component under `src/features/`.

#### Hand back

For the step's report in Arabic: the screen code; each line with passed, or what it found and what was fixed; the paths of the two screenshots; the last lines of `./scripts/check.sh`; anything not checked, and why.

---

## 3. Points for the owner

The same points are in the [Arabic summary](ar/ui-prompts.md).

1. **Prompts and PK-00 steps.** UI-1 covers three steps (`PK-00-P4-01` to `P4-03`), UI-3 three (`P4-06` to `P4-08`), UI-3B four (`P4-09` to `P4-12`), UI-4 seven (`P4-13` to `P4-19`). The lint rule of `PK-00-P4-05` is written under UI-CHECK, because it is the scan UI-CHECK runs. `StateBlock` is one of the 14 but is built by the error-pages step under UI-3, as PK-00 already decided.
2. **Second candidates.** The second typeface proposed is Noto Sans Arabic with Noto Sans and Noto Sans Mono (the "neutral, everyday" row of unslop's table); the second accent is chosen by UI-2 from the direction lines, of another hue family than the ink teal, never purple, violet or R1's orange. Both are shown beside the prototype's choices in `PK-00-P4-12`.
3. **Fonts are self-hosted**, from `@fontsource` packages, so the security policy (SB-10) allows no outside font host.
4. **Dark mode.** The tokens and the dev pages keep a dark theme working, because AlignUI ships one, but no screen of the plan asks for a theme switch. Version 1 shows the light theme to users; a switch in the user menu is a small later addition if you want it.
5. **What `DataTable` takes, and what is added later.** The PK-00 contract (UI-4) already holds the report rows (`row_kind` from the API: opening, closing, page opening, group, subtotal), `perPage` 100 for reports, and rows already in hand (the import check, paged in the browser). Two things are added later, each in `DataTable`'s own file by the first step that needs it, with its test, never in the screen: the tree mode (chart of accounts and cost centers in PK-04; the tax report's rows that open to their invoices reuse it) The "نعم / —" cell of the roles matrix is not one of them: S1-10 is a fixed matrix read from one answer, with one card per role (a column) on a phone, which `DataTable`'s rows and cards do not fit, so `PK-02-P4-08` builds it as `CheckMatrix` in `src/components/shared/data-table/`, sharing `DataTable`'s cell look (decision 61).
6. **Cheque history as table rows.** S3-17 says "a timeline"; the prompts build it as `DataTable` rows in date order, which becomes a vertical list on a phone, so no new component is needed. A drawn timeline would be a new shared piece.
7. **Two small widgets beyond PK-09's six.** The reports index's link cards are drawn in `DashboardPage`'s grid, and the usage meters of S5-01 and S5-06 become one widget file built by the first screen that needs it.
8. **A read-only company in one place.** `can()` answers false for every ability that writes when the company is read-only, except `subscription.manage` and `data.export`, so every other write button disappears without each screen checking it; the subscription request and the export keep working (V-33). "My account" hides only its profile save and keeps the password, two-factor and sessions actions, which need no ability and which V-33 exempts, as its screen file says; signing out still works.
9. **The screenshot helper.** UI-CHECK takes its two screenshots with `frontend/e2e/design-review.spec.ts` (`PK-00-P4-12`) given the screen's route: `SCREENSHOT_ROUTES` (one or more routes, comma-separated) makes it shoot only those, at 1440 and 390, into `frontend/test-results/design-review/`; before that file exists, the PK-00 steps use `npx playwright screenshot`.
10. **`frontend-design` is not in the repository's skills.** `CLAUDE.md` names it; `.claude/skills/` does not hold it. The prompts use it when the session has it and rely on `ui-ux-pro-max` and `unslop` otherwise.
11. **Amount alignment in the screen files.** S1 section 1.2 and many column tables of S2, S3 and S4 said "end-aligned" for amounts. Settled in `ST-07`: conventions C6 says flush right and wins, every screen file now says flush right, and `scripts/check-docs.py` refuses "end-aligned" in a screen file.
12. **The design-system search of `ui-ux-pro-max`** proposes a dark, green-accented style and a Latin typeface for this product; the prompts use it for its checklist and UX rules only, and take the look from the prototype and R1, which you approved.
13. **The posting sentence needs the period's name.** The sentence of the journal entry form names the period, but the preview answered no period, and a draft has none stored. The prompts read it from a `period` {`id`, `name`} in the preview's answer. Settled in `ST-07`: `POST /api/v1/journal-entries/preview` (S2-06, PK-05) and `POST /api/v1/invoices/preview` (S3-06, PK-07), the two previews whose confirmation names a period, now answer it.
14. **The `=` key on a foreign-currency line.** The journal entry form's `=` fills the preview's difference, which is in the base currency; on a line in another currency that amount is wrong. The prompts allow `=` on base-currency lines only. Filling a foreign line would need the preview to answer a balancing amount per line.
15. **Decisions written for the journal entry form.** A reader given only UI-S2 and the journal entry form's file still had to guess about twenty things (how preview answers match lines, what a new account resets, the unsaved-changes test, the line menu, focus, the error keys). UI-S2 now writes one answer for each, the safest reading, and every document form copies them.
