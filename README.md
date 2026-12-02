# COI-Nnect

**Student-organization management system** for the Philippine Christian University – Dasmariñas (PCU-D) Computer Society (ComSoc).
One web app that covers the whole life-cycle of an organization: **members, events & attendance, finance & receipts, compliance documents, announcements, and auditing**, with role-based access for each officer.

**Live site: <https://coi-nnect.site.je/>**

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

## Accounts and access

COI-Nnect has **no demo, default or shared accounts**, and the login page has no pre-filled sign-in.

- An **Administrator** creates every account under *Users → Add user* and chooses its role.
- **Google sign-in** only works for people who already have an account: their Google e-mail must match the e-mail saved on the account (or on the linked student record).
- Forgotten passwords are reset with the account's security question (*Forgot password* on the login page).
- On a **new installation** the first administrator is created from the command line: `php scripts/create_admin.php`.

## Tech stack

PHP 8.0+ (no framework, no Composer packages required) · MySQL / MariaDB via PDO · Bootstrap 5 · Chart.js · vanilla JS.
Bootstrap, Bootstrap Icons, Chart.js and Google Fonts are loaded from a CDN, so the browser needs internet access.

## Repository layout

Only `public/` is meant to be reachable from the web. Application code, configuration, data and tooling sit beside it, outside the web root.

```
coi-nnect/
├── public/        Web root - the only folder the web server should serve
│   ├── index.php, login.php, dashboard.php, ...   Pages (landing, auth, dashboard, profile, notifications)
│   ├── students/ attendance/ finance/ compliance/ audit/ reports/ messages/ users/ system/
│   │                                              One folder per module, one page per use-case
│   └── assets/    css, js, images and uploads/ (events, profile photos, receipts)
├── src/           Application code: auth/bootstrap, helpers, database, security (CSRF), RBAC,
│                  domain logic, exports (CSV/PDF), documents, mailer (SMTP), error handling
├── config/        app.php, database.php, mail.php, google.php - all read from .env
├── database/      coi_nnect.sql (structure + sample data, no usable logins), retire_demo_accounts.sql
├── scripts/       setup_db.php, create_admin.php, migrate.php, install_templates.php, check.php
├── tests/         Zero-dependency test suite (php tests/run.php)
├── storage/       Runtime data: logs, backups, chat attachments (never web-reachable)
├── docs/          Architecture, database, security, testing, walkthrough, evidence
├── .github/       Pull-request template and CI workflow
├── .env.example   Template for the .env file (the real .env is never committed)
├── .htaccess      Forwards requests to public/ and blocks .env, *.sql, logs and keys (Apache)
├── .gitignore
├── composer.json  Metadata and shortcut commands (composer serve / check / test / ci); no packages needed
├── CONTRIBUTING.md
└── README.md
```

**Web root:** point your server's document root at `public/`. Where you cannot change it (XAMPP `htdocs`, shared hosting),
upload the whole project and the root `.htaccess` forwards every request to `public/`, so `src/`, `config/`, `database/`,
`storage/` and `.env` stay unreachable. See [docs/SECURITY.md](docs/SECURITY.md).

More detail: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) · [docs/DATABASE.md](docs/DATABASE.md) · [docs/SECURITY.md](docs/SECURITY.md) · [docs/TESTING.md](docs/TESTING.md) · [docs/DEMO.md](docs/DEMO.md)

## Prerequisites

- PHP **8.0 or newer** with extensions: `pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `dom`, `openssl`
- MariaDB 10.4+ or MySQL 5.7+ (the dump was exported from MariaDB 10.4 / XAMPP; Laragon and Docker also work)
- A browser with internet access (CDN assets)
- Optional: Gmail App Password (e-mail OTP codes) and Google OAuth credentials (Google sign-in)

## Run it locally

```bash
# 1. Get the code
git clone https://github.com/eliiyse/coi-nnect.git && cd coi-nnect

# 2. Configure the environment
cp .env.example .env          # Windows: copy .env.example .env
#    edit .env: at least DB_USER / DB_PASS

# 3. Create the database (structure + sample data)
php scripts/setup_db.php
#    or import database/coi_nnect.sql by hand in phpMyAdmin / the mysql CLI

# 4. Create your administrator (the dump contains no usable login)
php scripts/create_admin.php

# 5. Run (public/ is the web root)
php -S localhost:8000 -t public     # or: composer serve
#    open http://localhost:8000
```

**XAMPP / Apache:** put the whole project folder in `htdocs/coi-nnect` and open `http://localhost/coi-nnect/`
(the root `.htaccess` forwards to `public/`; the base URL is auto-detected, override it with `APP_BASE_URL` in `.env`).
Better still, create a virtual host whose `DocumentRoot` is `coi-nnect/public`. XAMPP includes a PHP command line
in `xampp\php\php.exe` if `php` is not on your PATH.

Passwords must be at least 8 characters and contain letters and numbers.

## Deploying to a web host

The live site runs at <https://coi-nnect.site.je/>. To deploy or redeploy:

1. Upload the whole project into the host's web folder (usually `htdocs`), **including both `.htaccess` files** (the root one
   and `public/.htaccess`). If the host lets you choose the document root, set it to `public/`.
2. Create a `.env` file **on the server** (copy `.env.example`) with that host's `DB_*` values, `APP_ENV=production`
   and `APP_DEBUG=false`. Add the `MAIL_*` and `GOOGLE_*` values if you use those features. `.env` is never stored in Git,
   and the code contains no database credentials, so the site cannot connect until this file exists.
3. Import `database/coi_nnect.sql` with the host's phpMyAdmin, then create the first administrator. Hosts without a
   command line cannot run `create_admin.php`, so make a password hash on your own computer
   (`php -r "echo password_hash('YourPassword1', PASSWORD_DEFAULT);"`) and run this in phpMyAdmin's SQL tab,
   replacing the four values:
   ```sql
   INSERT INTO users (username, password, email, role_id, first_name, last_name, status)
   SELECT 'your-username', 'PASTE-THE-HASH-HERE', 'you@pcu.edu.ph', id, 'First', 'Last', 'Active'
   FROM roles WHERE name = 'admin';
   ```
   Every later account is created from *Users → Add user*.
4. Visit `https://<your-domain>/.env`, `https://<your-domain>/database/coi_nnect.sql` and `https://<your-domain>/src/auth.php` - all three must be refused (403 / 404).

### Upgrading a database that still has the old demo accounts

1. Sign in, open *Users → Add user* and create your own administrator; sign out and sign in with it.
2. Run [`database/retire_demo_accounts.sql`](database/retire_demo_accounts.sql) once in phpMyAdmin. It disables the six old demo
   accounts (only those still using the original demo password) and refuses to run unless another active administrator exists.

### Optional extras

```bash
php scripts/install_templates.php   # (re)install the official ComSoc letter templates
php scripts/migrate.php             # apply pending database/migrations/*.sql, if that folder exists
```

## Running the tests

```bash
php scripts/check.php   # lint, include paths, secret scan, schema consistency
php tests/run.php       # unit/integration tests (in-memory SQLite, no MySQL needed)
# or: composer ci   (runs both)
```

Saved results are in [docs/evidence/](docs/evidence/). See [docs/TESTING.md](docs/TESTING.md) for what is covered and the manual test checklist.

## Configuration reference

All settings live in `.env` (never committed). See [.env.example](.env.example) for every key:
`APP_ENV`, `APP_DEBUG`, `APP_TIMEZONE`, `APP_BASE_URL`, `DB_*`, `MAIL_*`, `BACKUP_OTP_TO`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`.

## Known limitations

- Needs internet for CDN-hosted front-end libraries (Bootstrap, icons, Chart.js, fonts).
- E-mail features (OTP for backups/settings/rollover) stay disabled until `MAIL_*` and `BACKUP_OTP_TO` are set.
- Google sign-in is disabled until Google OAuth credentials are set.
- The automated tests cover business logic, security helpers, exports, mailer and repository integrity; full browser/UI flows are verified with the manual checklist in `docs/TESTING.md` (no Selenium/Playwright suite yet).
- The PDF exporter is table-oriented and uses the built-in Helvetica font (Latin characters only; ₱ prints as "PHP").
- Single-tenant: one organization per installation.
- When the host cannot use `public/` as its document root, protection of `src/`, `config/`, `storage/` and `.env` relies on the root Apache `.htaccess` forwarding rule; on other web servers (Nginx, IIS) set the document root to `public/` or add equivalent rules.
- The CDN assets are not pinned with Subresource Integrity hashes and no full Content-Security-Policy is sent (inline scripts are used by several pages).
- Database CHECK constraints are enforced by MariaDB 10.4+ and MySQL 8.0.16+; older MySQL parses but ignores them.

## Team and contributing

Team members and roles: [docs/TEAM.md](docs/TEAM.md). Branching and pull-request workflow: [CONTRIBUTING.md](CONTRIBUTING.md).

## Troubleshooting

- **Install check** - set `APP_ENV=local` in `.env` and open `/ping.php` (`public/ping.php`) to see missing PHP extensions and the database connection status. It returns 404 in production.
- **Blank page or "Database error" with a reference code** - check `DB_*` in `.env` (on the live host the file must exist on the server), that MySQL is running, and that `database/coi_nnect.sql` was imported. Details are in `storage/logs/app.log`.
- **Wrong links or missing styles under XAMPP** - open `http://localhost/coi-nnect/` and, if needed, set `APP_BASE_URL=/coi-nnect/` in `.env`. Make sure `mod_rewrite` is enabled and `AllowOverride All` is set for `htdocs`, otherwise the root `.htaccess` cannot forward to `public/`.
- **\"404\" or a directory listing at the site root** - the root `.htaccess` was not uploaded or `mod_rewrite` is off; set the document root to `public/` instead.
- **"No COMSOC account is linked to ..." on Google sign-in** - ask an administrator to add your PCU e-mail to your account.
