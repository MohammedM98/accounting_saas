# UI references

What the interface is modelled on. We take structure, density and behaviour from these references and build them with our own tokens, our own name and the AlignUI base components. We do not copy a reference's logo, brand colours, icons, texts or images.

## R1. The owner's reference: a product list dashboard (given 29 November 2026)

A screenshot of a web dashboard list page. The image itself is not in the repository; this description is the reference. It is the model for the app shell and for every list screen.

### What it shows, region by region (as drawn, left to right)

**Sidebar** (about 240 px, same light surface as the page, no heavy border)

- Top: workspace card with logo, company name, plan name, and a collapse button.
- Search field with a keyboard shortcut hint.
- Navigation in labelled groups with small muted group labels: a main group (dashboard, the main lists, messages with a count badge), a tools group, a collapsible workspace group with coloured dots and counts.
- One line icon per item, one size, muted; the active item has a slightly raised surface and a thin accent bar on its outer edge.
- Bottom: help, feedback, settings; then one upgrade card.

**Content** (one large rounded panel on a faint grey page)

1. **Page header**: page title on one side; on the other, small icon buttons, the team's avatars, and one outlined "customize" button.
2. **Toolbar**: a view switch, filter, sort, a "show statistics" switch; then customize and export as outlined buttons, and the single primary action as a solid dark button with a plus icon.
3. **Statistics strip**: four figures in one bordered row with dividers, not four separate cards. Each has a small muted label with an info icon, a large figure, and "vs last month" with a small green change badge.
4. **Table**: compact rows of about 44 px; a checkbox column; a muted header row; thin row dividers; numbers in plain columns; status as small soft-coloured badges (green, red, amber); a rating with one icon; a last column that adds a column. A selected row has a soft tinted background and a thin accent bar on its leading edge.
5. **Bulk action bar**: appears floating over the bottom of the table when rows are selected: the count, the actions as text buttons with icons, more, close.
6. **Footer**: rows per page, page numbers with the current page as a solid accent square, go to page.

### Its character

Light, quiet and dense. Surfaces are white and very light grey; borders are hairlines; radius is medium (about 8 on controls, 12 to 16 on panels); shadows are almost absent. Type is one clean sans-serif, small sizes, two weights. There is one dark solid button per screen, and one warm accent (orange) used only for selection, the active page and the active navigation item. Colour otherwise appears only in status badges.

### How we use it

| In the reference | In our program |
| --- | --- |
| Sidebar on the left | Sidebar on the right (right to left); the whole layout is mirrored |
| Workspace card | Company name and plan, opens the company menu |
| Navigation groups | The groups of S1-06: daily work (dashboard, sales, purchases, cash and cheques), accounting, reports, settings |
| Count badge on an item | Counts that need action: draft documents, cheques due, overdue invoices |
| Workspace group with dots | Not used |
| Upgrade card | Subscription state: trial days left, or expired |
| Team avatars and share buttons in the header | Not used; the header holds the branch and fiscal-year switch and the user menu |
| View switch (table view) | Not used in version 1 |
| "Customize" | Choose visible columns |
| Statistics strip | Up to four figures that belong to the list, from the API, with the comparison period named. Example for sales invoices: count, total invoiced, collected, overdue |
| Stock, rating columns | The list's own columns from its screen file |
| Status badges | `StatusBadge` with the document states: draft, approved, partially paid, paid, cancelled, posted, reversed, bounced |
| Bulk action bar | Only safe bulk actions: print, export, delete drafts. Never bulk post or approve |
| "Add column" | Not used |
| Pagination footer | `DataTable` footer: per page, pages, go to page |

### What changes because this is accounting, in Arabic

- Amount columns are flush right so decimal points line up, with tabular figures, the currency named once in the header, negatives and zero shown the same way everywhere, and a totals row where a list has one.
- Rows open the document on click; the checkbox is for bulk actions only.
- A locked period, a posted document and an expired subscription have a clear read-only state.
- Arabic text has no letter spacing and no uppercase labels; group labels are small and muted instead.
- The accent colour and the typeface are chosen in PK-00 (prompt UI-2) for our product; the reference's orange and its typeface are not copied.

### Where it applies

| Page kind | From the reference |
| --- | --- |
| App shell (S1-06) | Sidebar, page panel, header |
| Lists (users, parties, journal entries, invoices, vouchers, cheques, audit log) | The whole page: header, toolbar, statistics strip, table, bulk bar, footer |
| Reports | Header, toolbar and table style; no checkbox column, no bulk bar; a totals row |
| Forms and document forms | Header and panel style, button hierarchy, field density; the lines grid uses the table style |
| Dashboard (S4-01) | The statistics strip style for its figures, the panel style for its widgets |

## Direction

The five lines of `unslop`, written by `PK-00-P4-04` from the product and R1 (prompt UI-2 gave the draft; no line needed a change). The tokens in `frontend/src/styles/tokens.css` follow them, and `/dev/style` shows them.

- **Product.** Cloud bookkeeping in Arabic for small and medium businesses, used all day by an accountant and a data-entry clerk.
- **Character.** Exact, calm, a little warm.
- **World.** The ledger book and its ruled paper, ink, the stamped and signed voucher.
- **Moments.** The difference line of an entry reaching `0.00` before posting; the dashboard's charts.
- **Signature.** The ledger's double rule above every totals row.

### What the tokens hold

- **Neutral ramp.** The grey ramp the owner saw in the prototype, kept, with two steps darkened so every text role reaches 4.5 to 1: the muted text is `#6b6b6b` (it was `#7b7b7b`, under 4.5 on the grey surfaces) and the secondary text `#525252`. The page ground is `#f1f1f1` (`bg-ground`), the panel white, the inset tray `bg-weak-50`. Not tinted: people look at these surfaces all day, and the world shows in the accent and the charts.
- **Accent, two candidates** (`accent-a-*`, `accent-b-*`; `primary-*` points to A, approved in `PK-00-P4-12`, see below):
  - **A, ink teal** `#1a7569`: the prototype's accent, the green-blue of copying ink; quiet and far from the state colours. It sits near the success green (`#1c7747`), which always carries its word.
  - **B, ledger ink blue** `#2e589f`: the blue-black ink a voucher is signed with; more formal. It sits near the information blue (`#3b5fd7`), which always carries its word.
  - Both: white text on the accent 5.5 (A) and 6.8 (B) to 1, accent text on white the same.
- **Meaning colours.** `error`, `warning`, `success`, `information` from AlignUI's state families with their `base` darkened so it reads as text at 4.5 to 1 on every surface and carries a white label at 4.5; `locked` is an alias of the `faded` family. Each is used only with its word.
- **Type, two candidates** (`--font-sans`, `--font-mono` hold A, approved in `PK-00-P4-12`; B is `[data-typeface='b']`), self-hosted from `@fontsource` 5.3.0 in `frontend/src/styles/fonts.css`, so the security policy keeps `font-src 'self'`:
  - **A, IBM Plex Sans Arabic** with IBM Plex Sans and IBM Plex Mono: drawn for interfaces, regular and open letters; the prototype's.
  - **B, Noto Sans Arabic** with Noto Sans and Noto Sans Mono: the most widely read Arabic sans, calmer and rounder.
  - Amounts use the interface face's tabular figures (the `num` utility); `/dev/style` shows the same table in the mono too.
- **Sizes.** AlignUI's scale with Arabic sizes: table text 14 px and more, form and reading text 15 (`paragraph-sm`), captions 13; line height 1.6 for reading text and 1.3 or more for headings and labels; letter spacing 0 on every size. Two weights, 400 and 500.
- **Spacing** Tailwind's 4 px step; **radius** 8 on controls (`rounded-lg`), 16 to 20 on panels (`rounded-2xl`, `rounded-20`); **shadows** `regular-xs`, `-sm`, `-md`, neutral; **table density** `--spacing-table-row` 44 px and `--spacing-table-cell` 12 px; **focus ring** `focus-ring`, the accent, drawn by the three focus shadows (AlignUI drew a 10 % tint, too faint to see).
- **Dark theme.** Kept ready, not shipped (decision 19). On a dark surface a colour light enough to be read as text cannot also carry a white label at 4.5 to 1: the accent and the meaning colours read as text at 4.5 and carry a white label at 3.

### Contrast (`frontend/src/styles/tokens.test.ts`)

Checked in light and dark, with each accent: the three text roles, the accent and every meaning colour on the panel, the tray and the page ground (4.5); the strong and secondary text on `bg-soft-200` (4.5); white on the dark neutral button (4.5); white on the accent and on each meaning colour (4.5 light, 3 dark); each meaning's dark text on its light and lighter tints (4.5); the focus ring on every surface (3). All pass.

### Chart colours (screens S4, 1.3)

From the `dataviz` reference palette, run through its validator (`validate_palette.js`) against the chart surface of each theme:

| Token | Light | Dark | Job |
| --- | --- | --- | --- |
| `chart-series-1` | `#257de0` | `#338ced` | First series |
| `chart-series-2` | `#f47230` | `#e76624` | Second series |
| `chart-rank-1` … `-4` | `#0f4a96` `#2370cd` `#519ced` `#84b9f3` | `#9dc8f7` `#519ced` `#2370cd` `#1757ac` | One-hue ramp for ranked bars, 1 the largest |
| `chart-loss` | `#dc3c3d` | `#eb6263` | Below the zero line, with its word |
| `chart-axis`, `chart-grid` | `stroke-sub-300`, `stroke-soft-200` | the same tokens | Axis and grid |

- Two series, light on `#ffffff`: lightness band, chroma floor, CVD separation (worst ΔE 26.6, protan) and normal-vision floor (35.2) pass; contrast WARN for `#f47230` at 2.88 to 1, so the second series always has its direct label and the table view ("عرض كجدول"), as S4 1.3 requires of every chart.
- Two series, dark on `#171717`: every check passes (CVD 27.5, normal vision 33.3, contrast 3 to 1 or more).
- Series 1 with the loss colour, light and dark: every check passes.
- The rank ramp as an ordinal scale: passes in light (light end 2.06 to 1) and dark (2.56 to 1).

### The approved choice (`PK-00-P4-12`, 30 November 2026)

- **Accent A, ink teal `#1a7569`, and typeface A, IBM Plex Sans Arabic with IBM Plex Sans and IBM Plex Mono.** Approved on 30 November 2026 by the parent session under the owner's delegation of that day ("أعطيك الإذن بالإجابة عني واختيار أفضل المعايير. يمكن تغيير كل الأشياء لاحقا. أكمل العمل."); it is not the owner's personal pick, and the owner may change it at any time (conventions C6).
- **Why A.** The ink teal is the accent the owner saw and liked in the prototype, it is the farthest of the two from the meaning colours that sit beside it (B's blue is close to the information blue), and white on it reaches 5.5 to 1. IBM Plex Sans Arabic is the prototype's face, drawn for interfaces, with open letters at the 13 to 15 px sizes of dense tables, and it ships with a matching Latin and mono from one family.
- **B is kept.** `accent-b-*` and the Noto faces stay in `tokens.css` and `fonts.css` as the documented alternative. `[data-accent='a' | 'b']` and `[data-typeface='a' | 'b']` name each candidate; no screen sets them, and the Noto files are only downloaded where `data-typeface='b'` is set. Changing the choice means pointing `primary-*` and `--font-*` at B in `tokens.css`; no component changes.
- **The screenshots** are in `docs/design-review/`: every dev page of the approved version at 1440 and 390 wide, and the style guide, the list page and the document form with each of the four accent and typeface pairs. `frontend/e2e/design-review.spec.ts` takes them again.

## R2. Working patterns from accounting programs

Structure and behaviour to study from the public help pages and product tours of established accounting programs, when writing the screens and UI prompts. Nothing visual is copied from them.

- A report line opens the entries behind it, and an entry opens its document.
- A document is saved as a draft at any time; posting or approving is a separate, confirmed action that says what will be booked.
- A document form is usable from the keyboard: add a line, move between cells, find an account by code or name.
- One "new" entry point for the common documents.
- A search that finds a document by number, a party by name and an account by code.

## Prototype

`prototype/` holds one built screen that follows R1: the sales invoices list, in React with the AlignUI base components. The owner approved its Arabic and asked for depth through layout layers, which it now has. PK-00 built the real shell (`frontend/src/app/layout/`) and `DataTable` (`frontend/src/components/shared/data-table/`) from it; the prototype stays only as the record of that first screen.

More references given by the owner are added here as R3, R4, with the same parts: what it shows, its character, how we use it.
