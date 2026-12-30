# Database

Version 1.1 · step `ST-01` · the reference for stage 2 (database) of every package.

This file holds the 30 tables of section A4 of [the plan](accounting-saas.md), with every column, key and index, and the package that creates each table (section A7). It also gives the order of creation and three ER diagrams. The money and isolation rules come from [the conventions](conventions.md) (C2, C3, C5, C7). A developer writing the migrations of a package should find nothing here left to decide.

## Contents

1. Conventions
2. Creation order
3. Tables: System (13)
4. Tables: Accounting (9)
5. Tables: Trade (8)
6. ER diagrams
7. Seeded for every new company
8. Decisions for the owner to confirm
9. Points for the owner

---

## 1. Conventions

### Type shorthand

| Shorthand | MySQL type | Used for |
| --- | --- | --- |
| `id` | bigint unsigned | Primary keys (auto-increment) and every reference to one |
| `money` | decimal(18,4) | Amounts. A string in PHP (`bcmath`, the `Money` helper) and in JSON, always with four decimals |
| `rate` | decimal(18,8) | Exchange rates: one unit of the foreign currency = this many units of the base currency |
| `percent` | decimal(7,4) | Percentages: `16.0000` is 16% |
| `qty` | decimal(18,4) | Quantities |
| `bool` | boolean (tinyint(1)) | Flags, always `NOT NULL` with a default |
| `state` | varchar(20) | A state or kind, stored as the string value of a PHP backed enum. The allowed values are listed in Notes |
| `ts` | timestamp | Moments, stored in UTC |

Other types are written in full: `varchar(n)`, `char(n)`, `date`, `text`, `json`, `int unsigned`, `smallint unsigned`, `tinyint unsigned`. No column is ever `float` or `double`.

### Rules for every table

- **Engine.** InnoDB, `utf8mb4`, `utf8mb4_unicode_ci`.
- **Primary key.** `id` is an auto-increment `id`. The exceptions are `sessions` and `password_reset_tokens`, which keep Laravel's own shape.
- **Company.** Every company-owned table has `tenant_id id NOT NULL`, a foreign key to `tenants` with restrict. `tenant_id` is the first column of every unique key and every index on that table.
  - Global tables have no `tenant_id`: `tenants`, `plans`, `sessions`, `password_reset_tokens`.
  - `users.tenant_id` and `audit_logs.tenant_id` are nullable, for the platform owner and platform events.
  - The model of every company-owned table uses `BelongsToTenant` (conventions C3).
- **Company-safe references.** Every company-owned table also has a unique key `(tenant_id, id)`, except `audit_logs`, which nothing points at (decision 65). A reference from one company-owned table to another is a composite foreign key: `(tenant_id, x_id)` → `x(tenant_id, id)`. The database therefore refuses a row that points at another company's row, and the foreign key's index starts with `tenant_id`. A reference to a global table (`tenants`, `plans`) is a plain foreign key. A nullable reference is checked only when it is set.
- **Timestamps.** `created_at` and `updated_at` (`ts`, nullable, set by Laravel) are on every table. The append-only tables `audit_logs` and `cheque_events` have only `created_at`, which defaults to `CURRENT_TIMESTAMP`.
- **No soft deletes.** There is no `deleted_at`. A record with history is switched off with `is_active` and never deleted.
- **On delete.** Every foreign key is `ON DELETE RESTRICT ON UPDATE RESTRICT`. The exception is the child rows of a draft document, which use `ON DELETE CASCADE` from their parent: `journal_lines` from `journal_entries`, `invoice_items` from `invoices`, `voucher_allocations` from `vouchers`. Only a draft may be deleted (conventions C4), so the cascade runs only for drafts.
- **States.** A `state` column holds one of the values listed in its Notes. Request validation and the model's enum check it; there is no MySQL `enum`.
- **Checks.** MySQL `CHECK` constraints are written under each table. MySQL 8.0.16 or later enforces them.
- **One of a kind.** "One base currency" and "one default branch" use a stored generated column, `x_marker tinyint AS (IF(flag, 1, NULL)) STORED`, and a unique key `(tenant_id, x_marker)`. MySQL allows many NULLs in a unique key, so only one row can hold `1`.
- **Document numbers.** `number varchar(30)` is NULL while the document is a draft. It is taken from `document_sequences` when the document is posted or approved, in the same transaction. A unique key on a nullable column allows many NULLs, which is what drafts need.
- **References in Notes.** A Notes cell written `→ \`table\`` names the table that the column points at. A polymorphic pair (`x_type`, `x_id`) names its tables in the `x_type` row.
- **Rules lines.** The **Rules** line under each table names the R and V rules it carries, using the names of the brief for `ST-02`. `docs/rules.md` gives them their numbers.

## 2. Creation order

Each package creates only its own tables, in the order given. A table always comes after the tables it points at. A column that points at a table from a later package is added by that later package's migration, and its Notes say so.

| Order | Package | Tables, in order | Count | Why this order |
| --- | --- | --- | --- | --- |
| 1 | PK-00 Foundation | — | 0 | Laravel's own `migrations` table only |
| 2 | PK-01 Companies and sign-in | `tenants`, `currencies`, `branches`, `users`, `sessions`, `password_reset_tokens` | 6 | `tenants` first, because everything points at it. `currencies` and `branches` come before `users` (`users.branch_id`). `users.role_id` waits for PK-02 |
| 3 | PK-02 Users, roles and account security | `roles`, `permissions` | 2 | `permissions` points at `roles`. This package also adds `users.role_id` |
| 4 | PK-03 Settings, numbering and audit log | `tenant_settings`, `document_sequences`, `audit_logs` | 3 | They point only at `tenants` and `users` |
| 5 | PK-04 Chart of accounts, currencies and fiscal periods | `fiscal_years`, `periods`, `accounts`, `exchange_rates` | 4 | `periods` points at `fiscal_years`; `accounts` at `currencies`; `exchange_rates` at `currencies` and `users`. `fiscal_years.closing_entry_id` waits for PK-05 |
| 6 | PK-05 Journal and posting engine | `cost_centers`, `journal_entries`, `journal_lines` | 3 | Lines point at entries, accounts and cost centers. This package also adds `fiscal_years.closing_entry_id`. `journal_lines.partner_id` waits for PK-06 |
| 7 | PK-06 Parties, taxes and cash accounts | `taxes`, `partners`, `cash_accounts` | 3 | All three point at `accounts`. This package also adds `journal_lines.partner_id` |
| 8 | PK-07 Invoices and returns | `invoices`, `invoice_items`, `attachments` | 3 | Items point at invoices, taxes and accounts. `attachments` is used first by invoices |
| 9 | PK-08 Vouchers and cheques | `vouchers`, `voucher_allocations`, `cheques`, `cheque_events` | 4 | Allocations point at vouchers and invoices; cheques at vouchers; events at cheques |
| 10 | PK-09 Reports and dashboard | — | 0 | |
| 11 | PK-10 Subscriptions and platform owner | `plans`, `subscriptions` | 2 | `subscriptions` points at `plans` |
| 12 | PK-11 Data import and export | — | 0 | |
| 13 | PK-12 Production launch | — | 0 | |
| | **Total** | | **30** | |

Laravel's own tables (`migrations`, and `failed_jobs` if kept) are not counted in the 30. Cache and queues use Redis.

---

## 3. Tables: System (13)

### `tenants`

Package: PK-01

A row is one company, the root of isolation.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `name` | varchar(150) | no | | Trading name shown in the app |
| `legal_name` | varchar(200) | yes | NULL | Printed on invoices |
| `tax_number` | varchar(30) | yes | NULL | |
| `country_code` | char(2) | no | `'PS'` | ISO 3166-1 |
| `base_currency_code` | char(3) | no | `'ILS'` | The code of the company's `currencies` row with `is_base = 1`. The two are set together at registration and never change after the first posted entry |
| `locale` | varchar(10) | no | `'ar'` | |
| `timezone` | varchar(40) | no | `'Asia/Hebron'` | |
| `status` | state | no | `'active'` | `active`, `suspended`. `suspended` means the platform owner has blocked the company and nobody in it can sign in. Payment state is kept separately in `subscriptions.status` |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`. No foreign keys.

Rules: companies are isolated; nothing with history is deleted; every change is audit-logged; base currency fixed after the first posted entry.

### `users`

Package: PK-01

A row is one person who signs in. A user belongs to one company; the platform owner belongs to none.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | yes | NULL | → `tenants`. NULL only for the platform owner |
| `branch_id` | id | yes | NULL | → `branches`. Default branch for the user's new documents |
| `role_id` | id | yes | NULL | → `roles`. Added by PK-02's migration, which also gives every existing company user the role `owner` and then adds the check below. NULL only for the platform owner |
| `name` | varchar(150) | no | | |
| `email` | varchar(191) | no | | Unique across the platform, stored lower-case |
| `phone` | varchar(30) | yes | NULL | |
| `password` | varchar(255) | no | | Hash (bcrypt) |
| `is_owner` | bool | no | 0 | 1 for the user who registered the company. This user cannot be switched off or given another role |
| `is_platform_owner` | bool | no | 0 | |
| `is_active` | bool | no | 1 | A user is switched off, never deleted |
| `two_factor_secret` | text | yes | NULL | Encrypted (Laravel `encrypted` cast) |
| `two_factor_recovery_codes` | text | yes | NULL | Encrypted |
| `two_factor_confirmed_at` | ts | yes | NULL | Two-factor is on when this is set |
| `email_verified_at` | ts | yes | NULL | |
| `last_login_at` | ts | yes | NULL | |
| `failed_login_count` | smallint unsigned | no | 0 | Reset on a successful sign-in |
| `locked_until` | ts | yes | NULL | Set after too many failed sign-ins |
| `remember_token` | varchar(100) | yes | NULL | |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `email`. This is the one unique key that does not start with `tenant_id`, because email is unique across the platform.
- Unique `(tenant_id, id)`.
- Foreign keys: `tenant_id` → `tenants` restrict; `(tenant_id, branch_id)` → `branches` restrict; `(tenant_id, role_id)` → `roles` restrict (PK-02).
- Index `(tenant_id, is_active)`.

Checks:
- PK-01: `(is_platform_owner = 1 AND tenant_id IS NULL) OR (is_platform_owner = 0 AND tenant_id IS NOT NULL)`.
- PK-02 replaces it with: `(is_platform_owner = 1 AND tenant_id IS NULL AND role_id IS NULL) OR (is_platform_owner = 0 AND tenant_id IS NOT NULL AND role_id IS NOT NULL)`.
- PK-01, kept by PK-02: `is_platform_owner = 0 OR branch_id IS NULL`. The platform owner has no branch; the composite key to `branches` is not checked while `tenant_id` is NULL, so without this check the platform owner's row could point at any company's branch.

Rules: companies are isolated; email unique; the last owner of a company cannot be removed, switched off or given another role; the plan's user limit holds; nothing with history is deleted; every sign-in is audit-logged.

### `branches`

Package: PK-01

A row is one branch of a company. Registration creates the default branch.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `code` | varchar(20) | no | | |
| `name` | varchar(150) | no | | |
| `address` | text | yes | NULL | |
| `phone` | varchar(30) | yes | NULL | |
| `is_default` | bool | no | 0 | |
| `default_marker` | tinyint | yes | generated | `IF(is_default, 1, NULL)` stored. Allows only one default branch |
| `is_active` | bool | no | 1 | The default branch cannot be switched off |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, code)`, `(tenant_id, default_marker)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict.

Rules: companies are isolated; nothing with history is deleted; the plan's branch limit holds.

### `roles`

Package: PK-02

A row is one of a company's four fixed roles (section A6). Four rows are seeded for every company. There are no custom roles in version 1.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `key` | varchar(30) | no | | `owner`, `accountant`, `data_entry`, `viewer`. `key` is a reserved word in MySQL; Laravel quotes it, and raw SQL must use backticks |
| `name_ar` | varchar(50) | no | | Display name |
| `is_system` | bool | no | 1 | 1 for the four seeded roles, which cannot be renamed or deleted. Always 1 in version 1 |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, key)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict.

Rules: companies are isolated; roles are fixed (no custom roles); every change is audit-logged.

### `permissions`

Package: PK-02

A row is one ability granted to one role, for example `journal.post` for the accountant. There is no pivot table. The seed follows conventions C5.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `role_id` | id | no | | → `roles` |
| `ability` | varchar(100) | no | | An ability name from conventions C5, `resource.action` |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, role_id, ability)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict, `(tenant_id, role_id)` → `roles` restrict.

Rules: companies are isolated; policies check abilities, never role names.

### `sessions`

Package: PK-01

A row is one signed-in browser session (Sanctum cookie session). This is Laravel's own shape. It has no `tenant_id`, because the company comes from the user.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | varchar(255) | no | | Primary key, the session id |
| `user_id` | id | yes | NULL | → `users`, with no foreign key (Laravel's shape). NULL before sign-in |
| `ip_address` | varchar(45) | yes | NULL | |
| `user_agent` | text | yes | NULL | |
| `payload` | longtext | no | | Laravel's session data; internal |
| `last_activity` | int | no | | Unix time |

Keys and indexes: primary `id`; index `user_id`; index `last_activity`.

Rules: sign-in sessions expire; a user switched off loses their sessions.

### `password_reset_tokens`

Package: PK-01

A row is one pending password reset. This is Laravel's own shape. It has no `tenant_id`, because email is unique across the platform.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `email` | varchar(191) | no | | Primary key |
| `token` | varchar(255) | no | | Hashed |
| `created_at` | ts | yes | NULL | A token expires 60 minutes after this |

Keys and indexes: primary `email`.

Rules: a reset token is single-use and expires.

### `audit_logs`

Package: PK-03

A row is one recorded action: who did what, when, and the values before and after. Append-only: a row is never changed or deleted.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | yes | NULL | → `tenants`. NULL only for platform events (plans, suspending a company) |
| `user_id` | id | yes | NULL | → `users`. NULL for system jobs and for a failed sign-in with an unknown email |
| `event` | varchar(30) | no | | `created`, `updated`, `deleted`, `posted`, `reversed`, `approved`, `locked`, `unlocked`, `closed`, `login`, `login_failed`, `logout`, `exported`, `imported`, and the cheque events `deposited`, `collected`, `bounced`, `cleared`, `returned` (PK-08) |
| `auditable_type` | varchar(100) | yes | NULL | Polymorphic: the table of the record, any of the 30 |
| `auditable_id` | id | yes | NULL | The record's id |
| `old_values` | json | yes | NULL | |
| `new_values` | json | yes | NULL | Passwords and two-factor secrets are never written |
| `ip_address` | varchar(45) | yes | NULL | |
| `user_agent` | varchar(255) | yes | NULL | |
| `created_at` | ts | no | CURRENT_TIMESTAMP | |

Keys and indexes:
- Primary `id`.
- Foreign keys: `tenant_id` → `tenants` restrict; `(tenant_id, user_id)` → `users` restrict. When `tenant_id` is NULL (a platform event), the user reference is not checked.
- Indexes `(tenant_id, auditable_type, auditable_id)`, `(tenant_id, created_at)`, `(tenant_id, user_id)`.

Rules: every create, change, state change and sign-in is audit-logged; the audit log is never changed; companies are isolated.

### `tenant_settings`

Package: PK-03

A row is one company setting, stored as a key and a value.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `key` | varchar(100) | no | | Known keys only: `company_address`, `company_phone`, `company_email`, `logo_path`, `invoice_footer`, `default_sales_tax_id`, `default_purchase_tax_id`, `default_branch_id`, `fiscal_year_start_month`, `require_two_factor`. A reserved word; quote it in raw SQL |
| `value` | json | yes | NULL | Validated per key. An id inside it is checked against the company's rows |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, key)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict.

Rules: companies are isolated; every change is audit-logged.

### `document_sequences`

Package: PK-03

A row is the next number for one document type in one series (one fiscal year) of a company.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `document_type` | varchar(30) | no | | `journal_entry`, `sales_invoice`, `purchase_invoice`, `sales_return`, `purchase_return`, `receipt_voucher`, `payment_voucher` |
| `series` | varchar(20) | no | `''` | The fiscal year's `name`, for example `2026`. Not a foreign key, so this table can come before `fiscal_years` |
| `prefix` | varchar(10) | no | | `JV`, `SI`, `PI`, `SR`, `PR`, `RV`, `PV` |
| `next_number` | int unsigned | no | 1 | |
| `padding` | tinyint unsigned | no | 5 | `SI-2026-00001` |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, document_type, series)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict.

How numbers have no gaps:
1. Creating a fiscal year creates its seven rows in the same transaction, so a row exists before it is needed.
2. A number is taken only when a document is posted or approved, inside that transaction. The `Sequence` helper reads the row with `SELECT … FOR UPDATE`, uses `next_number`, and adds one.
3. A transaction that fails rolls the number back with it.
4. Drafts have no number.

Rules: numbers run with no gap and no repeat, per company, type and fiscal year; companies are isolated.

### `attachments`

Package: PK-07

A row is one file attached to a document. The file is on private storage under a folder per company; this row points to it.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `attachable_type` | varchar(50) | no | | Polymorphic: `invoices`, `vouchers`, `journal_entries` |
| `attachable_id` | id | no | | The document's id |
| `disk` | varchar(20) | no | `'private'` | |
| `path` | varchar(255) | no | | Random file name with the detected type's extension, never the original |
| `original_name` | varchar(255) | no | | Cleaned before it is stored: the last part of the path, no character of Unicode categories Cc, Cf, Zl or Zp (decision 104); sent back only as the download's file name |
| `mime_type` | varchar(100) | no | | PDF, JPEG or PNG, detected from the content |
| `size` | int unsigned | no | | Bytes. The limit is in `docs/rules.md` |
| `uploaded_by` | id | no | | → `users` |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict, `(tenant_id, uploaded_by)` → `users` restrict; index `(tenant_id, attachable_type, attachable_id)`.

Rules: companies are isolated; files are private and served only to the company; nothing with history is deleted.

### `plans`

Package: PK-10

A row is one subscription plan that the platform sells. This is a global table.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `code` | varchar(30) | no | | |
| `name_ar` | varchar(100) | no | | |
| `price_monthly` | money | no | 0 | |
| `price_yearly` | money | no | 0 | |
| `currency_code` | char(3) | no | `'USD'` | The platform's billing currency. Not a foreign key, because `currencies` belongs to companies |
| `max_users` | smallint unsigned | yes | NULL | NULL = no limit |
| `max_branches` | smallint unsigned | yes | NULL | NULL = no limit |
| `features` | json | yes | NULL | Feature flags, for example `{"import": true}` |
| `trial_days` | smallint unsigned | no | 14 | |
| `is_active` | bool | no | 1 | A plan in use is switched off, never deleted |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `code`.

Rules: nothing with history is deleted; every change is audit-logged (as a platform event).

### `subscriptions`

Package: PK-10

A row is one period of a company's subscription to a plan. A renewal or a plan change adds a row; old rows are kept.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `plan_id` | id | no | | → `plans` |
| `status` | state | no | `'trial'` | `trial`, `active`, `expired` (the company is read-only), `suspended` (unpaid: read-only until paid). Blocking a company completely is `tenants.status` |
| `billing_cycle` | varchar(10) | yes | NULL | `monthly`, `yearly`. NULL during the trial |
| `starts_at` | ts | no | | |
| `trial_ends_at` | ts | yes | NULL | |
| `current_period_ends_at` | ts | yes | NULL | End of the paid period |
| `suspended_at` | ts | yes | NULL | |
| `notes` | varchar(500) | yes | NULL | For example, how the fee was collected |
| `is_current` | bool | no | 1 | Added to mark the one current row. The service switches the old row off and adds the new one in one transaction |
| `current_marker` | tinyint | yes | generated | `IF(is_current, 1, NULL)` stored. Allows only one current row per company |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, current_marker)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict, `plan_id` → `plans` restrict; index `(tenant_id, status)`.

Rules: an expired or suspended company is read-only; nothing with history is deleted; every change is audit-logged. The platform owner reads every company's row through the platform routes, which never set a company context (conventions C3).

## 4. Tables: Accounting (9)

### `currencies`

Package: PK-01

A row is one currency a company uses. Registration seeds ILS (the base currency, 2 decimals), USD (2) and JOD (3).

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `code` | char(3) | no | | ISO 4217 |
| `name_ar` | varchar(50) | no | | |
| `name_en` | varchar(50) | no | | |
| `symbol` | varchar(10) | no | | |
| `decimal_places` | tinyint unsigned | no | 2 | A calculated document line in this currency is rounded to it, and a typed amount may not have more places (conventions C2, decision 95). Storage always has 4 places |
| `is_base` | bool | no | 0 | |
| `base_marker` | tinyint | yes | generated | `IF(is_base, 1, NULL)` stored. Allows only one base currency |
| `is_active` | bool | no | 1 | The base currency cannot be switched off |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, code)`, `(tenant_id, base_marker)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict.

Rules: the base currency cannot change after the first posted entry; companies are isolated; nothing with history is deleted.

### `exchange_rates`

Package: PK-04

A row is the rate of one foreign currency on one date. A document takes the latest rate on or before its date, keeps a copy, and the user may change that copy before posting.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `currency_id` | id | no | | → `currencies`. Never the base currency |
| `rate_date` | date | no | | |
| `rate` | rate | no | | |
| `created_by` | id | no | | → `users` |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, currency_id, rate_date)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict, `(tenant_id, currency_id)` → `currencies` restrict, `(tenant_id, created_by)` → `users` restrict.

Checks: `rate > 0`.

Rules: a rate is above zero, one per currency and date; the base currency's rate is always 1; companies are isolated.

### `fiscal_years`

Package: PK-04

A row is one fiscal year of a company.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `name` | varchar(20) | no | | For example `2026`. Also the `series` of its document numbers, so no longer than `document_sequences.series` (decision 68) |
| `start_date` | date | no | | |
| `end_date` | date | no | | |
| `status` | state | no | `'open'` | `open`, `closed` |
| `closed_at` | ts | yes | NULL | |
| `closed_by` | id | yes | NULL | → `users` |
| `closing_entry_id` | id | yes | NULL | → `journal_entries`. Added by PK-05's migration. The entry that closes revenue and expense into retained earnings |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, start_date)`, `(tenant_id, name)`, `(tenant_id, id)`.
- Foreign keys: `tenant_id` → `tenants` restrict; `(tenant_id, closed_by)` → `users` restrict; `(tenant_id, closing_entry_id)` → `journal_entries` restrict (PK-05).

Checks: `end_date > start_date`.

Rules: fiscal years do not overlap; a year closes only when all its periods are locked and the trial balance balances; companies are isolated.

### `periods`

Package: PK-04

A row is one month of a fiscal year. A locked period accepts nothing.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `fiscal_year_id` | id | no | | → `fiscal_years` |
| `number` | tinyint unsigned | no | | 1 to 12 |
| `name` | varchar(50) | no | | |
| `start_date` | date | no | | |
| `end_date` | date | no | | |
| `status` | state | no | `'open'` | `open`, `locked` |
| `locked_at` | ts | yes | NULL | |
| `locked_by` | id | yes | NULL | → `users` |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, fiscal_year_id, number)`, `(tenant_id, id)`.
- Foreign keys: `tenant_id` → `tenants` restrict; `(tenant_id, fiscal_year_id)` → `fiscal_years` restrict; `(tenant_id, locked_by)` → `users` restrict.
- Index `(tenant_id, start_date, end_date)`.

Checks: `number BETWEEN 1 AND 12`, `end_date >= start_date`.

Rules: a locked period accepts nothing; periods lock in order, and only the last locked period of an open year can be unlocked; a year's periods cover it with no gap and no overlap; companies are isolated.

### `accounts`

Package: PK-04

A row is one account in a company's chart of accounts, a tree. Only final accounts (`is_group = 0`) take lines.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `parent_id` | id | yes | NULL | → `accounts`. A group account of the same type |
| `code` | varchar(20) | no | | |
| `name_ar` | varchar(150) | no | | |
| `name_en` | varchar(150) | yes | NULL | |
| `type` | state | no | | `asset`, `liability`, `equity`, `revenue`, `expense` |
| `normal_balance` | varchar(6) | no | | `debit`, `credit` |
| `is_group` | bool | no | 0 | |
| `level` | tinyint unsigned | no | 1 | Depth in the tree, 1 at the top. Set by the service |
| `currency_id` | id | yes | NULL | → `currencies`. NULL means any currency; when set, the account takes lines only in that currency |
| `system_key` | varchar(40) | yes | NULL | One of conventions C7: `receivables`, `payables`, `notes_receivable`, `cheques_under_collection`, `notes_payable`, `vat_output`, `vat_input`, `retained_earnings`, `opening_balances`, `fx_gain_loss`, `rounding` |
| `is_active` | bool | no | 1 | A system account cannot be switched off |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, code)`, `(tenant_id, system_key)`, `(tenant_id, id)`.
- Foreign keys: `tenant_id` → `tenants` restrict; `(tenant_id, parent_id)` → `accounts` restrict; `(tenant_id, currency_id)` → `currencies` restrict.

Checks: `system_key IS NULL OR is_group = 0`.

Rules: account code unique in the company; a parent is a group account of the same type; an account with posted lines cannot become a group, change type or change currency; an inactive account accepts no new line; posting only to final, active accounts; companies are isolated; nothing with history is deleted.

### `cost_centers`

Package: PK-05

A row is one cost center, an optional tag on a line for reporting by department or project. It is a tree like the accounts.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `parent_id` | id | yes | NULL | → `cost_centers`. A group cost center |
| `code` | varchar(20) | no | | |
| `name` | varchar(150) | no | | |
| `is_group` | bool | no | 0 | Lines name only final cost centers |
| `is_active` | bool | no | 1 | |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, code)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict, `(tenant_id, parent_id)` → `cost_centers` restrict.

Rules: a line's cost center is final, active and of this company; nothing with history is deleted.

### `journal_entries`

Package: PK-05

A row is the head of one journal entry. Only `PostingService` writes it. After posting, the only changes allowed are `status` to `reversed` and `reversed_by_id`, both made by the service when the reversing entry is posted, with the `updated_at` that save stamps.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `branch_id` | id | yes | NULL | → `branches` |
| `fiscal_year_id` | id | yes | NULL | → `fiscal_years`. Set at posting from `entry_date`; NULL while a draft |
| `period_id` | id | yes | NULL | → `periods`. Set at posting to the open period that contains `entry_date`; NULL while a draft, so a draft does not depend on a period |
| `number` | varchar(30) | yes | NULL | Taken at posting, series `JV` |
| `entry_date` | date | no | | |
| `type` | state | no | `'manual'` | `manual`, `opening`, `sales_invoice`, `purchase_invoice`, `sales_return`, `purchase_return`, `receipt`, `payment`, `cheque`, `closing`, `reversal` |
| `status` | state | no | `'draft'` | `draft`, `posted`, `reversed`. Documents create their entries already `posted` |
| `description` | varchar(500) | no | | |
| `reference` | varchar(50) | yes | NULL | Free reference typed by the user |
| `source_type` | varchar(30) | yes | NULL | Polymorphic: `invoices`, `vouchers`, `cheque_events`, `fiscal_years` (Laravel morph map names). NULL for `manual` and `opening`. A reversing entry has `type = 'reversal'` and `reversal_of_id` set; its source is the document that caused it (the reversing voucher), or NULL for a manual reversal |
| `source_id` | id | yes | NULL | The source document's id |
| `reversal_of_id` | id | yes | NULL | → `journal_entries`. On a reversing entry: the entry it reverses |
| `reversed_by_id` | id | yes | NULL | → `journal_entries`. On a reversed entry: the entry that reversed it |
| `total_debit` | money | no | 0 | Sum of `base_debit` of the lines, kept by `PostingService` |
| `total_credit` | money | no | 0 | Sum of `base_credit` of the lines |
| `created_by` | id | no | | → `users` |
| `posted_by` | id | yes | NULL | → `users` |
| `posted_at` | ts | yes | NULL | |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, number)`, `(tenant_id, reversal_of_id)` (an entry is reversed at most once), `(tenant_id, id)`.
- Foreign keys, all restrict: `tenant_id` → `tenants`; `(tenant_id, branch_id)` → `branches`; `(tenant_id, fiscal_year_id)` → `fiscal_years`; `(tenant_id, period_id)` → `periods`; `(tenant_id, reversal_of_id)` and `(tenant_id, reversed_by_id)` → `journal_entries`; `(tenant_id, created_by)` and `(tenant_id, posted_by)` → `users`.
- Indexes `(tenant_id, entry_date)`, `(tenant_id, status)`, `(tenant_id, source_type, source_id)`, `(tenant_id, period_id)`.

Checks:
- `status = 'draft' OR (total_debit = total_credit AND total_debit > 0)`. A year with nothing to close gets no closing entry; its `closing_entry_id` stays NULL.
- `status = 'draft' OR (number IS NOT NULL AND period_id IS NOT NULL AND fiscal_year_id IS NOT NULL)`.

Rules: entries balance; a posted entry is never edited or deleted; a locked period accepts nothing; the date falls in an open period of an open fiscal year; a draft may be unbalanced; an entry is reversed once, in an open period, and an entry made by a document only through its document; one gateway (`PostingService`); every document posts its entry in the same transaction; numbers have no gaps; companies are isolated.

### `journal_lines`

Package: PK-05

A row is one line of a journal entry. Each line keeps its currency, its rate and its amount in the base currency, and they never change after posting.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `journal_entry_id` | id | no | | → `journal_entries`. Cascade on delete (a draft only) |
| `line_no` | smallint unsigned | no | | |
| `account_id` | id | no | | → `accounts`. A final, active account |
| `partner_id` | id | yes | NULL | → `partners`. Added by PK-06's migration. Required on a line to an account a partner uses as its receivable or payable account |
| `cost_center_id` | id | yes | NULL | → `cost_centers` |
| `description` | varchar(255) | yes | NULL | |
| `currency_id` | id | no | | → `currencies` |
| `exchange_rate` | rate | no | 1 | 1 for the base currency |
| `debit` | money | no | 0 | In the line's currency |
| `credit` | money | no | 0 | In the line's currency |
| `base_debit` | money | no | 0 | `round(debit × exchange_rate)` to the base currency's places (conventions C2) |
| `base_credit` | money | no | 0 | The same for `credit` |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, journal_entry_id, line_no)`, `(tenant_id, id)`.
- Foreign keys: `tenant_id` → `tenants` restrict; `(tenant_id, journal_entry_id)` → `journal_entries` **cascade**; `(tenant_id, account_id)` → `accounts` restrict; `(tenant_id, partner_id)` → `partners` restrict (PK-06); `(tenant_id, cost_center_id)` → `cost_centers` restrict; `(tenant_id, currency_id)` → `currencies` restrict.
- Indexes `(tenant_id, account_id, journal_entry_id)`, `(tenant_id, partner_id, journal_entry_id)`.

Checks: `debit >= 0 AND credit >= 0 AND NOT (debit > 0 AND credit > 0)`, `exchange_rate > 0`.

Rounding (conventions C2): when the base debits and base credits of a foreign-currency entry differ by rounding only, `PostingService` adds one base-currency line on the `rounding` account for the difference, then checks the balance. A difference above the limit of conventions C2 is refused: `0.05`, and for an invoice's or a return's entry the larger of `0.05` and half of the base currency's smallest unit a line (decision 167).

Rules: entries balance; a line has a debit or a credit above zero, never both, never neither; every line keeps its currency, rate and base amount; the line's currency matches a single-currency account, and a rate is required when the currency is not the base; a line on a receivables or payables account names a partner; posting only to final, active accounts; one gateway (`PostingService`); amounts are decimal; companies are isolated.

### `taxes`

Package: PK-06

A row is one tax rate with its two accounts. Registration seeds VAT 16% (`VAT16`), for the accountant to confirm. An invoice line keeps a copy of the rate, so editing a rate changes only new invoices.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `code` | varchar(20) | no | | |
| `name` | varchar(100) | no | | |
| `rate` | percent | no | | |
| `sales_account_id` | id | no | | → `accounts`. Output tax, a final liability account (`vat_output` in the seed) |
| `purchase_account_id` | id | no | | → `accounts`. Input tax, a final asset account (`vat_input` in the seed) |
| `is_active` | bool | no | 1 | |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, code)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict, `(tenant_id, sales_account_id)` and `(tenant_id, purchase_account_id)` → `accounts` restrict.

Checks: `rate >= 0 AND rate <= 100`.

Rules: a rate is from 0 to 100, and its two accounts are final accounts; companies are isolated; nothing with history is deleted.

## 5. Tables: Trade (8)

### `partners`

Package: PK-06

A row is one customer, one supplier, or one party that is both. Its balance is the sum of the lines that carry its `partner_id`.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `code` | varchar(20) | no | | |
| `name` | varchar(150) | no | | |
| `is_customer` | bool | no | 0 | |
| `is_supplier` | bool | no | 0 | |
| `tax_number` | varchar(30) | yes | NULL | |
| `phone` | varchar(30) | yes | NULL | |
| `email` | varchar(191) | yes | NULL | |
| `address` | text | yes | NULL | Up to 500 characters (the Form Request, decision 103) |
| `currency_id` | id | yes | NULL | → `currencies`. Proposed currency for its documents |
| `receivable_account_id` | id | yes | NULL | → `accounts`. The control account its customer lines go to. Set to the `receivables` system account unless the user picks another final asset account |
| `payable_account_id` | id | yes | NULL | → `accounts`. The control account its supplier lines go to. Set to `payables` by default |
| `credit_limit` | money | yes | NULL | NULL = no limit, 0 = no credit, never below zero. Kept for a customer only (decision 103). A warning in version 1, not a block |
| `payment_terms_days` | smallint unsigned | yes | NULL | Proposes the due date |
| `notes` | text | yes | NULL | |
| `is_active` | bool | no | 1 | |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, code)`, `(tenant_id, id)`.
- Foreign keys: `tenant_id` → `tenants` restrict; `(tenant_id, currency_id)` → `currencies` restrict; `(tenant_id, receivable_account_id)` and `(tenant_id, payable_account_id)` → `accounts` restrict.
- Index `(tenant_id, name)`.

Checks: `is_customer = 1 OR is_supplier = 1`, `is_customer = 0 OR receivable_account_id IS NOT NULL`, `is_supplier = 0 OR payable_account_id IS NOT NULL`, `credit_limit IS NULL OR credit_limit >= 0`.

Rules: partner code unique; a partner is a customer, a supplier or both; customer balances equal the receivables account (invariant); companies are isolated; nothing with history is deleted.

### `cash_accounts`

Package: PK-06

A row is one cash box or bank account, tied to one final account of the chart.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `branch_id` | id | yes | NULL | → `branches` |
| `type` | state | no | | `cash`, `bank` |
| `name` | varchar(150) | no | | |
| `account_id` | id | no | | → `accounts`. A final asset account in the same currency |
| `currency_id` | id | no | | → `currencies` |
| `bank_name` | varchar(100) | yes | NULL | Bank only |
| `bank_branch` | varchar(100) | yes | NULL | Bank only |
| `account_number` | varchar(50) | yes | NULL | Bank only |
| `iban` | varchar(34) | yes | NULL | Bank only |
| `is_active` | bool | no | 1 | |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, account_id)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict, `(tenant_id, branch_id)` → `branches`, `(tenant_id, account_id)` → `accounts`, `(tenant_id, currency_id)` → `currencies`, all restrict.

Rules: a cash account's ledger account is a final asset account, used by one cash account only, in the same currency; a cash box cannot go below zero; companies are isolated.

### `invoices`

Package: PK-07

A row is one sales invoice, purchase invoice or return. Approving it posts its entry through `PostingService` in the same transaction. The server calculates every total from the lines.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `branch_id` | id | yes | NULL | → `branches` |
| `type` | state | no | | `sales`, `purchase`, `sales_return`, `purchase_return` |
| `number` | varchar(30) | yes | NULL | Taken at approval, series `SI`, `PI`, `SR` or `PR` |
| `status` | state | no | `'draft'` | `draft`, `approved`, `partially_paid`, `paid`, `cancelled` (fully returned). After approval only the voucher, return and cheque services change it |
| `partner_id` | id | no | | → `partners` |
| `invoice_date` | date | no | | |
| `due_date` | date | yes | NULL | |
| `currency_id` | id | no | | → `currencies` |
| `exchange_rate` | rate | no | 1 | |
| `prices_include_tax` | bool | no | 0 | When 1, `unit_price` includes tax and the line is split by the server |
| `original_invoice_id` | id | yes | NULL | → `invoices`. Returns only: the approved invoice returned |
| `reference` | varchar(50) | yes | NULL | Purchases and purchase returns: the supplier's own number. NULL on sales |
| `notes` | text | yes | NULL | |
| `subtotal` | money | no | 0 | Sum of `line_subtotal` |
| `discount_total` | money | no | 0 | Sum of `discount_amount` |
| `tax_total` | money | no | 0 | Sum of `tax_amount` |
| `total` | money | no | 0 | Sum of `line_total` |
| `paid_amount` | money | no | 0 | Sum over its allocations of `amount − released_amount`. Kept by the voucher and cheque services in the same transaction |
| `returned_total` | money | no | 0 | Added so returns are not mixed with payments: the sum of `total` of its approved returns. Kept by the return service. The open balance is `total − paid_amount − returned_total`; below zero, it is a credit owed to the partner |
| `base_total` | money | no | 0 | `round(total × exchange_rate)` in the base currency |
| `journal_entry_id` | id | yes | NULL | → `journal_entries`. Set at approval |
| `created_by` | id | no | | → `users` |
| `approved_by` | id | yes | NULL | → `users` |
| `approved_at` | ts | yes | NULL | |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique: `(tenant_id, type, number)`; `(tenant_id, journal_entry_id)`; `(tenant_id, type, partner_id, reference)` (a supplier's number is not entered twice); `(tenant_id, id)`.
- Foreign keys, all restrict: `tenant_id` → `tenants`; `(tenant_id, branch_id)` → `branches`; `(tenant_id, partner_id)` → `partners`; `(tenant_id, currency_id)` → `currencies`; `(tenant_id, original_invoice_id)` → `invoices`; `(tenant_id, journal_entry_id)` → `journal_entries`; `(tenant_id, created_by)` and `(tenant_id, approved_by)` → `users`.
- Indexes `(tenant_id, partner_id, status)`, `(tenant_id, invoice_date)`, `(tenant_id, due_date)`, `(tenant_id, original_invoice_id)`.

Checks:
- `(type IN ('sales_return', 'purchase_return')) = (original_invoice_id IS NOT NULL)`.
- `due_date IS NULL OR due_date >= invoice_date`.
- `exchange_rate > 0`.
- `paid_amount >= 0 AND returned_total >= 0`.

Rules: at least one line; the partner is an active customer for sales and an active supplier for purchases (a return keeps its original's partner); the due date is not before the invoice date; totals are calculated by the server; only a draft is edited or deleted; a return names an approved invoice of the same partner and currency and returns no more than was sold; a supplier's number is not entered twice; every document posts its entry in the same transaction; a locked period accepts nothing; numbers have no gaps; companies are isolated.

### `invoice_items`

Package: PK-07

A row is one invoice line: a description, an account, a quantity, a price and a tax. There is no product. A nullable `product_id` can be added later without changing the accounting.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `invoice_id` | id | no | | → `invoices`. Cascade on delete (a draft only) |
| `line_no` | smallint unsigned | no | | |
| `description` | varchar(255) | no | | |
| `account_id` | id | no | | → `accounts`. A final revenue account on sales; an expense or asset account on purchases; never an account with a `system_key` (PK-07 section 7 point 13) |
| `cost_center_id` | id | yes | NULL | → `cost_centers` |
| `original_item_id` | id | yes | NULL | → `invoice_items`. Added because the returned quantity is checked per line. On a return line: the line of the original invoice |
| `quantity` | qty | no | 1 | |
| `unit_price` | money | no | | |
| `discount_amount` | money | no | 0 | Not above `quantity × unit_price` |
| `tax_id` | id | yes | NULL | → `taxes` |
| `tax_rate` | percent | no | 0 | Copied from the tax when the line is saved and again at approval. Frozen after approval. A return line copies its original line's rate and keeps it |
| `line_subtotal` | money | no | | Net of tax, in the invoice currency's places, by V-23: `round(quantity × unit_price − discount_amount)`; with `prices_include_tax`, `line_total − tax_amount`. A return line: its share of the gross less its discount share, or `line_total − tax_amount` with `prices_include_tax` (V-25) |
| `tax_amount` | money | no | 0 | By V-23: `round(line_subtotal × tax_rate / 100)`; with `prices_include_tax`, `round(line_total × tax_rate / (100 + tax_rate))`. A return line takes its share of the original line's tax (V-25) |
| `line_total` | money | no | | `line_subtotal + tax_amount`; with `prices_include_tax`, `round(quantity × unit_price − discount_amount)`; on a return line, less its discount share instead (V-25) |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, invoice_id, line_no)`, `(tenant_id, id)`.
- Foreign keys: `tenant_id` → `tenants` restrict; `(tenant_id, invoice_id)` → `invoices` **cascade**; `(tenant_id, account_id)` → `accounts` restrict; `(tenant_id, cost_center_id)` → `cost_centers` restrict; `(tenant_id, original_item_id)` → `invoice_items` restrict; `(tenant_id, tax_id)` → `taxes` restrict.

Checks: `quantity > 0`, `unit_price >= 0`, `discount_amount >= 0`.

Rules: quantity above zero, price zero or more, discount not above the line amount; totals are calculated by the server; returned quantity per line, over all returns, is not above the original; posting only to final accounts; amounts are decimal; companies are isolated.

### `vouchers`

Package: PK-08

A row is one receipt voucher or payment voucher. Posting it posts its entry. A posted voucher is undone only by a reversing voucher.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `branch_id` | id | yes | NULL | → `branches` |
| `type` | state | no | | `receipt`, `payment` |
| `number` | varchar(30) | yes | NULL | Taken at posting, series `RV` or `PV` |
| `status` | state | no | `'draft'` | `draft`, `posted`, `reversed` |
| `voucher_date` | date | no | | |
| `partner_id` | id | yes | NULL | → `partners` |
| `counter_account_id` | id | yes | NULL | → `accounts`. A final account, used when there is no partner (for example an expense paid in cash) |
| `cash_account_id` | id | yes | NULL | → `cash_accounts`. NULL when paid by cheque (the cheques carry the money) |
| `payment_method` | state | no | | `cash`, `bank_transfer`, `cheque` |
| `currency_id` | id | no | | → `currencies` |
| `exchange_rate` | rate | no | 1 | |
| `amount` | money | no | | For `cheque`, the sum of its cheques |
| `base_amount` | money | no | | `round(amount × exchange_rate)` in the base currency |
| `description` | varchar(500) | yes | NULL | |
| `reference` | varchar(50) | yes | NULL | Free reference, for example a transfer number |
| `journal_entry_id` | id | yes | NULL | → `journal_entries`. Set at posting |
| `reversal_of_id` | id | yes | NULL | → `vouchers`. On a reversing voucher: the voucher it reverses |
| `created_by` | id | no | | → `users` |
| `posted_by` | id | yes | NULL | → `users` |
| `posted_at` | ts | yes | NULL | |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, type, number)`, `(tenant_id, journal_entry_id)`, `(tenant_id, reversal_of_id)`, `(tenant_id, id)`.
- Foreign keys, all restrict: `tenant_id` → `tenants`; `(tenant_id, branch_id)` → `branches`; `(tenant_id, partner_id)` → `partners`; `(tenant_id, counter_account_id)` → `accounts`; `(tenant_id, cash_account_id)` → `cash_accounts`; `(tenant_id, currency_id)` → `currencies`; `(tenant_id, journal_entry_id)` → `journal_entries`; `(tenant_id, reversal_of_id)` → `vouchers`; `(tenant_id, created_by)` and `(tenant_id, posted_by)` → `users`.
- Indexes `(tenant_id, partner_id, voucher_date)`, `(tenant_id, cash_account_id, voucher_date)`.

Checks:
- `(partner_id IS NULL) <> (counter_account_id IS NULL)`: exactly one is set.
- `amount > 0`, `exchange_rate > 0`.
- `(payment_method = 'cheque') = (cash_account_id IS NULL)`.

Rules: the amount is above zero and allocations together are not above it; the cash account's currency equals the voucher's; a cash box cannot go below zero; the cheques of a voucher add up to its amount; every document posts its entry in the same transaction; a locked period accepts nothing; numbers have no gaps; companies are isolated.

### `voucher_allocations`

Package: PK-08

A row is the part of one voucher that settles one invoice. In version 1 the invoice is in the voucher's currency, so the amount needs no conversion.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `voucher_id` | id | no | | → `vouchers`. Cascade on delete (a draft only) |
| `invoice_id` | id | no | | → `invoices`. Approved, of the same partner and currency, and of the matching kind |
| `amount` | money | no | | |
| `released_amount` | money | no | 0 | Added so that money undone stops counting. Raised, in the same transaction, when the voucher is reversed (to the full `amount`) or one of its cheques bounces (by that cheque's amount, spread over the voucher's allocations in the order `docs/rules.md` sets). The invoice's `paid_amount` and `status` are then recalculated |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes: primary `id`; unique `(tenant_id, voucher_id, invoice_id)`, `(tenant_id, id)`; foreign `tenant_id` → `tenants` restrict, `(tenant_id, voucher_id)` → `vouchers` **cascade**, `(tenant_id, invoice_id)` → `invoices` restrict; index `(tenant_id, invoice_id)`.

Checks: `amount > 0`, `released_amount >= 0 AND released_amount <= amount`.

Rules: an allocation is not above the invoice's remaining balance; the invoice is approved, of the same partner and currency, and of the matching kind (receipt with sales, payment with purchases); allocations together are not above the voucher's amount; companies are isolated.

### `cheques`

Package: PK-08

A row is one cheque: incoming (received from a customer) or outgoing (issued to a supplier). `status` is where the cheque is now; `cheque_events` is how it got there.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `direction` | state | no | | `incoming`, `outgoing` |
| `voucher_id` | id | no | | → `vouchers`. The receipt or payment voucher that carries it |
| `partner_id` | id | no | | → `partners` |
| `cheque_number` | varchar(30) | no | | |
| `bank_name` | varchar(100) | no | | The bank the cheque is drawn on |
| `drawer_name` | varchar(150) | yes | NULL | Who signed it, when not the partner |
| `due_date` | date | no | | |
| `amount` | money | no | | |
| `currency_id` | id | no | | → `currencies`. The voucher's currency |
| `status` | state | no | | Incoming: `in_hand`, `deposited`, `collected`, `bounced`. Outgoing: `issued`, `cleared`, `returned` |
| `cash_account_id` | id | yes | NULL | → `cash_accounts`. The bank it is deposited in (incoming), or drawn on (outgoing, required). NULL while an incoming cheque is in hand |
| `issued_bank_id` | id | yes | | → `cash_accounts` (no foreign key of its own; the same id as `cash_account_id`). Stored generated column, so no default: `cash_account_id` for an outgoing cheque that is not `returned`, NULL for an incoming or a returned one. Added for the unique key below (decision 105) |
| `created_at` | ts | yes | NULL | |
| `updated_at` | ts | yes | NULL | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, id)`.
- Unique `(tenant_id, issued_bank_id, cheque_number)`: an outgoing cheque's number once per bank while it is not returned, so a returned cheque presented again can be paid by a new voucher; incoming cheques, NULL there, never collide.
- Foreign keys, all restrict: `tenant_id` → `tenants`; `(tenant_id, voucher_id)` → `vouchers`; `(tenant_id, partner_id)` → `partners`; `(tenant_id, currency_id)` → `currencies`; `(tenant_id, cash_account_id)` → `cash_accounts`.
- Indexes `(tenant_id, status, due_date)`, `(tenant_id, partner_id)`, `(tenant_id, voucher_id)`.

Checks: `amount > 0`, `direction = 'incoming' OR cash_account_id IS NOT NULL`.

Rules: number, bank and due date are required, the due date not before the voucher's; an outgoing number is used once per bank, unless returned; a cheque moves only along its allowed path; cheques in hand equal the notes-receivable account (invariant); companies are isolated.

### `cheque_events`

Package: PK-08

A row is one change of a cheque's state, with the entry that change posted. Append-only.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `id` | id | no | auto | |
| `tenant_id` | id | no | | → `tenants` |
| `cheque_id` | id | no | | → `cheques` |
| `event` | state | no | | `received`, `deposited`, `collected`, `bounced`, `issued`, `cleared`, `returned` |
| `event_date` | date | no | | Not before the cheque's previous event |
| `cash_account_id` | id | yes | NULL | → `cash_accounts`. The bank for `deposited`, `collected` and `cleared` |
| `journal_entry_id` | id | yes | NULL | → `journal_entries`. NULL for `received` and `issued`, whose entry is the voucher's |
| `notes` | varchar(500) | yes | NULL | For example why a cheque bounced |
| `created_by` | id | no | | → `users` |
| `created_at` | ts | no | CURRENT_TIMESTAMP | |

Keys and indexes:
- Primary `id`.
- Unique `(tenant_id, journal_entry_id)`, `(tenant_id, id)`.
- Foreign keys, all restrict: `tenant_id` → `tenants`; `(tenant_id, cheque_id)` → `cheques`; `(tenant_id, cash_account_id)` → `cash_accounts`; `(tenant_id, journal_entry_id)` → `journal_entries`; `(tenant_id, created_by)` → `users`.
- Index `(tenant_id, cheque_id, event_date)`.

Rules: a cheque moves only along its allowed path, and an event is not dated before the one before it; every document posts its entry in the same transaction; a locked period accepts nothing; companies are isolated.

---

## 6. ER diagrams

The diagrams show relations only. Every company-owned table points at `tenants`; that line is drawn only in the system diagram. A table that belongs to another group appears where it is needed.

### 6.1 System

```mermaid
erDiagram
  tenants ||--o{ users : employs
  tenants ||--o{ branches : has
  tenants ||--o{ currencies : uses
  tenants ||--o{ roles : has
  tenants ||--o{ tenant_settings : configures
  tenants ||--o{ document_sequences : numbers
  tenants ||--o{ audit_logs : records
  tenants ||--o{ attachments : stores
  tenants ||--o{ subscriptions : subscribes
  plans ||--o{ subscriptions : priced_by
  roles ||--o{ permissions : grants
  roles |o--o{ users : given_to
  branches |o--o{ users : default_branch
  users |o--o{ sessions : signs_in
  users |o--o{ audit_logs : acts
  users ||--o{ attachments : uploads
  password_reset_tokens }o..o| users : resets_by_email
```

### 6.2 Accounting

```mermaid
erDiagram
  currencies ||--o{ exchange_rates : rated_by
  currencies |o--o{ accounts : limits
  fiscal_years ||--|{ periods : divided_into
  fiscal_years |o--o| journal_entries : closed_by
  fiscal_years |o--o{ journal_entries : contains
  periods |o--o{ journal_entries : contains
  accounts |o--o{ accounts : parent_of
  cost_centers |o--o{ cost_centers : parent_of
  journal_entries ||--|{ journal_lines : has
  journal_entries |o--o| journal_entries : reverses
  accounts ||--o{ journal_lines : posted_to
  currencies ||--o{ journal_lines : in
  cost_centers |o--o{ journal_lines : tags
  partners |o--o{ journal_lines : subledger
  accounts ||--o{ taxes : output_tax
  accounts ||--o{ taxes : input_tax
```

### 6.3 Trade

```mermaid
erDiagram
  partners ||--o{ invoices : billed
  accounts |o--o{ partners : control_account
  invoices ||--|{ invoice_items : has
  invoices |o--o{ invoices : returned_by
  invoice_items |o--o{ invoice_items : returned_by
  accounts ||--o{ invoice_items : revenue_or_expense
  taxes |o--o{ invoice_items : taxed_by
  cost_centers |o--o{ invoice_items : tags
  accounts ||--o| cash_accounts : ledger_of
  partners |o--o{ vouchers : pays_or_receives
  accounts |o--o{ vouchers : counter_account
  cash_accounts |o--o{ vouchers : through
  vouchers |o--o| vouchers : reverses
  vouchers ||--o{ voucher_allocations : allocated
  invoices ||--o{ voucher_allocations : settled_by
  vouchers ||--o{ cheques : carries
  partners ||--o{ cheques : drawn_by_or_to
  cash_accounts |o--o{ cheques : bank
  cheques ||--|{ cheque_events : history
  cash_accounts |o--o{ cheque_events : bank
  journal_entries |o--o| invoices : posts
  journal_entries |o--o| vouchers : posts
  journal_entries |o--o| cheque_events : posts
```

## 7. Seeded for every new company

Registration creates these rows in one transaction. Each package adds its part to the registration service.

| Package | Rows |
| --- | --- |
| PK-01 | The `tenants` row; the default branch; the owner user (`is_owner = 1`); currencies ILS (base, 2 places), USD (2) and JOD (3) |
| PK-02 | The four roles and their permissions (conventions C5); the owner gets the role `owner` |
| PK-03 | Default settings |
| PK-04 | The default chart of accounts with the system accounts of conventions C7 (reviewed by the accountant in week 4) |
| PK-06 | The tax `VAT16` at 16% on `vat_output` and `vat_input`, set as `default_sales_tax_id` and `default_purchase_tax_id` |
| PK-10 | The registration plan `starter` is inserted by a migration, not seeded (decision 96); the demo company gets a yearly paid (`active`) period on it |

The owner creates the first fiscal year in flow F2; it is not seeded. Creating it creates its 12 periods and its `document_sequences` rows.

## 8. Decisions for the owner to confirm

1. `currencies` is created in PK-01 and `attachments` in PK-07, so the counts per package match section A7.
2. A user belongs to one company; email is unique across the platform; one role per user.
3. Sign-in is by Sanctum cookie sessions; the two-factor fields are columns on `users`.
4. A document gets its number only when it is posted or approved; a draft has none.
5. A voucher is allocated only to invoices in its own currency in version 1.
6. Default VAT is 16%, editable; the accountant confirms the rate.
7. Laravel's own tables (`migrations`, and a failed-jobs store if kept) are not counted in the 30. Cache and queues use Redis.

## 9. Points for the owner

**Decided by the owner (29 November 2026, plan section A9):** version 1 has invoice-line discounts (`invoice_items.discount_amount`), tax-inclusive prices (`invoices.prices_include_tax`), a cost center on an invoice line, a credit limit and payment terms on a party, a tree of cost centers, and roles stored per company.

**Still open.** The brief did not settle the points below, so this file took the safest reading. Each one can be changed before PK-01 starts. Points 1, 3, 4 and 5 are open questions for the owner.

1. **Company-safe foreign keys.** References between company tables are composite, `(tenant_id, x_id)`. The database then refuses a link to another company's row, which backs up the company filter. The cost is one extra unique key `(tenant_id, id)` per table.
2. **Suspension has two meanings.** `tenants.status = suspended` blocks the company completely, an action of the platform owner. `subscriptions.status = suspended` means unpaid, and the company becomes read-only.
3. **One current subscription.** `subscriptions` has `is_current`, so "the current row" is never a guess.
4. **Released allocations and returns.** When a voucher is reversed, or one of its cheques bounces, `released_amount` on its allocations rises by the money undone, which stops counting toward the invoice. Returns are kept apart in `invoices.returned_total`.
5. **Return lines point at their original line.** `invoice_items.original_item_id` was added, so the returned quantity can be checked line by line.
6. **A draft entry has no period.** `journal_entries.period_id` and `fiscal_year_id` are set at posting, so locking a period never leaves a draft pointing at it.
7. **A reversed entry changes only its state.** The original entry's `status` becomes `reversed` and gets `reversed_by_id`; its lines and amounts never change.
8. **The `key` columns.** `roles.key` and `tenant_settings.key` keep the brief's name. `key` is reserved in MySQL, so raw SQL must quote it.
