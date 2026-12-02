# Testing

## Automated (no MySQL needed)

```bash
php scripts/check.php    # 4 static checks
php tests/run.php        # unit / integration tests
php tests/run.php csrf   # run a subset by name
```

`tests/bootstrap.php` loads the real `src/` modules against an in-memory SQLite database (with the MySQL functions the SQL needs), so business logic runs against a real SQL engine without installing MySQL.

| Suite | What is verified |
|---|---|
| `01_helpers` | output escaping (XSS), URL building, money/date/percent formatting, badges, flash messages, pagination |
| `02_security_rbac` | CSRF token, role matrix (admin / student / finance / audit / compliance), separation of duties, per-event officer grants, avatar path traversal |
| `03_database_domain` | prepared statements, SQL-injection payload, table/column whitelist, unique codes, settings, finance totals, audit logging, role-targeted notifications |
| `04_export_documents` | CSV formula-injection guard, native PDF generation (multi-page, empty, special characters), rich-text sanitiser |
| `05_events_env_mail` | event business rules, `.env` loader, SMTP client against a fake SMTP server, header-injection guard, graceful mail failure |
| `06_repository_integrity` | lint, include paths, pages live in `public/`, no committed secrets, schema consistency, FKs, bcrypt hashes, **no demo accounts or credentials**, no duplicate project copies, CSRF on every POST page, auth guard on every private page |
| `07`-`09` | hardening (pagination, ignore rules, install-check page), required remarks on decisions, export toolbar |

CI runs the same commands on every push (`.github/workflows/ci.yml`).
Saved output of an earlier run: [`docs/evidence/test-results.txt`](evidence/test-results.txt) and [`docs/evidence/static-checks.txt`](evidence/static-checks.txt). Re-run both commands and refresh these files before submitting.

## Manual test checklist (browser)

Sign in with accounts created by an administrator (see *Accounts and access* in the README); use one account per role. Tick each item and attach screenshots to `docs/screenshots/`.

| # | Scenario | Expected |
|---|---|---|
| 1 | Log in with a wrong password 3× | Temporary lock-out (2 min, growing on repeats); correct password refused until the timer ends |
| 2 | Log in as an Administrator | Dashboard shows counters and charts |
| 3 | Log out, press browser Back | Redirected to login |
| 4 | Students → Add student with empty required fields | Inline validation errors, nothing saved |
| 5 | Students → search by name, filter by program/year, use pagination | Results narrow; page links keep filters |
| 6 | Students → edit then archive a student | Changes saved; audit log entry created |
| 7 | Events → create event with oversize / non-image file | Rejected with message |
| 8 | Attendance → record attendance for an Ongoing event; try a Completed one | Allowed vs. blocked with reason |
| 9 | Finance → add transaction with receipt PDF, then verify as an Audit Officer | Status changes to Verified; notification created |
| 10 | Finance officer tries to open `public/system/roles.php` | Redirected with "no permission" |
| 11 | Student opens `public/finance/transactions.php` directly | Redirected (access denied) |
| 12 | Any report → Export CSV and Export PDF | Both files download and open |
| 13 | Compliance → generate a document from a template | Document renders; Word/print works |
| 14 | Messages → send a text and an attachment | Delivered; unread badge appears |
| 15 | System → Backup (needs MAIL_* set) | OTP e-mail arrives; encrypted backup downloads |
| 16 | Resize browser to phone width | Sidebar collapses, tables scroll, no overlap |
