# Security

| Risk | Mitigation | Where |
|---|---|---|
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
| Insecure secrets | all credentials in `.env` (git-ignored); `.env.example` has placeholders; a test fails the build if a secret pattern appears in source | `config/`, `scripts/check.php` |
| Information leakage | `display_errors` off, errors logged with reference id; security headers (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, CSP `frame-ancestors`, HSTS on HTTPS) | `src/error_handler.php` |
| Exposed internals | web root is `public/`; `.htaccess` denies `src/`, `config/`, `database/`, `storage/`, `tests/`, `scripts/`, `docs/` if the project root is exposed | `.htaccess` files |
| Data at rest | database backups are AES-encrypted and downloading needs an e-mail OTP | `public/system/backup.php` |

## Reporting / hardening checklist for deployment
1. Copy `.env.example` → `.env`, set `APP_ENV=production`, `APP_DEBUG=false`.
2. Change all demo passwords (or do not load `seed.sql`).
3. Serve over HTTPS; point the web server at `public/` only.
4. Use a dedicated MySQL user with privileges limited to the `coi_nnect` database.
5. If credentials were ever shared or committed, **rotate them** (Gmail App Password, Google client secret). A Google OAuth client secret was committed in an earlier revision of `includes/google_config.php`; it is removed from the tree but still exists in git history, so revoke it in Google Cloud Console and create a new one.
