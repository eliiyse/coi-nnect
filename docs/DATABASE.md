# Database design

MySQL / MariaDB, InnoDB, `utf8mb4`. Created by [`database/coi_nnect.sql`](../database/coi_nnect.sql) (structure plus sample organization data).

```bash
php scripts/setup_db.php          # create the database and import the dump
php scripts/setup_db.php --fresh  # drop and rebuild (deletes data)
php scripts/create_admin.php      # create the first administrator (the dump has no usable login)
```

## Integrity features
- **43 foreign keys** with explicit `ON DELETE` rules (`CASCADE` for child rows such as registrations and permissions, `SET NULL` for audit-style references such as `created_by`, default `RESTRICT` for `users.role_id`).
- Primary keys on every table; **unique keys** where the business rule demands it (`uq_fee` one fee per student/term, `uq_officer_event`, `uq_login_user_ip`, transaction reference numbers, student numbers).
- Secondary indexes on filter/sort columns (`idx_txn_date`, `idx_txn_status`, `idx_msg_pair`, …) so list pages can paginate with `LIMIT/OFFSET` instead of loading full tables.
- Money stored as `DECIMAL`, timestamps as `DATETIME`/`TIMESTAMP`, status columns as constrained `ENUM`s.
- Passwords and security answers are stored only as bcrypt hashes.
- `scripts/check.php` verifies that every FK target exists, every table in the dump exists, and every table the PHP code queries exists in the schema.

## Setup / migration strategy
- Optional: `database/migrations/NNN_name.sql` can hold incremental changes. `php scripts/migrate.php` applies pending files and records them in `schema_migrations`; `setup_db.php` runs it automatically when that folder exists.
- `database/coi_nnect.sql` is the single source of truth for a fresh install; `setup_db.php` creates the database and imports it.
- `src/upgrade.php`, `src/event_rules.php` and `src/permissions.php` contain small, idempotent *self-healing* upgrades (`SHOW COLUMNS` → `ALTER TABLE`) so databases created from older dumps keep working.
- The dump contains sample students, events, transactions, templates and the default RBAC matrix. It has **no usable accounts**: users 1-6 are the former demo accounts, kept disabled (`Inactive`, unusable password) only so audit history stays attributable. `database/retire_demo_accounts.sql` applies the same change to an existing database.

## Entity-relationship diagram

```mermaid
erDiagram
    users ||--o{ announcements : "created_by"
    events ||--o{ attendance : "event_id"
    students ||--o{ attendance : "student_id"
    users ||--o{ attendance : "recorded_by"
    attendance ||--o{ attendance_corrections : "attendance_id"
    users ||--o{ attendance_corrections : "requested_by"
    users ||--o{ attendance_corrections : "decided_by"
    financial_categories ||--o{ budgets : "category_id"
    users ||--o{ budgets : "created_by"
    users ||--o{ compliance_templates : "created_by"
    users ||--o{ compliance_templates : "approved_by"
    users ||--o{ events : "created_by"
    events ||--o{ event_registrations : "event_id"
    students ||--o{ event_registrations : "student_id"
    financial_transactions ||--o{ financial_receipts : "transaction_id"
    users ||--o{ financial_receipts : "created_by"
    financial_categories ||--o{ financial_transactions : "category_id"
    users ||--o{ financial_transactions : "verified_by"
    users ||--o{ financial_transactions : "created_by"
    financial_transactions ||--o{ financial_verifications : "transaction_id"
    users ||--o{ financial_verifications : "user_id"
    compliance_templates ||--o{ generated_documents : "template_id"
    template_versions ||--o{ generated_documents : "version_id"
    students ||--o{ generated_documents : "student_id"
    users ||--o{ generated_documents : "generated_by"
    users ||--o{ notifications : "target_user"
    notifications ||--o{ notification_reads : "notification_id"
    users ||--o{ notification_reads : "user_id"
    users ||--o{ officer_event_access : "user_id"
    events ||--o{ officer_event_access : "event_id"
    users ||--o{ officer_event_access : "granted_by"
    students ||--o{ org_fee_payments : "student_id"
    financial_transactions ||--o{ org_fee_payments : "transaction_id"
    users ||--o{ org_fee_payments : "recorded_by"
    students ||--o{ org_positions : "student_id"
    users ||--o{ org_positions : "appointed_by"
    compliance_templates ||--o{ template_versions : "template_id"
    users ||--o{ template_versions : "updated_by"
    roles ||--o{ users : "role_id"
    students ||--o{ users : "student_id"
    roles ||--o{ role_permissions : "role_id"
    users ||--o{ messages : "sender_id"
    users ||--o{ messages : "recipient_id"
```

## Tables

| Table | Columns | Foreign keys |
|---|---|---|
| `activity_logs` | 9 | — |
| `announcements` | 9 | `created_by` → `users` (set null) |
| `attendance` | 14 | `event_id` → `events` (cascade)<br>`student_id` → `students` (cascade)<br>`recorded_by` → `users` (set null) |
| `attendance_corrections` | 13 | `attendance_id` → `attendance` (cascade)<br>`requested_by` → `users` (set null)<br>`decided_by` → `users` (set null) |
| `budgets` | 8 | `category_id` → `financial_categories` (cascade)<br>`created_by` → `users` (set null) |
| `compliance_templates` | 10 | `created_by` → `users` (set null)<br>`approved_by` → `users` (set null) |
| `event_registrations` | 6 | `event_id` → `events` (cascade)<br>`student_id` → `students` (cascade) |
| `events` | 17 | `created_by` → `users` (set null) |
| `financial_categories` | 4 | — |
| `financial_receipts` | 12 | `transaction_id` → `financial_transactions` (cascade)<br>`created_by` → `users` (set null) |
| `financial_transactions` | 20 | `category_id` → `financial_categories` (restrict)<br>`verified_by` → `users` (set null)<br>`created_by` → `users` (set null) |
| `financial_verifications` | 6 | `transaction_id` → `financial_transactions` (cascade)<br>`user_id` → `users` (set null) |
| `generated_documents` | 8 | `template_id` → `compliance_templates` (cascade)<br>`version_id` → `template_versions` (cascade)<br>`student_id` → `students` (set null)<br>`generated_by` → `users` (set null) |
| `login_attempts` | 6 | — |
| `messages` | 10 | `sender_id` → `users` (cascade)<br>`recipient_id` → `users` (cascade) |
| `notification_reads` | 3 | `notification_id` → `notifications` (cascade)<br>`user_id` → `users` (cascade) |
| `notifications` | 8 | `target_user` → `users` (cascade) |
| `officer_event_access` | 7 | `user_id` → `users` (cascade)<br>`event_id` → `events` (cascade)<br>`granted_by` → `users` (set null) |
| `org_fee_payments` | 11 | `student_id` → `students` (cascade)<br>`transaction_id` → `financial_transactions` (set null)<br>`recorded_by` → `users` (set null) |
| `org_positions` | 11 | `student_id` → `students` (cascade)<br>`appointed_by` → `users` (set null) |
| `role_permissions` | 2 | `role_id` → `roles` (cascade) |
| `roles` | 3 | — |
| `students` | 15 | — |
| `system_settings` | 3 | — |
| `template_versions` | 8 | `template_id` → `compliance_templates` (cascade)<br>`updated_by` → `users` (set null) |
| `users` | 15 | `role_id` → `roles` (restrict)<br>`student_id` → `students` (set null) |
