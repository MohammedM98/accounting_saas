# Conventions

How every session writes code and plan files, so that work done in separate sessions fits together. Where a line says "default", PK-00 may change it once, in this file, before any package depends on it.

## C0. Which file wins

The plan (`docs/accounting-saas.md`) wins over every other file. For the name and shape of a table, column or state, `docs/database.md` wins. For what is allowed, `docs/rules.md` wins. This file wins for how code is written. A brief explains how to write a file; once that file is written and ticked, the file wins over its brief.

## C1. Language and wording

- Code, identifiers, commit messages, reference files in `docs/`: English.
- Everything the user sees in the program: Arabic, from translation files. No Arabic text inside components or PHP classes.
- Arabic terms are fixed in one glossary (section C9). Use the same word for the same thing on every screen.
- Digits are Western (0–9). Dates are Gregorian, shown `dd/mm/yyyy`, sent and stored `YYYY-MM-DD`. Times are stored in UTC and shown in `Asia/Hebron`.

## C2. Money

- MySQL: `decimal(18,4)` for amounts, `decimal(18,8)` for exchange rates, `decimal(7,4)` for percentages.
- PHP: amounts are numeric strings, calculated with `bcmath` at scale 4 through one helper class `Money` (add, sub, mul, div, compare, round). No `float`, no `(float)`, no `round()` on money, no `+` between amounts.
- JSON: amounts are strings, always four decimals: `"1234.5000"`. The frontend shows them with the currency's decimal places (ILS 2, USD 2, JOD 3) and never calculates with them.
- Rounding is half up. A document line the server calculates (a base amount, quantity × price) is rounded to the currency's decimal places; totals are sums of rounded lines. A typed amount with more decimal places than its currency is refused with `invalid_amount`, never rounded (decision 95).
- Base amount = `round(amount × exchange_rate, currency decimals of the base currency)`. The exchange rate means: one unit of the foreign currency equals this many units of the base currency. The base currency always has rate `1`.
- When the base debit and base credit of a foreign-currency entry differ by rounding only, the difference goes to the system account `rounding`, as its own line. The largest difference that is rounding, in the base currency, comes from the kind of entry, never from a caller: `0.05` for every entry; for the entry of an invoice or a return (`sales_invoice`, `purchase_invoice`, `sales_return`, `purchase_return`) the larger of `0.05` and half of the base currency's smallest unit for each line before the rounding line (`0.005` a line for ILS and USD, `0.0005` for a base of three places), because each line's base amount is off by half a unit at most (decision 165). A larger difference is an error, not rounding.

## C3. Backend structure (Laravel, PHP 8.3)

```
backend/app/Modules/<Module>/
  Models/  Enums/  Services/  Policies/
  Http/Controllers/  Http/Requests/  Http/Resources/
  routes.php
backend/app/Support/         Money, TenantContext, BelongsToTenant, AuditLogger, Sequence
backend/database/migrations  one migration per table, named by package order
backend/database/seeders
backend/lang/ar              validation and message texts
backend/tests/Feature/<Module>/   endpoint tests
backend/tests/Unit/<Module>/      service tests
backend/tests/Rules/              one file per fixed rule: R01Test.php … R12Test.php
backend/tests/Arch/               architecture tests
```

Modules: `Core`, `Accounting`, `Trade`, `Reports`, `Platform`.

- A controller does three things: authorize, call one service method, return a resource. No query building and no arithmetic in controllers.
- Every write goes through a service method wrapped in one database transaction.
- Input is validated in a Form Request. Models list `$fillable`; never `$guarded = []`.
- Output goes through an API Resource that lists its fields. Never return a model directly.
- States are PHP backed enums, stored as strings.
- Tests: Pest. Every endpoint has at least: a success test, a validation test, a wrong-role test, and an other-company test.

### Company isolation

- `TenantContext` holds the current company for the request. Middleware sets it from the signed-in user.
- Every company-owned model uses the trait `BelongsToTenant`: a global scope adds `where tenant_id = current`, and `save` fills `tenant_id` and refuses a row of another company. `tenant_id` is never accepted from input.
- A record of another company answers `404`, never `403`, so its existence is not revealed.
- `exists` and `unique` validation rules always include the company.
- Row locks are taken in one order (decision 94): the company's `tenants` row (`FOR UPDATE` when the action changes company-wide state or writes a branch, `FOR SHARE` for a post or reversal, for a period lock, and for every write that locks the company's users, before them, decisions 162 and 163), the documents changed by id, the fiscal year, the periods by number, cash accounts by id, the `document_sequences` row.
- Queued jobs carry the company id and set `TenantContext` before they run (job middleware `WithTenant`); they carry ids, not company models. The one exception is a job of a public route that runs before any company is known (the password-reset link, `SendPasswordResetLink`): it carries the email it was given, reads the user through `User::forSignIn()` and runs without `WithTenant`.
- The platform owner's routes live under `/api/v1/platform`, use their own middleware, and never set a company context.

## C4. API

- Base path `/api/v1`. JSON only. Sign-in by Sanctum cookie session; the frontend calls `/sanctum/csrf-cookie` first.
- Resource names are plural and kebab-case: `/journal-entries`, `/cash-accounts`.
- Standard actions: `GET /x` (list), `POST /x`, `GET /x/{id}`, `PUT /x/{id}`, `DELETE /x/{id}` (drafts and unused records only).
- State changes are their own endpoints: `POST /journal-entries/{id}/post`, `/reverse`, `POST /invoices/{id}/approve`, `POST /periods/{id}/lock`.
- List parameters: `page`, `per_page` (default 25, maximum 100), `sort=-date` (minus means descending), `filter[status]=posted`, `search=`.

Response shapes:

```json
{ "data": { "id": 1 } }
{ "data": [], "meta": { "page": 1, "per_page": 25, "total": 0 } }
{ "message": "نص عربي للمستخدم", "code": "period_locked", "errors": { "entry_date": ["..."] } }
```

| Status | When |
| --- | --- |
| 200, 201 | Success |
| 401 | Not signed in |
| 403 | Signed in, but the role does not allow it |
| 404 | Not found, or belongs to another company |
| 409 | The state forbids it: already posted, period locked, number taken. Always with a `code` |
| 422 | Validation failed. Always with `errors` by field |
| 423 | Subscription expired or suspended: the company is read-only |
| 429 | Too many attempts |

Every error `code` is listed in `docs/rules.md` beside the rule that produces it.

## C5. Abilities and roles

Abilities are named `resource.action`. Policies check abilities, never role names.

| Ability | Owner | Accountant | Data entry | Viewer |
| --- | --- | --- | --- | --- |
| `users.manage`, `roles.view`, `branches.manage`, `settings.manage`, `subscription.manage`, `data.export` | yes | | | |
| `audit.view` | yes | yes | | |
| `data.import` | yes | yes | | |
| `accounts.manage`, `cost-centers.manage`, `currencies.manage`, `periods.manage`, `periods.lock`, `taxes.manage`, `cash-accounts.manage` | yes | yes | | |
| `journal.create`, `journal.post`, `journal.reverse`, `vouchers.reverse` | yes | yes | | |
| `partners.manage` | yes | yes | | |
| `invoices.create`, `invoices.approve`, `vouchers.create`, `vouchers.post`, `cheques.manage` | yes | yes | yes | |
| `accounts.view`, `journal.view`, `partners.view`, `invoices.view`, `vouchers.view`, `cheques.view` | yes | yes | partners, invoices, vouchers, cheques only | yes |
| `reports.view` | yes | yes | | yes |

Data entry approves invoices and posts vouchers, because those documents build their own entries; it never touches manual journal entries or periods. Reversing a posted voucher is a control action and needs `vouchers.reverse`, which data entry does not hold (owner's decision 5, `docs/decisions.md`).

## C6. Frontend structure (React, TypeScript, Vite)

```
frontend/src/
  app/               providers, router, layout shell
  features/<area>/<screen>/   one folder per screen: Page.tsx, parts, api.ts, schema.ts
  features/<area>/<part>.tsx  a part two screens of the area share (auth/failure.tsx)
  components/ui/     AlignUI components
  components/shared/ the 14 shared components
  lib/               api client, money and date formatting, permissions
  locales/ar.json
```

Defaults: React Router, TanStack Query for server data, React Hook Form with Zod for forms, `react-i18next` for texts, Vitest for unit tests, Playwright for the critical screens.

- `<html lang="ar" dir="rtl">`. Use logical CSS only: `ms-`, `me-`, `ps-`, `pe-`, `start`, `end`. Never `ml-`, `mr-`, `left`, `right`. Amounts, codes and numbers are shown left to right inside right-to-left text (`dir="ltr"` on the value), with tabular figures. An amount column is flush right, so decimal points line up; in a right-to-left table that is the column's start edge, the same edge as its header. This rule wins over the general "align numbers to the end" advice in `.claude/skills/unslop/references/rtl.md` and over any screen file that says "end-aligned" for amounts: aligning the left edge of numbers of different lengths breaks the decimal column.
- A screen contains no calculation. Totals come from the API. A form may show a running total only if it comes from a `POST …/preview` call to the server.
- Every screen has four states: loading (skeleton), empty (with the next action), error (with retry), and the data.
- A button for an action the role may not do is not shown.
- Server validation errors are shown beside their field; a `409` or `423` is shown as a message at the top of the form.

### Design system: three layers, one file per component

The owner's rule: a component is written once, in one file, and every screen calls it. A screen never styles a button or builds a table by itself.

| Layer | Folder | What it is | Who may change it |
| --- | --- | --- | --- |
| 1 Tokens | `src/styles/` | Colours, type, spacing, radius, shadows as Tailwind v4 theme variables, generated by `npx @alignui/cli tailwind` and adjusted once in PK-00 | PK-00 only |
| 2 Base components | `src/components/ui/` | The AlignUI base components, one file each (`button.tsx`, `input.tsx`, `select.tsx`, `table.tsx`, `modal.tsx`, …), copied as source from the MIT starter `alignui/alignui-nextjs-typescript-starter`, with `src/utils/` (`cn`, `tv`, `polymorphic`, `recursive-clone-children`) and `src/hooks/` | PK-00, then only by a step that says so |
| 3 Shared components | `src/components/shared/` | Our 14 components, one file each, built only from layer 2 | The step that owns the component |
| Screens | `src/features/` | Compose layer 3 and layer 2. No colour, size or spacing classes of their own beyond layout (grid, gap, width) | Every frontend step |

Rules:

- AlignUI is not an npm package: its components are source files in our repository. They are imported the AlignUI way, `import * as Button from '@/components/ui/button'`, and used as `<Button.Root variant="primary"><Button.Icon as={RiAddLine} />…</Button.Root>`.
- A variant is added inside the component's own file (its `tv()` variants), never by overriding classes where it is used.
- The starter is for Next.js. PK-00 adapts it to Vite once: `next/link` becomes the router's link, `next-themes` becomes a small theme provider, `next/font` becomes CSS font faces, `'use client'` lines are removed. PK-00 also makes every base component right-to-left safe (logical properties, mirrored direction icons) and records each file it changed.
- Icons come from `@remixicon/react`, the set AlignUI uses. One icon set only.
- **Tables.** `DataTable` (layer 3) wraps AlignUI's `table.tsx` with TanStack Table, as AlignUI's own data table does. A screen passes only a column list and a data source: each column has a key, an Arabic header, a type (`text`, `money`, `date`, `status`, `code`, `actions`), and optional sort and width; the data source is a query key and an endpoint. Sorting, paging, filtering, the four states, money alignment and row actions all live inside `DataTable`, so every table in the program behaves the same.
- **Forms.** `FormField` wraps label, control, hint and error for any layer-2 control. A screen declares fields; it does not lay out labels and errors.
- **Dashboards and page layouts.** The app shell and the page foundations (listed under shell pieces below) follow the structure of AlignUI's dashboard layouts: fixed sidebar, top header with search and user menu, page header with title and actions, content in a grid of cards and widgets. A dashboard widget is one file in `src/components/shared/widgets/`, takes its data as props, and is placed by the dashboard screen.
- **Decided by the owner (29 November 2026):** we use the free base components only. AlignUI's paid Pro templates are not bought and not copied.
- **Decided by the owner (30 November 2026), the design approval of `PK-00-P4-12`:** accent A, ink teal `#1a7569`, and typeface A, IBM Plex Sans Arabic with IBM Plex Sans and IBM Plex Mono. This was not the owner's personal pick: on 30 November 2026 the owner delegated every open decision to the parent session ("أعطيك الإذن بالإجابة عني واختيار أفضل المعايير. يمكن تغيير كل الأشياء لاحقا. أكمل العمل."), and the parent session approved this choice under that delegation. The owner may change it at any time; changing it is a token change only (the `primary-*` and `--font-*` mappings in `frontend/src/styles/tokens.css`), since candidate B of each (`#2e589f` ink blue; Noto Sans Arabic, Noto Sans, Noto Sans Mono) stays in the tokens and in `fonts.css` as a documented alternative. The screenshots shown for the approval, and the four accent and typeface pairs side by side, are in `docs/design-review/`.
- **Shell pieces.** AlignUI has no free sidebar or navigation bar, so ours are built from its base components, one file each in `src/components/shared/layout/`: `Sidebar`, `TopBar`, `UserMenu`, `BranchYearSwitch`. They belong to the app shell (S1-06) and are not counted among the 14 shared components. `PageHeader` is not a shell piece: it is one file, `src/components/shared/page-header.tsx`, one of the 14. The page foundations (`ListPage`, `FormPage`, `DocumentFormPage`, `DocumentViewPage`, `ReportPage`, `TreePage`, `SettingsPage`, `DashboardPage`, and `AuthPage` for the public pages) and the statistics strip `StatsStrip` live in the same folder and are not counted either. `StatsStrip` is a page piece: a list page places it above its `DataTable` (screens S3, point 10). The bulk-selection bar lives inside `DataTable`.
- **Restyling, in this order.** First copy the components unchanged and see them render. Then restyle through tokens: colours, typefaces, radius, shadows. Then sizes: each component keeps a small fixed set of sizes in its own `tv()` variants (for a button: `medium`, `small`, `xsmall`), changed there once. Never restyle at the place of use.
- **Design principles every screen follows.** One primary action per screen. Hierarchy by size and colour, not by many weights. A 4 px spacing grid. Quiet neutral surfaces, with one accent used for the primary action and selection only; colour otherwise carries meaning (error, overdue, locked). The same thing looks the same everywhere. Contrast of at least 4.5 to 1, visible focus, targets of at least 44 px on phone. Dense tables with tabular figures and amounts flush right so decimal points line up. Depth comes from layers, not decoration: a grey page ground, a raised white panel, inset trays, raised tiles, with hairline borders and small neutral shadows. Arabic first: right to left, no letter spacing on Arabic text.

### Frontend choices settled before the code (`PK-00-P1-01`)

The prototype (`prototype/README.md`) left these open. They are settled here; changing one is a change to this file first, in its own commit.

- **Tailwind CSS v4**, as A3 says. The AlignUI starter is on Tailwind 3.4; `PK-00-P4-03` moves the copied components to v4 with the official upgrade tool (`npx @tailwindcss/upgrade`). Tailwind 3.4 is a fallback only if that move fails, and then A3 and this section are changed first, in their own commit, before any code uses 3.4.
- **`DataTable` runs TanStack Table in manual mode** (`manualSorting`, `manualPagination`, `manualFiltering`). The server sorts, filters and pages with the list parameters of C4 (`sort`, `filter[...]`, `page`, `per_page`) and returns `meta.total`; the table never sorts, filters or pages rows in the browser, and never adds up a column. The one exception is a fixed array the server has already returned in full, which is paged in the browser: only the check of the opening-balance import (screens S5, point 10), so the file is not sent again.
- **The CSS minifier stays on** in the production build. A selector it rejects is fixed in the file of the component that produces it (recorded in `src/components/ui/CHANGES.md`), never by turning the minifier off or by a global override.
- **ESLint, not oxlint**, because the project rules need custom checks that oxlint cannot load: no number arithmetic on a `Money` value (R-09), no `dangerouslySetInnerHTML` or `innerHTML` (SB-10), no physical-direction classes (the full list is in `PK-00-P4-01` and `docs/ui-prompts.md`, UI-1), and the screen check of `PK-00-P4-05` (no colour or size classes of a screen's own under `src/features/`).
- **MSW mocks the API** in Vitest tests and on the dev pages only (`src/test/mocks/`). It is loaded only where the dev pages are registered (`import.meta.env.DEV` or a build with `VITE_SHOW_DEV_PAGES=1`, as on the production-like stack and staging), by a dynamic import behind that same flag. A production build, which has `VITE_SHOW_DEV_PAGES` unset, contains no MSW code and no `/dev/` route.
- **Touch targets.** Below the `md` breakpoint (768 px), every button, link, checkbox and row action has a hit area of at least 44 × 44 px; a control drawn smaller keeps its look and gets the larger hit area from a transparent extension (a pseudo-element or an invisible wrapper), added once in the component's own file, not from its visible padding. From `md` up, the base components keep their own sizes.
- **Amounts are flush right**, as stated above; `PK-00-P1-01` checked that no screen file says "end-aligned", and `scripts/check-docs.py` keeps it so.

### The 14 shared components

`PageHeader`, `DataTable`, `FilterBar`, `FormField`, `MoneyInput`, `DateInput`, `EntityPicker` (searchable picker for accounts, partners, cost centers, taxes), `LinesEditor` (rows of a document), `TotalsPanel`, `StatusBadge`, `ConfirmDialog`, `Toast`, `StateBlock` (loading, empty, error), `PrintLayout`.

### The five pattern screens

Each is the first of its kind in build order. The owner approves it before other screens copy it.

| Kind | Pattern screen |
| --- | --- |
| List | S1-08 Users |
| Simple form | S1-09 User form |
| Document form with lines | S2-06 Journal entry form |
| Document view and print | S2-07 Journal entry view |
| Report | S2-09 General ledger |

## C7. System accounts

The chart of accounts seeded for a new company marks these accounts with a `system_key`. Services find them by key, never by code or name.

`receivables`, `payables`, `notes_receivable` (cheques in hand), `cheques_under_collection`, `notes_payable` (cheques issued), `vat_output`, `vat_input`, `retained_earnings`, `opening_balances`, `fx_gain_loss`, `rounding`.

## C8. Step codes

`PK-nn-Ps-tt`: package, stage, step. Stages: `P1` define, `P2` database, `P3` backend, `P4` frontend, `P5` security, `P6` tests, `P7` verify, `P8` close. Example: `PK-05-P3-03` is the third backend step of the journal package.

## C9. Glossary (Arabic terms on screen)

| English | Arabic |
| --- | --- |
| Chart of accounts | شجرة الحسابات |
| Account | حساب |
| Group account / final account | حساب رئيسي / حساب فرعي |
| Journal entry | قيد يومية |
| Debit / Credit | مدين / دائن |
| Post / Posted | ترحيل / مرحَّل |
| Reverse / Reversed | عكس / معكوس |
| Draft | مسودة |
| Fiscal year / Period | سنة مالية / فترة |
| Lock / Locked | إقفال / مقفلة |
| Cost center | مركز تكلفة |
| Customer / Supplier | عميل / مورد |
| Sales invoice / Purchase invoice | فاتورة مبيعات / فاتورة مشتريات |
| Sales return / Purchase return | مرتجع مبيعات / مرتجع مشتريات |
| Approve / Approved | اعتماد / معتمدة |
| Receipt voucher / Payment voucher | سند قبض / سند صرف |
| Cash box / Bank account | صندوق / حساب بنكي |
| Cheque | شيك |
| Incoming cheque: In hand / Deposited / Collected / Bounced | في الصندوق / مودَع / محصَّل / مرتجع |
| Outgoing cheque: Issued / Cleared / Returned | صادر / مصروف / مرتجع |
| Invoice: Partially paid / Paid / Cancelled (by a return) | مدفوعة جزئياً / مدفوعة / ملغاة بمرتجع |
| Overdue (calculated, beside the state) | متأخرة |
| Statement of account | كشف حساب |
| Debt aging | أعمار الديون |
| General ledger | دفتر الأستاذ |
| Trial balance | ميزان المراجعة |
| Income statement | قائمة الدخل |
| Balance sheet | الميزانية العمومية |
| Tax (VAT) | ضريبة القيمة المضافة |
| Exchange rate | سعر الصرف |
| Branch | فرع |
| Audit log | سجل التدقيق |
| Subscription / Plan | اشتراك / باقة |

The accountant reviews this glossary with the chart of accounts in week 4.
