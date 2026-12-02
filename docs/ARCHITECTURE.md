# Architecture

COI-Nnect is a classic server-rendered PHP application with a deliberately small, framework-free core.
The goal is clear separation between **web pages**, **application code**, **configuration** and **data**.

```
Browser ──► public/<module>/<page>.php ──► src/auth.php (bootstrap)
                    │                           ├─ config/*.php   (.env → constants, PDO)
                    │                           ├─ src/error_handler.php  (logging, error pages, headers)
                    │                           ├─ src/helpers.php        (escaping, formatting, flash, UI helpers)
                    │                           ├─ src/database.php       (prepared-statement helpers, settings, audit log, pagination)
                    │                           ├─ src/security.php       (CSRF, login guards, current user)
                    │                           ├─ src/permissions.php    (RBAC matrix, can())
                    │                           ├─ src/domain.php         (finance totals, academic year, notifications, positions)
                    │                           ├─ src/export.php + pdf.php (CSV / native PDF)
                    │                           └─ src/documents.php      (letterheads, rich-text sanitising)
                    └─► src/header.php / footer.php  (layout, navigation filtered by permission)
```

## Layers

| Layer | Location | Responsibility |
|---|---|---|
| Presentation | `public/` - page scripts, module folders and `assets/` | One page per use-case: handle the request, call helpers, render HTML. Contains no secrets. |
| Application / domain | `src/` | Reusable logic shared by pages: auth, RBAC, CSRF, queries, exports, event rules, mailer, messaging. |
| Configuration | `config/`, `.env` | Everything environment-specific. Loaded once; real environment variables override `.env`. |
| Data | `database/`, MySQL | `coi_nnect.sql`: schema, constraints and sample organization data (no usable logins). |
| Runtime storage | `storage/` | Logs, encrypted backups, chat attachments - **outside** the web root (`public/`). |
| Tooling | `scripts/`, `tests/` | DB setup, static checks, automated tests. |

## Request life-cycle
1. A page `require`s `src/auth.php`, which loads config, installs the error handler + security headers, loads modules in dependency order, starts a hardened session (HttpOnly, SameSite, strict mode, idle time-out) and refreshes `last_activity`.
2. The page calls `require_login()` / `require_permission('x.y')`.
3. POST handlers call `verify_csrf()` first, validate input server-side, use prepared statements, then `log_activity()` and `notify()`.
4. The page includes `src/header.php`, renders its body, and includes `src/footer.php`.

## Module map (`public/`)

| Folder | Purpose |
|---|---|
| `public/` | landing, login, logout, dashboard, profile, password flows, notifications |
| `students/` | directory, add/edit/view, positions, ID cards, CSV import |
| `attendance/` | events, registration, scanning, history/corrections, sheets, reports |
| `finance/` | transactions, receipts, budgets, fees, categories, verification, reports |
| `compliance/` | templates, document generator, generated documents, announcements |
| `audit/` | activity logs, audit reports |
| `messages/` | officer ↔ student chat (JSON API + attachment download) |
| `users/`, `system/` | user administration, roles/RBAC, settings, backup, rollover, corrections |
| `reports/` | report hub linking every report the user may see |

## Conventions
- **One responsibility per `src/` file** (small, focused modules).
- Output is escaped with `e()` at the point of rendering; SQL uses `?` placeholders only (`rows()`, `row()`, `scalar()`).
- Dynamic identifiers (table/column names) are whitelisted (`is_taken()`).
- Permissions are strings such as `finance.manage`; roles map to permission lists in `role_permissions` (editable by the admin), with defaults in `src/permissions.php`.
- Errors never reach the browser in production: they are logged to `storage/logs/app.log` with a short reference id that is shown to the user.

## Design decisions
- **No framework** - keeps the project readable for a course setting and trivially deployable on XAMPP.
- **Dependency-free PDF and SMTP** - `SimplePdf` and `src/mailer.php` avoid external libraries, so the app has no Composer install step.
- **`public/` as the only web-facing folder** - pages and assets live in `public/`; `src/`, `config/`, `database/`, `storage/`, `scripts/`, `tests/` and `docs/` sit next to it, outside the web root, so a mis-configured server cannot serve them. Pages reach the shared code with `require_once __DIR__ . '/../src/auth.php'` (one more `../` for each module folder, e.g. `public/finance/*.php` uses `/../../src/auth.php`).
- **Shared-hosting fallback** - where the document root cannot be changed, the root `.htaccess` forwards every request to `public/` and `public/.htaccess` blocks `.env`, `*.sql`, logs and keys as a second layer. `BASE_URL` is detected from the request, so both setups work without configuration.
