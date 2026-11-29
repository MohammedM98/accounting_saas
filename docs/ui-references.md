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

## R2. Working patterns from accounting programs

Structure and behaviour to study from the public help pages and product tours of established accounting programs, when writing the screens and UI prompts. Nothing visual is copied from them.

- A report line opens the entries behind it, and an entry opens its document.
- A document is saved as a draft at any time; posting or approving is a separate, confirmed action that says what will be booked.
- A document form is usable from the keyboard: add a line, move between cells, find an account by code or name.
- One "new" entry point for the common documents.
- A search that finds a document by number, a party by name and an account by code.

## Prototype

`prototype/` holds one built screen that follows R1: the sales invoices list, in React with the AlignUI base components. The owner approved its Arabic and asked for depth through layout layers, which it now has. PK-00 builds the real shell and `DataTable` from it.

More references given by the owner are added here as R3, R4, with the same parts: what it shows, its character, how we use it.
