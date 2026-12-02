# COI-Nnect

**Student-organization management system** for the Philippine Christian University – Dasmariñas (PCU-D) Computer Society (ComSoc).
One web app that covers the whole life-cycle of an organization: **members, events & attendance, finance & receipts, compliance documents, announcements, and auditing**, with role-based access for each officer.

> Course project - Philippine Christian University, Sampaloc I, Dasmariñas, Cavite.

## Features

| Area | What it does |
|---|---|
| **Authentication** | bcrypt passwords (8+ characters with letters and numbers), session login/logout, brute-force lockout, idle time-out, security-question password reset, optional Google sign-in |
| **Dashboard** | role-aware status counters and Chart.js charts (attendance, finance, events) |
| **Students** | full CRUD, CSV master-list import, ID cards, officer positions, search / filter / pagination |
| **Events & attendance** | event CRUD with images, registration, ID-scan or manual attendance, per-event officer access, correction requests with approval |
| **Finance** | transactions, receipts (file upload), budgets, organization fees, verification workflow, public transparency page |
| **Compliance** | letter templates with versions, document generator (print / Word), announcements |
| **Audit** | immutable activity log, audit reports, verification trail |
| **Reports** | every report exports to **CSV and native PDF** (no library needed) |
| **Notifications & chat** | in-app notifications and officer-student messaging with attachments |
| **System** | editable RBAC matrix, settings, encrypted backups with e-mail OTP, academic-year rollover |

Roles: `admin`, `compliance_officer`, `attendance_officer`, `finance_officer`, `audit_officer`, `student`.

## Tech stack

PHP 8.0+ (no framework, no Composer packages required) · MySQL / MariaDB via PDO · Bootstrap 5 · Chart.js · vanilla JS.
Bootstrap, Bootstrap Icons, Chart.js and Google Fonts are loaded from a CDN, so the browser needs internet access.

## Repository layout

```
public/      Web root: pages (one folder per module) and assets/ (css, js, images, uploads)
src/         Application code: auth/bootstrap, helpers, database, security (CSRF), RBAC,
             domain logic, exports (CSV/PDF), documents, mailer (SMTP), error handling
config/      app.php, database.php, mail.php, google.php - all read from .env
database/    schema.sql (tables, keys, FKs), seed.sql (demo data), migrations/ (incremental SQL)
scripts/     setup_db.php, migrate.php, install_templates.php, check.php (static checks)
tests/       Zero-dependency test suite (php tests/run.php)
storage/     Runtime data outside the web root: logs, backups, chat attachments
docs/        Architecture, database, security, testing, demo guide, evidence
```

More detail: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) · [docs/DATABASE.md](docs/DATABASE.md) · [docs/SECURITY.md](docs/SECURITY.md) · [docs/TESTING.md](docs/TESTING.md) · [docs/DEMO.md](docs/DEMO.md)

## Prerequisites

- PHP **8.0 or newer** with extensions: `pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `dom`, `openssl`
- MariaDB 10.4+ or MySQL 5.7+ (the schema was exported from MariaDB 10.4 / XAMPP; Laragon and Docker also work)
- A browser with internet access (CDN assets)
- Optional: Gmail App Password (e-mail OTP codes) and Google OAuth credentials (Google sign-in)

## Setup

```bash
# 1. Get the code
git clone <your-repo-url> coi-nnect && cd coi-nnect

# 2. Configure the environment
cp .env.example .env          # Windows: copy .env.example .env
#    edit .env: at least DB_USER / DB_PASS

# 3. Create the database (schema + demo data)
php scripts/setup_db.php --seed
#    or import by hand:  database/schema.sql, then database/seed.sql (phpMyAdmin / mysql CLI)

# 4. Run
php -S localhost:8000 -t public
#    open http://localhost:8000
```

**XAMPP / Apache:** put the folder in `htdocs/coi-nnect` and open `http://localhost/coi-nnect/public/`
(the base URL is auto-detected; override with `APP_BASE_URL` in `.env`). Only `public/` is meant to be web-reachable; `.htaccess` files deny the other folders.

### Demo accounts (from `database/seed.sql`)

| Username | Role | Password |
|---|---|---|
| `admin` | Administrator | `Demo@12345` |
| `compliance` | Compliance Officer | `Demo@12345` |
| `attendance` | Attendance Officer | `Demo@12345` |
| `finance` | Finance Officer | `Demo@12345` |
| `audit` | Audit Officer | `Demo@12345` |
| `student` | Student | `Demo@12345` |

The login page shows one-click **Demo accounts** buttons that fill in these credentials. Hide them in production with `SHOW_DEMO_LOGINS=false` in `.env`.
Security-question answer for every demo account: `pcu`. **Change these passwords before any real deployment.**

New passwords must be at least 8 characters and contain letters and numbers.

### Resetting an existing database

If you imported an older `seed.sql`, rebuild it so the demo accounts and the demo buttons match:

```bash
php scripts/setup_db.php --fresh --seed
```

With XAMPP and no CLI, drop the `coi_nnect` database in phpMyAdmin, then import `database/schema.sql` followed by `database/seed.sql`.

### Optional extras

```bash
php scripts/install_templates.php   # (re)install the official ComSoc letter templates
php scripts/migrate.php             # apply pending database/migrations/*.sql (also run by setup_db.php)
```

## Running the tests

```bash
php scripts/check.php   # lint, include paths, secret scan, schema/seed consistency
php tests/run.php       # 70 unit/integration tests (uses in-memory SQLite, no MySQL needed)
# or: composer ci
```

Latest results are stored in [docs/evidence/](docs/evidence/). See [docs/TESTING.md](docs/TESTING.md) for what is covered and the manual test checklist.

## Configuration reference

All settings live in `.env` (never committed). See [.env.example](.env.example) for every key:
`APP_ENV`, `APP_DEBUG`, `APP_TIMEZONE`, `APP_BASE_URL`, `SHOW_DEMO_LOGINS`, `DB_*`, `MAIL_*`, `BACKUP_OTP_TO`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`.

## Known limitations

- Needs internet for CDN-hosted front-end libraries (Bootstrap, icons, Chart.js, fonts).
- E-mail features (OTP for backups/settings/rollover) stay disabled until `MAIL_*` and `BACKUP_OTP_TO` are set.
- Google sign-in is disabled until Google OAuth credentials are set.
- The automated tests cover business logic, security helpers, exports, mailer and repository integrity; full browser/UI flows are verified with the manual checklist in `docs/TESTING.md` (no Selenium/Playwright suite yet).
- The PDF exporter is table-oriented and uses the built-in Helvetica font (Latin characters only; ₱ prints as "PHP").
- Single-tenant: one organization per installation.
- The CDN assets are not pinned with Subresource Integrity hashes and no full Content-Security-Policy is sent (inline scripts are used by several pages).
- Database CHECK constraints are enforced by MariaDB 10.4+ and MySQL 8.0.16+; older MySQL parses but ignores them.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the branching and pull-request workflow.

## Troubleshooting

- **Install check** - set `APP_ENV=local` in `.env` and open `/ping.php` to see missing PHP extensions and the database connection status. It returns 404 in production.
- **"Forbidden" on `http://localhost/coi-nnect/`** - open `http://localhost/coi-nnect/public/` (add your port, e.g. `localhost:8080`). The root also forwards there via `index.php`.
- **Database error page with a reference code** - check `DB_*` in `.env`, that MySQL is started, and that you ran `php scripts/setup_db.php --seed` (details in `storage/logs/app.log`).
