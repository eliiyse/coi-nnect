# Security

| Risk | Mitigation | Where |
|---|---|---|
| Shared / default accounts | the project ships **no demo or default accounts** and the login page has no pre-filled sign-in; the first administrator is created with `scripts/create_admin.php`; former demo rows are disabled (`Inactive`, unusable password) | `public/login.php`, `database/`, `scripts/create_admin.php` |
| Weak credentials | `password_hash` / `password_verify` (bcrypt); security answers hashed too; `password_problem()` enforces 8+ characters with letters and numbers | `public/login.php`, `public/users/`, `src/security.php` |
| Brute force | lock-out after 3 failed attempts per user+IP, growing 2 → 60 minutes | `login_attempts` table, `public/login.php` |
| Session attacks | HttpOnly + SameSite cookies, `use_strict_mode`, `session_regenerate_id` on login / password change, 30-minute idle time-out, `Secure` flag on HTTPS | `src/auth.php` |
| SQL injection | PDO prepared statements everywhere (`rows`, `row`, `scalar`), emulation off; identifiers whitelisted | `src/database.php`, `config/database.php` |
| XSS | `e()` (`htmlspecialchars`, ENT_QUOTES) on output; rich text passes `sanitize_rich()` (tag allow-list, handlers and `javascript:` removed) | `src/helpers.php`, `src/documents.php` |
| CSRF | per-session token, `hash_equals`, required on every POST (a test enforces this) | `src/security.php` |
| Broken access control | RBAC engine (`can()`), `require_permission()` on every page, per-event officer grants, separation of duties (finance officers cannot verify) | `src/permissions.php` |
| Unsafe file upload | extension allow-list + real MIME check (`finfo`) + size limit + random file names; uploads dir blocks script execution; chat/backup files are outside the web root and served by PHP after an access check | `public/attendance/events.php`, `public/finance/transactions.php`, `public/profile.php`, `src/messaging.php` |
| Path traversal | `basename()` on stored file names before touching the file system | `src/security.php`, `src/helpers.php` |
| CSV / formula injection | `csv_safe()` prefixes `= + - @` | `src/export.php` |
| Mail header injection | CR/LF stripped from headers; recipient validated | `src/mailer.php` |
| Insecure secrets | all credentials in `.env` (git-ignored); `.env.example` has placeholders; `config/` holds only local-development fallbacks; a test fails the build if a secret pattern appears in source | `config/`, `scripts/check.php` |
| Information leakage | `display_errors` off, errors logged with reference id; security headers (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, CSP `frame-ancestors`, HSTS on HTTPS) | `src/error_handler.php` |
| Exposed internals | web root is `public/`; `src/`, `config/`, `database/`, `storage/`, `tests/`, `scripts/` and `docs/` are outside it. On hosts that cannot change the document root, the root `.htaccess` forwards all requests to `public/` and denies `.env`, `*.sql`, logs and keys | `public/`, `.htaccess`, `public/.htaccess` |
| Data at rest | database backups are AES-encrypted and downloading needs an e-mail OTP | `public/system/backup.php` |

## Reporting / hardening checklist for deployment
1. Copy `.env.example` → `.env`, set `APP_ENV=production`, `APP_DEBUG=false`. On shared hosting create the `.env` file directly on the server; never commit it.
2. Make sure there are **no demo or shared accounts**: create a personal administrator (`php scripts/create_admin.php`, or *Users → Add user*). On a database that still has the old demo accounts, run `database/retire_demo_accounts.sql` once you can sign in with your own administrator.
3. Serve over HTTPS and confirm `https://<your-domain>/.env`, `/database/coi_nnect.sql` and `/src/auth.php` return *403 / 404*. Prefer a document root of `public/`; otherwise keep the root `.htaccess` and check that `mod_rewrite` is enabled.
4. Use a dedicated MySQL user with privileges limited to the application database.
5. If credentials were ever shared or committed, **rotate them** (they stay in git history even after the file is fixed): the Gmail App Password, the Google OAuth client secret, and the hosting database password. Earlier revisions kept a Google client secret in `includes/google_config.php` and database credentials as fallbacks in `config/database.php`.
6. Delete leftovers that are not needed in production: the legacy `includes/` folder and the root or `public/` `install_templates.php` (use `scripts/install_templates.php` from the command line instead).
