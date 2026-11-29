# Database

Version 1.0 · step `ST-01` · reference for stage 2 (database) of every package.

The 30 tables of section A4 of [the plan](accounting-saas.md), with their columns, keys and indexes, the package that creates each one (section A7), the order of creation, and three ER diagrams. MySQL 8, InnoDB, `utf8mb4_unicode_ci`.

## Contents

1. Conventions
2. Order of creation
3. ER diagrams
4. Tables — System (13)
5. Tables — Accounting (9)
6. Tables — Trade (8)
7. Seeded for every new company
8. Decisions for the owner to confirm

---

## 1. Conventions

These apply to every table unless the table says otherwise. They are not repeated in the tables.

| Convention | Rule |
| --- | --- |
| Primary key | `id bigint unsigned` auto-increment. Exceptions: `sessions` (string id) and `password_reset_tokens` (email). |
| Company | Every company-owned table has `tenant_id bigint unsigned NOT NULL`, a foreign key to `tenants`, and is the first column of every index used to find a company's rows. Indexes that serve a lookup by parent (lines of an entry, items of an invoice) start with the parent key instead. Every model on it carries the automatic company filter (a global scope that adds `tenant_id = current company`). |
| Tables with no `tenant_id` | `tenants` (it is the company), the platform tables `roles`, `permissions`, `plans`, and the sign-in tables `sessions`, `password_reset_tokens`. `users.tenant_id` is NULL only for the platform owner; `audit_logs.tenant_id` is NULL only for platform events. |
| References across companies | A row may only reference rows of its own company. The database does not check this; request validation does (every `exists` rule is scoped to the company), and the company-isolation test tries to break it. |
| Amounts | `decimal(18,4)`. Read and written as strings through PHP (`bcmath`) and JSON. Never `float` or `double`. A computed amount is rounded half up to the `decimal_places` of its currency (2 for ILS and USD, 3 for JOD), so what is printed is what is posted. |
| Exchange rates | `decimal(18,8)`: units of the company's base currency for one unit of the foreign currency. The base currency has rate `1`. |
| Percentages | `decimal(7,4)`, for example `16.0000` for 16%. |
| Quantities | `decimal(18,4)`. |
| Timestamps | `created_at`, `updated_at` as `timestamp NULL`, written "timestamps" in the tables. Append-only tables have `created_at` only. |
| Dates of documents | `date` (no time). Business dates follow the company's time zone; timestamps are stored in UTC. |
| States and types | `varchar(20)` holding one of the values listed in the notes, checked by request validation and by the model. No MySQL `enum`, so a value can be added without altering the table. |
| No soft deletes | There is no `deleted_at`. A record that is no longer used is switched off with `is_active boolean NOT NULL DEFAULT 1`. Nothing with history is deleted. |
| Foreign keys | `ON DELETE RESTRICT ON UPDATE RESTRICT`, always. No cascade. MySQL creates an index for every foreign key whose column is not already the first column of a listed index; the tables below list only the indexes chosen for queries. |
| Users on documents | `created_by`, `approved_by`, `posted_by` and the like are `bigint unsigned`, foreign keys to `users`. |
| Document numbers | `number varchar(30) NULL`. NULL while the document is a draft; given from `document_sequences` when it is posted or approved, inside the same transaction. Unique per company and type; MySQL allows many NULLs in a unique index, so drafts do not collide. |
| One-of-a-kind flags | "Only one main branch", "only one base currency" and the like are enforced by a stored generated column `..._marker tinyint AS (IF(flag, 1, NULL))` with a unique index on `(tenant_id, ..._marker)`. |
| Posted rows | Rows of `journal_entries` and `journal_lines` are written only by `PostingService`. A posted entry, its lines, an approved invoice and its lines, a posted voucher and its allocations are never updated or deleted. The only exceptions are state columns named in the tables (`invoices.status`, `cheques.status`, `voucher_allocations.released_at`). |

## 2. Order of creation

Tables are created package by package, in this order. Each package creates only its own tables; where a column of an earlier table points at a later one, that column is added by the later package's migration (marked "added by PK-nn" in the table).

| Order | Package | Tables created | Count | Also alters |
| --- | --- | --- | --- | --- |
| 1 | PK-00 Foundation | — | 0 | — |
| 2 | PK-01 Companies and sign-in | `tenants`, `currencies`, `branches`, `users`, `sessions`, `password_reset_tokens` | 6 | — |
| 3 | PK-02 Users, roles and account security | `roles`, `permissions` | 2 | `users`: adds `role_id` and the two-factor columns |
| 4 | PK-03 Settings, numbering and audit log | `tenant_settings`, `document_sequences`, `audit_logs` | 3 | — |
| 5 | PK-04 Chart of accounts, currencies and fiscal periods | `exchange_rates`, `fiscal_years`, `periods`, `accounts` | 4 | — |
| 6 | PK-05 Journal and posting engine | `cost_centers`, `journal_entries`, `journal_lines` | 3 | — |
| 7 | PK-06 Parties, taxes and cash accounts | `partners`, `taxes`, `cash_accounts` | 3 | `journal_lines`: adds `partner_id` |
| 8 | PK-07 Invoices and returns | `invoices`, `invoice_items`, `attachments` | 3 | — |
| 9 | PK-08 Vouchers and cheques | `vouchers`, `voucher_allocations`, `cheques`, `cheque_events` | 4 | — |
| 10 | PK-09 Reports and dashboard | — | 0 | — |
| 11 | PK-10 Subscriptions and platform owner | `plans`, `subscriptions` | 2 | — |
| 12 | PK-11 Data import and export | — | 0 | — |
| 13 | PK-12 Production launch | — | 0 | — |
| | **Total** | | **30** | |

Within a package the order of the list is the order of the migrations: a table is created after every table it references.

## 3. ER diagrams

Every company-owned table references `tenants`; that line is drawn only in the system diagram. Tables from another group are drawn with only their key, as a pointer.

### 3.1 System

```mermaid
erDiagram
  tenants ||--o{ branches : has
  tenants ||--o{ currencies : has
  tenants ||--o{ users : employs
  tenants ||--o{ tenant_settings : has
  tenants ||--o{ document_sequences : numbers
  tenants ||--o{ audit_logs : records
  tenants ||--o{ attachments : stores
  tenants ||--o{ subscriptions : pays
  plans ||--o{ subscriptions : priced_by
  roles ||--o{ permissions : grants
  roles ||--o{ users : given_to
  branches |o--o{ users : default_branch
  users ||--o{ sessions : signs_in
  users |o--o{ audit_logs : acts
  users ||--o{ attachments : uploads

  tenants {
    bigint id PK
    varchar name
    boolean is_active
  }
  users {
    bigint id PK
    bigint tenant_id FK "NULL for platform owner"
    bigint role_id FK
    bigint branch_id FK
    varchar email UK
  }
  roles {
    bigint id PK
    varchar code UK
  }
  permissions {
    bigint id PK
    bigint role_id FK
    varchar ability
  }
  subscriptions {
    bigint id PK
    bigint tenant_id FK
    bigint plan_id FK
    varchar status
  }
  plans {
    bigint id PK
    varchar code UK
  }
  audit_logs {
    bigint id PK
    bigint tenant_id FK
    bigint user_id FK
    varchar auditable_type
    bigint auditable_id
  }
  sessions {
    varchar id PK
    bigint user_id
  }
  password_reset_tokens {
    varchar email PK
  }
```

### 3.2 Accounting

```mermaid
erDiagram
  currencies ||--o{ exchange_rates : rated
  fiscal_years ||--|{ periods : divided_into
  accounts |o--o{ accounts : parent_of
  periods |o--o{ journal_entries : contains
  journal_entries ||--|{ journal_lines : has
  journal_entries |o--o| journal_entries : reverses
  accounts ||--o{ journal_lines : posted_to
  currencies ||--o{ journal_lines : in
  cost_centers |o--o{ journal_lines : tags
  partners |o--o{ journal_lines : subledger
  accounts ||--o{ taxes : output_and_input

  currencies {
    bigint id PK
    char code
    boolean is_base
  }
  exchange_rates {
    bigint id PK
    bigint currency_id FK
    date rate_date
    decimal rate "18,8"
  }
  fiscal_years {
    bigint id PK
    date start_date
    date end_date
    varchar status
  }
  periods {
    bigint id PK
    bigint fiscal_year_id FK
    date start_date
    date end_date
    varchar status
  }
  accounts {
    bigint id PK
    bigint parent_id FK
    varchar code
    varchar type
    boolean is_group
    varchar system_key
  }
  cost_centers {
    bigint id PK
    varchar code
  }
  journal_entries {
    bigint id PK
    bigint period_id FK
    varchar number
    date entry_date
    varchar status
    varchar source_type
    bigint source_id
    bigint reversal_of_id FK
  }
  journal_lines {
    bigint id PK
    bigint journal_entry_id FK
    bigint account_id FK
    bigint currency_id FK
    bigint partner_id FK
    decimal exchange_rate "18,8"
    decimal debit "18,4"
    decimal credit "18,4"
    decimal base_debit "18,4"
    decimal base_credit "18,4"
  }
  taxes {
    bigint id PK
    decimal rate "7,4"
    bigint sales_account_id FK
    bigint purchase_account_id FK
  }
  partners {
    bigint id PK
  }
```

### 3.3 Trade

```mermaid
erDiagram
  partners ||--o{ invoices : billed
  invoices ||--|{ invoice_items : has
  invoices |o--o{ invoices : returned_by
  invoice_items |o--o{ invoice_items : returned_by
  accounts ||--o{ invoice_items : revenue_or_expense
  taxes |o--o{ invoice_items : taxed_by
  accounts ||--o| cash_accounts : ledger_of
  partners |o--o{ vouchers : pays_or_receives
  cash_accounts |o--o{ vouchers : through
  vouchers |o--o| vouchers : reverses
  accounts |o--o{ vouchers : counter_account
  vouchers ||--o{ voucher_allocations : allocated
  invoices ||--o{ voucher_allocations : settled_by
  vouchers ||--o{ cheques : carries
  partners ||--o{ cheques : drawn_by_or_to
  cheques ||--|{ cheque_events : history
  cash_accounts |o--o{ cheque_events : bank
  cash_accounts |o--o{ cheques : bank
  journal_entries |o--o| invoices : posts
  journal_entries |o--o| vouchers : posts
  journal_entries |o--o| cheque_events : posts

  partners {
    bigint id PK
    varchar type
    varchar code
    varchar name
  }
  invoices {
    bigint id PK
    varchar type
    varchar number
    bigint partner_id FK
    bigint currency_id FK
    bigint return_of_id FK
    bigint journal_entry_id FK
    decimal total "18,4"
    varchar status
  }
  invoice_items {
    bigint id PK
    bigint invoice_id FK
    bigint account_id FK
    bigint tax_id FK
    decimal quantity "18,4"
    decimal unit_price "18,4"
  }
  cash_accounts {
    bigint id PK
    varchar type
    bigint account_id FK
    bigint currency_id FK
  }
  vouchers {
    bigint id PK
    varchar type
    varchar number
    bigint partner_id FK
    bigint cash_account_id FK
    decimal amount "18,4"
    bigint journal_entry_id FK
  }
  voucher_allocations {
    bigint id PK
    bigint voucher_id FK
    bigint invoice_id FK
    decimal amount "18,4"
  }
  cheques {
    bigint id PK
    varchar direction
    bigint voucher_id FK
    varchar cheque_number
    date due_date
    varchar status
  }
  cheque_events {
    bigint id PK
    bigint cheque_id FK
    varchar event
    bigint journal_entry_id FK
  }
  accounts {
    bigint id PK
  }
  taxes {
    bigint id PK
  }
  journal_entries {
    bigint id PK
  }
```

---

## 4. Tables — System (13)

### `tenants`

Package: PK-01

A company. The root of isolation; it has no `tenant_id` of its own and no company filter.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `name` | varchar(150) | no | | Trading name shown in the app |
| `legal_name` | varchar(200) | yes | NULL | Printed on invoices |
| `tax_number` | varchar(30) | yes | NULL | |
| `phone` | varchar(30) | yes | NULL | |
| `email` | varchar(191) | yes | NULL | Company contact, not a sign-in |
| `address` | text | yes | NULL | |
| `country_code` | char(2) | no | `'PS'` | ISO 3166-1 |
| `timezone` | varchar(40) | no | `'Asia/Hebron'` | |
| `is_active` | boolean | no | 1 | The hard switch: 0 when the company is closed or blocked by the platform owner, and nobody of it can sign in. Payment state is not here; it is `subscriptions.status` |
| timestamps | | | | |

Indexes: primary key only.

### `users`

Package: PK-01

A person who signs in. Belongs to one company, except the platform owner, who belongs to none.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | yes | NULL | → `tenants`. NULL only when `is_platform_owner = 1` |
| `is_platform_owner` | boolean | no | 0 | |
| `role_id` | bigint unsigned | yes | NULL | → `roles`. Added by PK-02. NULL only for the platform owner |
| `branch_id` | bigint unsigned | yes | NULL | → `branches`. Default branch for new documents |
| `name` | varchar(150) | no | | |
| `email` | varchar(191) | no | | Unique across the platform, stored lower-case |
| `email_verified_at` | timestamp | yes | NULL | |
| `password` | varchar(255) | no | | Hash (bcrypt or argon2id) |
| `remember_token` | varchar(100) | yes | NULL | |
| `two_factor_secret` | text | yes | NULL | Added by PK-02. Encrypted |
| `two_factor_recovery_codes` | text | yes | NULL | Added by PK-02. Encrypted |
| `two_factor_confirmed_at` | timestamp | yes | NULL | Added by PK-02. Two-factor is on when not NULL |
| `last_login_at` | timestamp | yes | NULL | |
| `is_active` | boolean | no | 1 | A user is switched off, never deleted |
| timestamps | | | | |

Unique: `email`. Indexes: `(tenant_id, is_active)`, `role_id`, `branch_id`.
Check: `(is_platform_owner = 1 AND tenant_id IS NULL) OR (is_platform_owner = 0 AND tenant_id IS NOT NULL)`; PK-02 extends it so a company user has a `role_id` and the platform owner has none; its migration first gives every existing company user the role `owner` (in PK-01 only the registering user exists), then adds the stricter check.

### `branches`

Package: PK-01

A branch of a company. Registration creates the main branch.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `code` | varchar(20) | no | | |
| `name` | varchar(150) | no | | |
| `phone` | varchar(30) | yes | NULL | |
| `address` | text | yes | NULL | |
| `is_main` | boolean | no | 0 | |
| `main_marker` | tinyint | yes | generated | `IF(is_main, 1, NULL)`, stored |
| `is_active` | boolean | no | 1 | The main branch cannot be switched off |
| timestamps | | | | |

Unique: `(tenant_id, code)`, `(tenant_id, main_marker)`.

### `roles`

Package: PK-02

The four fixed company roles of section A6. A platform table: seeded once, the same for every company, no `tenant_id`. No custom roles in version 1.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `code` | varchar(30) | no | | `owner`, `accountant`, `data_entry`, `viewer` |
| `name` | varchar(50) | no | | Arabic display name |
| timestamps | | | | |

Unique: `code`.

### `permissions`

Package: PK-02

One row per role and ability. No pivot table. A platform table, seeded with the roles.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `role_id` | bigint unsigned | no | | → `roles` |
| `ability` | varchar(100) | no | | For example `journal.post`, `period.lock`, `users.manage` |
| timestamps | | | | |

Unique: `(role_id, ability)`.

### `sessions`

Package: PK-01

Laravel's database session store, used by Sanctum's cookie sessions for the single-page app. Layout fixed by Laravel. No `tenant_id`: a session belongs to a user, and the company comes from the user.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | varchar(255) | no | | Primary key, the session id |
| `user_id` | bigint unsigned | yes | NULL | → `users`, with no foreign key (Laravel default); NULL before sign-in |
| `ip_address` | varchar(45) | yes | NULL | |
| `user_agent` | text | yes | NULL | |
| `payload` | longtext | no | | |
| `last_activity` | int | no | | Unix time |

Indexes: `user_id`, `last_activity`.

### `password_reset_tokens`

Package: PK-01

Laravel's password reset store. Layout fixed by Laravel. No `tenant_id`, because email is unique across the platform.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `email` | varchar(191) | no | | Primary key |
| `token` | varchar(255) | no | | Hashed |
| `created_at` | timestamp | yes | NULL | Token expires after 60 minutes |

### `audit_logs`

Package: PK-03

Who did what, when, with the values before and after. Append-only: never updated or deleted.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | yes | NULL | → `tenants`. NULL only for platform events (plans, suspending a company) |
| `user_id` | bigint unsigned | yes | NULL | → `users`. NULL for system jobs and failed sign-ins |
| `event` | varchar(30) | no | | `created`, `updated`, `deleted`, `posted`, `approved`, `reversed`, `locked`, `closed`, `login`, `login_failed`, `logout`, `exported`, `imported` |
| `auditable_type` | varchar(100) | yes | NULL | Model name |
| `auditable_id` | bigint unsigned | yes | NULL | |
| `old_values` | json | yes | NULL | |
| `new_values` | json | yes | NULL | Secrets (passwords, two-factor) never written |
| `ip_address` | varchar(45) | yes | NULL | |
| `user_agent` | varchar(255) | yes | NULL | |
| `created_at` | timestamp | no | CURRENT_TIMESTAMP | |

Indexes: `(tenant_id, auditable_type, auditable_id)`, `(tenant_id, created_at)`, `(tenant_id, user_id)`.

### `tenant_settings`

Package: PK-03

Company settings as key and value, one row per setting.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `setting_key` | varchar(100) | no | | Known keys only, for example `fiscal_year_start_month`, `date_format`, `invoice_footer`, `logo_path`, `default_sales_tax_id`, `default_purchase_tax_id` |
| `value` | json | yes | NULL | |
| timestamps | | | | |

Unique: `(tenant_id, setting_key)`.

### `document_sequences`

Package: PK-03

The next number of each document type, per company and fiscal year. Creating a fiscal year creates its rows for every document type, in the same transaction, so a row always exists before it is needed. The row is read with `SELECT … FOR UPDATE` inside the posting or approving transaction, so numbers have no gaps and no duplicates.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `document_type` | varchar(30) | no | | `journal_entry`, `sales_invoice`, `purchase_invoice`, `sales_return`, `purchase_return`, `receipt_voucher`, `payment_voucher` |
| `year` | smallint unsigned | no | | Year in which the fiscal year starts. Not a foreign key, so this table can come before `fiscal_years` |
| `prefix` | varchar(10) | no | | For example `JV`, `SI`, `PI`, `SR`, `PR`, `RV`, `PV` |
| `next_number` | int unsigned | no | 1 | |
| `padding` | tinyint unsigned | no | 6 | `SI-2026-000001` |
| timestamps | | | | |

Unique: `(tenant_id, document_type, year)`.

### `attachments`

Package: PK-07

A file attached to a document (invoice, voucher, journal entry). The file itself is on private storage; this row points to it.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `attachable_type` | varchar(50) | no | | `invoice`, `voucher`, `journal_entry` |
| `attachable_id` | bigint unsigned | no | | |
| `disk` | varchar(20) | no | `'private'` | |
| `path` | varchar(255) | no | | Under a folder per company |
| `original_name` | varchar(255) | no | | |
| `mime_type` | varchar(100) | no | | Allowed: PDF, JPEG, PNG |
| `size_bytes` | int unsigned | no | | Limit set in rules |
| `uploaded_by` | bigint unsigned | no | | → `users` |
| `created_at` | timestamp | no | CURRENT_TIMESTAMP | |

Indexes: `(tenant_id, attachable_type, attachable_id)`, `uploaded_by`.

### `plans`

Package: PK-10

A subscription plan. A platform table, no `tenant_id`.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `code` | varchar(30) | no | | |
| `name` | varchar(100) | no | | |
| `price_monthly` | decimal(18,4) | no | 0 | |
| `price_yearly` | decimal(18,4) | no | 0 | |
| `currency_code` | char(3) | no | `'USD'` | The platform's billing currency; not a foreign key, since `currencies` belongs to companies |
| `max_users` | smallint unsigned | yes | NULL | NULL = no limit |
| `max_branches` | smallint unsigned | yes | NULL | NULL = no limit |
| `trial_days` | smallint unsigned | no | 14 | |
| `is_active` | boolean | no | 1 | |
| timestamps | | | | |

Unique: `code`.

### `subscriptions`

Package: PK-10

A company's subscription to a plan. A new row for every renewal or plan change; the current one is the latest with `starts_at <= now()`. The platform owner reads across companies through a policy that lifts the company filter for this table only.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `plan_id` | bigint unsigned | no | | → `plans` |
| `status` | varchar(20) | no | `'trial'` | `trial`, `active`, `expired` (read-only), `suspended` (no access until paid). Payment only; closing a company is `tenants.is_active` |
| `billing_cycle` | varchar(10) | yes | NULL | `monthly`, `yearly`; NULL during trial |
| `price` | decimal(18,4) | no | 0 | Price agreed for this period |
| `starts_at` | timestamp | no | | |
| `ends_at` | timestamp | no | | End of trial or of the paid period |
| `notes` | varchar(500) | yes | NULL | For example how the fee was collected |
| timestamps | | | | |

Indexes: `(tenant_id, starts_at)`, `(status, ends_at)` for the nightly expiry job, `plan_id`.

## 5. Tables — Accounting (9)

### `currencies`

Package: PK-01

The currencies a company uses. Registration creates ILS as the base currency, and USD and JOD (decision A9). Exactly one base currency per company; it cannot change once an entry is posted.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `code` | char(3) | no | | ISO 4217, for example `ILS` |
| `name` | varchar(50) | no | | Arabic name |
| `symbol` | varchar(10) | no | | |
| `decimal_places` | tinyint unsigned | no | 2 | Computed amounts in this currency are rounded to it (JOD: 3). Storage always has 4 places |
| `is_base` | boolean | no | 0 | |
| `base_marker` | tinyint | yes | generated | `IF(is_base, 1, NULL)`, stored |
| `is_active` | boolean | no | 1 | The base currency cannot be switched off |
| timestamps | | | | |

Unique: `(tenant_id, code)`, `(tenant_id, base_marker)`.

### `exchange_rates`

Package: PK-04

The rate of a foreign currency on a date. A document takes the latest rate on or before its date, and keeps a copy of it.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `currency_id` | bigint unsigned | no | | → `currencies`; never the base currency |
| `rate_date` | date | no | | |
| `rate` | decimal(18,8) | no | | Base units per one unit; greater than 0 |
| `created_by` | bigint unsigned | no | | → `users` |
| timestamps | | | | |

Unique: `(tenant_id, currency_id, rate_date)`.

### `fiscal_years`

Package: PK-04

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `name` | varchar(50) | no | | For example `2026` |
| `start_date` | date | no | | |
| `end_date` | date | no | | Years of one company never overlap |
| `status` | varchar(20) | no | `'open'` | `open`, `closed` |
| `closed_at` | timestamp | yes | NULL | |
| `closed_by` | bigint unsigned | yes | NULL | → `users` |
| timestamps | | | | |

Unique: `(tenant_id, start_date)`. The closing entry points back to its year through `journal_entries.source_type = 'fiscal_year'`.

### `periods`

Package: PK-04

The months of a fiscal year. A locked period accepts nothing.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `fiscal_year_id` | bigint unsigned | no | | → `fiscal_years` |
| `number` | tinyint unsigned | no | | 1 to 12 |
| `name` | varchar(50) | no | | |
| `start_date` | date | no | | |
| `end_date` | date | no | | |
| `status` | varchar(20) | no | `'open'` | `open`, `locked`. One way only in version 1 |
| `locked_at` | timestamp | yes | NULL | |
| `locked_by` | bigint unsigned | yes | NULL | → `users` |
| timestamps | | | | |

Unique: `(fiscal_year_id, number)`. Index: `(tenant_id, start_date, end_date)`.

### `accounts`

Package: PK-04

The chart of accounts, a tree. Only final accounts (`is_group = 0`) take postings.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `parent_id` | bigint unsigned | yes | NULL | → `accounts`; must be a group account of the same company |
| `code` | varchar(20) | no | | |
| `name` | varchar(150) | no | | |
| `type` | varchar(20) | no | | `asset`, `liability`, `equity`, `revenue`, `expense`; same as the parent |
| `normal_balance` | varchar(6) | no | | `debit`, `credit` |
| `is_group` | boolean | no | 0 | A group account with postings or children cannot become final, and the reverse |
| `level` | tinyint unsigned | no | 1 | Depth in the tree, for reports |
| `system_key` | varchar(40) | yes | NULL | The accounts the automatic entries use: `receivables`, `payables`, `vat_output`, `vat_input`, `notes_receivable`, `notes_payable`, `retained_earnings`, `current_year_earnings`, `opening_balance`, `fx_difference` |
| `is_active` | boolean | no | 1 | |
| timestamps | | | | |

Unique: `(tenant_id, code)`, `(tenant_id, system_key)`. Index: `(tenant_id, parent_id)`.

### `cost_centers`

Package: PK-05

An optional tag on a journal line, for reporting by department or project. A flat list in version 1.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `code` | varchar(20) | no | | |
| `name` | varchar(150) | no | | |
| `is_active` | boolean | no | 1 | |
| timestamps | | | | |

Unique: `(tenant_id, code)`.

### `journal_entries`

Package: PK-05

The head of an entry. Written only by `PostingService`. A posted entry is never edited or deleted; it is reversed by a new entry that points to it.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `branch_id` | bigint unsigned | yes | NULL | → `branches` |
| `period_id` | bigint unsigned | yes | NULL | → `periods`. Set at posting to the open period that contains `entry_date`; NULL while a draft, so a draft does not depend on a period |
| `number` | varchar(30) | yes | NULL | Given at posting |
| `entry_date` | date | no | | |
| `description` | varchar(500) | no | | |
| `status` | varchar(20) | no | `'draft'` | `draft`, `posted`. An entry is "reversed" when a posted entry has `reversal_of_id` pointing to it; its own row does not change |
| `source_type` | varchar(30) | yes | NULL | NULL for a manual entry, else `invoice`, `voucher`, `cheque_event`, `fiscal_year`, `opening_balance` |
| `source_id` | bigint unsigned | yes | NULL | The id of the source document |
| `reversal_of_id` | bigint unsigned | yes | NULL | → `journal_entries` |
| `created_by` | bigint unsigned | no | | → `users` |
| `posted_by` | bigint unsigned | yes | NULL | → `users` |
| `posted_at` | timestamp | yes | NULL | |
| timestamps | | | | |

Unique: `(tenant_id, number)`, `reversal_of_id` (an entry is reversed at most once). Indexes: `(tenant_id, entry_date)`, `(tenant_id, source_type, source_id)`, `period_id`.

### `journal_lines`

Package: PK-05

The lines of an entry. Each line keeps its currency and rate, and its amount in the base currency. Debits equal credits in the base currency for every posted entry.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `journal_entry_id` | bigint unsigned | no | | → `journal_entries` |
| `line_no` | smallint unsigned | no | | |
| `account_id` | bigint unsigned | no | | → `accounts`; a final account |
| `partner_id` | bigint unsigned | yes | NULL | → `partners`. Added by PK-06. Required on lines to the receivables and payables accounts |
| `cost_center_id` | bigint unsigned | yes | NULL | → `cost_centers` |
| `description` | varchar(255) | yes | NULL | |
| `currency_id` | bigint unsigned | no | | → `currencies` |
| `exchange_rate` | decimal(18,8) | no | 1 | |
| `debit` | decimal(18,4) | no | 0 | In the line's currency |
| `credit` | decimal(18,4) | no | 0 | In the line's currency |
| `base_debit` | decimal(18,4) | no | 0 | `debit × exchange_rate`, rounded half up to the base currency's places, by `PostingService` |
| `base_credit` | decimal(18,4) | no | 0 | `credit × exchange_rate`, the same |
| timestamps | | | | |

Unique: `(journal_entry_id, line_no)`. Indexes: `(tenant_id, account_id)`, `(tenant_id, partner_id)`, `cost_center_id`, `currency_id`.
Check: `debit >= 0 AND credit >= 0 AND (debit = 0) <> (credit = 0)` — one side only, and not zero.

Rounding: lines in one currency balance in that currency. Converting each line to the base currency can leave a difference of a few smallest units between base debits and base credits; `PostingService` then adds one line on the `fx_difference` account for that difference before it checks the balance. A larger difference is refused (the limit is set in `docs/rules.md`).

### `taxes`

Package: PK-06

A tax rate and its accounts. Registration seeds VAT at 16% (to be confirmed by the accountant). An invoice line keeps a copy of the rate, so editing a rate changes only new invoices.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `code` | varchar(20) | no | | For example `VAT16` |
| `name` | varchar(100) | no | | |
| `rate` | decimal(7,4) | no | | `16.0000`; 0 to 100 |
| `sales_account_id` | bigint unsigned | no | | → `accounts`; output tax |
| `purchase_account_id` | bigint unsigned | no | | → `accounts`; input tax |
| `is_active` | boolean | no | 1 | |
| timestamps | | | | |

Unique: `(tenant_id, code)`. The default tax is a company setting (`default_sales_tax_id`, `default_purchase_tax_id`).

## 6. Tables — Trade (8)

### `partners`

Package: PK-06

A customer, a supplier, or both. A party has no account of its own: its balance is the sum of the receivables and payables lines that carry its `partner_id`.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `type` | varchar(20) | no | | `customer`, `supplier`, `both` |
| `code` | varchar(20) | no | | |
| `name` | varchar(150) | no | | |
| `tax_number` | varchar(30) | yes | NULL | |
| `phone` | varchar(30) | yes | NULL | |
| `email` | varchar(191) | yes | NULL | |
| `address` | text | yes | NULL | |
| `currency_id` | bigint unsigned | no | | → `currencies`; proposed currency for its documents |
| `is_active` | boolean | no | 1 | |
| timestamps | | | | |

Unique: `(tenant_id, code)`. Index: `(tenant_id, name)`.

### `cash_accounts`

Package: PK-06

A cash box or a bank account, tied to one final account of the chart.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `type` | varchar(10) | no | | `cash`, `bank` |
| `name` | varchar(150) | no | | |
| `account_id` | bigint unsigned | no | | → `accounts`; a final asset account |
| `currency_id` | bigint unsigned | no | | → `currencies` |
| `branch_id` | bigint unsigned | yes | NULL | → `branches` |
| `bank_name` | varchar(100) | yes | NULL | Bank only |
| `account_number` | varchar(50) | yes | NULL | Bank only |
| `iban` | varchar(34) | yes | NULL | Bank only |
| `is_active` | boolean | no | 1 | |
| timestamps | | | | |

Unique: `(tenant_id, account_id)`.

### `invoices`

Package: PK-07

Sales and purchase invoices and their returns, in one table. Approving it posts its entry through `PostingService` in the same transaction. The totals are computed by the backend from the lines.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `branch_id` | bigint unsigned | yes | NULL | → `branches` |
| `type` | varchar(20) | no | | `sales`, `purchase`, `sales_return`, `purchase_return` |
| `number` | varchar(30) | yes | NULL | Given at approval |
| `reference` | varchar(50) | yes | NULL | The supplier's own invoice number |
| `partner_id` | bigint unsigned | no | | → `partners` |
| `invoice_date` | date | no | | |
| `due_date` | date | yes | NULL | |
| `currency_id` | bigint unsigned | no | | → `currencies` |
| `exchange_rate` | decimal(18,8) | no | 1 | Copied at approval |
| `return_of_id` | bigint unsigned | yes | NULL | → `invoices`; required for a return, the approved invoice it returns |
| `subtotal` | decimal(18,4) | no | 0 | Sum of line subtotals |
| `tax_total` | decimal(18,4) | no | 0 | Sum of line taxes |
| `total` | decimal(18,4) | no | 0 | `subtotal + tax_total` |
| `status` | varchar(20) | no | `'draft'` | `draft`, `approved`, `partially_paid`, `paid`, `cancelled` (fully returned) |
| `journal_entry_id` | bigint unsigned | yes | NULL | → `journal_entries`; set at approval |
| `notes` | text | yes | NULL | |
| `created_by` | bigint unsigned | no | | → `users` |
| `approved_by` | bigint unsigned | yes | NULL | → `users` |
| `approved_at` | timestamp | yes | NULL | |
| timestamps | | | | |

Unique: `(tenant_id, type, number)`, `journal_entry_id`. Indexes: `(tenant_id, partner_id, invoice_date)`, `(tenant_id, status, due_date)`, `return_of_id`.

### `invoice_items`

Package: PK-07

A line: a description, an account, a quantity, a price and a tax. No product. A product line can be added later as a nullable `product_id` without changing the accounting.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `invoice_id` | bigint unsigned | no | | → `invoices` |
| `line_no` | smallint unsigned | no | | |
| `description` | varchar(255) | no | | |
| `account_id` | bigint unsigned | no | | → `accounts`; a final revenue account on sales, expense or asset on purchases |
| `quantity` | decimal(18,4) | no | 1 | Greater than 0 |
| `unit_price` | decimal(18,4) | no | | 0 or more |
| `tax_id` | bigint unsigned | yes | NULL | → `taxes` |
| `tax_rate` | decimal(7,4) | no | 0 | Copy of the rate when saved |
| `line_subtotal` | decimal(18,4) | no | | `quantity × unit_price`, rounded to the invoice currency's places |
| `tax_amount` | decimal(18,4) | no | 0 | `line_subtotal × tax_rate / 100`, rounded the same way |
| `line_total` | decimal(18,4) | no | | `line_subtotal + tax_amount` |
| `return_of_item_id` | bigint unsigned | yes | NULL | → `invoice_items`; on a return, the line it returns. Returned quantity never exceeds the original |
| timestamps | | | | |

Unique: `(invoice_id, line_no)`. Indexes: `(tenant_id, account_id)`, `tax_id`, `return_of_item_id`.

### `vouchers`

Package: PK-08

Receipt and payment vouchers. Posting it posts its entry. A posted voucher is undone only by a reversing voucher.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `branch_id` | bigint unsigned | yes | NULL | → `branches` |
| `type` | varchar(10) | no | | `receipt`, `payment` |
| `number` | varchar(30) | yes | NULL | Given at posting |
| `voucher_date` | date | no | | |
| `method` | varchar(10) | no | | `cash`, `transfer`, `cheque` |
| `partner_id` | bigint unsigned | yes | NULL | → `partners`. Exactly one of `partner_id` and `counter_account_id` is set |
| `counter_account_id` | bigint unsigned | yes | NULL | → `accounts`; a final account, for money not from or to a party (an expense paid in cash) |
| `cash_account_id` | bigint unsigned | yes | NULL | → `cash_accounts`; required for `cash` and `transfer`, NULL for `cheque` (the cheques carry the money) |
| `currency_id` | bigint unsigned | no | | → `currencies` |
| `exchange_rate` | decimal(18,8) | no | 1 | |
| `amount` | decimal(18,4) | no | | Greater than 0; for `cheque`, the sum of its cheques |
| `description` | varchar(500) | yes | NULL | |
| `status` | varchar(20) | no | `'draft'` | `draft`, `posted` |
| `reversal_of_id` | bigint unsigned | yes | NULL | → `vouchers`; the voucher this one reverses |
| `journal_entry_id` | bigint unsigned | yes | NULL | → `journal_entries`; set at posting |
| `created_by` | bigint unsigned | no | | → `users` |
| `posted_by` | bigint unsigned | yes | NULL | → `users` |
| `posted_at` | timestamp | yes | NULL | |
| timestamps | | | | |

Unique: `(tenant_id, type, number)`, `journal_entry_id`, `reversal_of_id`. Indexes: `(tenant_id, partner_id, voucher_date)`, `(tenant_id, cash_account_id, voucher_date)`.

### `voucher_allocations`

Package: PK-08

How much of a voucher settles each invoice. In version 1 a voucher is allocated only to invoices in its own currency, so the amount needs no conversion.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `voucher_id` | bigint unsigned | no | | → `vouchers` |
| `invoice_id` | bigint unsigned | no | | → `invoices`; same partner and same currency as the voucher |
| `amount` | decimal(18,4) | no | | Greater than 0; the allocations of a voucher never exceed its amount, and those of an invoice never exceed its open balance. Never changed |
| `released_at` | timestamp | yes | NULL | Set once, in the same transaction, when the voucher is reversed or its cheque bounces. A released allocation no longer counts: the invoice's open balance is `total` minus its returns minus its unreleased allocations, and its `status` is recomputed |
| timestamps | | | | |

Unique: `(voucher_id, invoice_id)`. Index: `(tenant_id, invoice_id)`.

### `cheques`

Package: PK-08

An incoming cheque (received from a customer) or an outgoing one (issued to a supplier). Its current state is `status`; its history is `cheque_events`.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `direction` | varchar(10) | no | | `incoming`, `outgoing` |
| `voucher_id` | bigint unsigned | no | | → `vouchers`; the voucher that received or issued it |
| `partner_id` | bigint unsigned | no | | → `partners` |
| `cheque_number` | varchar(30) | no | | |
| `bank_name` | varchar(100) | no | | Drawee bank |
| `due_date` | date | no | | |
| `currency_id` | bigint unsigned | no | | → `currencies`; the voucher's currency |
| `amount` | decimal(18,4) | no | | Greater than 0 |
| `cash_account_id` | bigint unsigned | yes | NULL | → `cash_accounts`; incoming: the bank it was deposited to; outgoing: the bank it is drawn on (required) |
| `status` | varchar(20) | no | | Incoming: `in_hand`, `deposited`, `collected`, `bounced`. Outgoing: `issued`, `cleared`, `bounced` |
| timestamps | | | | |

Indexes: `(tenant_id, status, due_date)`, `(tenant_id, partner_id)`, `(tenant_id, cheque_number)`, `voucher_id`.

### `cheque_events`

Package: PK-08

Every change of a cheque's state, each with the entry it posted. Append-only.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned | no | auto | |
| `tenant_id` | bigint unsigned | no | | → `tenants` |
| `cheque_id` | bigint unsigned | no | | → `cheques` |
| `event` | varchar(20) | no | | `received`, `deposited`, `collected`, `bounced`, `issued`, `cleared` |
| `event_date` | date | no | | |
| `cash_account_id` | bigint unsigned | yes | NULL | → `cash_accounts`; the bank for `deposited`, `collected`, `cleared` |
| `journal_entry_id` | bigint unsigned | yes | NULL | → `journal_entries`; NULL for `received` and `issued`, whose entry is the voucher's |
| `notes` | varchar(500) | yes | NULL | For example the reason a cheque bounced |
| `created_by` | bigint unsigned | no | | → `users` |
| `created_at` | timestamp | no | CURRENT_TIMESTAMP | |

Unique: `journal_entry_id`. Index: `(tenant_id, cheque_id, event_date)`.

---

## 7. Seeded for every new company

Registration creates, in one transaction, what each package has added by then:

| Package | Rows |
| --- | --- |
| PK-01 | The `tenants` row, the main branch, the owner user, the currencies ILS (base, 2 places), USD (2) and JOD (3) |
| PK-02 | The owner gets the role `owner` (roles and permissions themselves are platform seeds, created once) |
| PK-03 | Default settings. (The `document_sequences` rows are created with each fiscal year, not at registration) |
| PK-04 | The default chart of accounts with its `system_key` accounts (reviewed by the accountant in week 4) |
| PK-06 | The tax VAT 16% on the output and input VAT accounts, set as the default tax |
| PK-10 | A `trial` subscription on the default plan |

The fiscal year is created by the owner in flow F2, not seeded.

## 8. Decisions for the owner to confirm

The plan does not state these. This file uses them; each can be changed before PK-01 starts, in its own commit to this file.

**The six points given by step ST-01**

1. **`currencies` is created in PK-01, `attachments` in PK-07.** A company needs a base currency when it registers, and attachments are first used on invoices. With this, the table counts per package match section A7.
2. **A user belongs to one company.** Email is unique across the platform. The role is `users.role_id`. `permissions` holds one row per role and ability, with no pivot table.
3. **Sign-in uses Sanctum cookie sessions**, so the only sign-in tables are `sessions` and `password_reset_tokens` (no `personal_access_tokens`). Two-factor fields are columns on `users`.
4. **A document gets its number only when it is posted or approved**, inside the same transaction, from `document_sequences` locked for update, so numbers have no gaps.
5. **A voucher is allocated only to invoices in its own currency** in version 1.
6. **Default VAT is 16%**, editable per company, to be confirmed by the accountant.

**Further points this file had to settle**

7. **Roles and permissions are platform tables with no `tenant_id`**, because the four roles are fixed and the same for every company (decision A9). If custom roles come later, `roles` gets a nullable `tenant_id`.
8. **Columns that point at a later package are added by that package**: `users.role_id` and the two-factor columns by PK-02, `journal_lines.partner_id` by PK-06. This keeps every migration pointing only backwards.
9. **A party has no ledger account of its own.** Its balance is the receivables or payables lines that carry its `partner_id`; this is what the invariant "customer balances equal the receivables account" checks.
10. **A reversed entry's row is not changed.** "Reversed" means a posted entry points to it with `reversal_of_id`. This keeps the rule "a posted entry is never edited" absolute.
11. **Numbers restart each fiscal year** (`SI-2026-000001`), per document type.
12. **The base currency is marked on `currencies` (`is_base`)**, not on `tenants`, so `tenants` does not depend on a company-owned table.

**Deferred from version 1** (owner's decision, 29 November 2026)

13. These are not in version 1 and have no columns here: discounts on invoice lines, tax-inclusive prices, a cost center on an invoice line, a credit limit and payment terms on a party, and a tree of cost centers. Each can come later as its own change.

**Questions where this file may need a change to be correct**

14. **System accounts differ from conventions C7.** This file lists `fx_difference`, `opening_balance` and `current_year_earnings`. C7 and the `ST-02` brief use `fx_gain_loss`, `opening_balances`, `rounding` and `cheques_under_collection`. Without `cheques_under_collection`, the entry for depositing a cheque and the invariant "deposited cheques equal `cheques_under_collection`" have no account. And `current_year_earnings` is used by no entry. Should `accounts.system_key` take the C7 list?
15. **A voucher with several cheques where one bounces.** `voucher_allocations.released_at` releases a whole allocation. If one of two cheques on a voucher bounces, only part of the voucher's money is undone, and the file cannot record that. Either replace `released_at` with `released_amount` (the part undone), or allow only one cheque per voucher in version 1. Which?
