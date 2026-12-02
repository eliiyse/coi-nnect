# Walkthrough & verification guide

Live site: <https://coi-nnect.site.je/>

There are **no demo or shared accounts**. Every user is created by an administrator, so a
reviewer is given their own named account for each role they need to see.

## 1. Run it locally (about 5 minutes)
```bash
cp .env.example .env              # set DB_USER / DB_PASS
php scripts/setup_db.php          # creates the database and imports database/coi_nnect.sql
php scripts/create_admin.php      # creates YOUR administrator (asks for a password)
php -S localhost:8000 -t public   # then open http://localhost:8000
```
Sign in with the administrator you just created, open **Users → Add user** and create one
account per role (Compliance, Attendance, Finance, Audit, Student) to follow the walkthrough.

## 2. Suggested 5-minute walkthrough
1. **Login** (Administrator) → dashboard counters and charts.
2. **Students** → search, filter, paginate; add/edit a student; import a CSV master list.
3. **Events & Attendance** → create an event with an image; record attendance; request a correction.
4. **Finance** → add a transaction with a receipt; switch to an Audit Officer → verify it.
5. **Compliance** → generate a letter from a template; print / save as Word.
6. **Reports** → export any report as CSV and PDF.
7. **System → Roles** → show the RBAC matrix; sign in as a Student to show restricted menus.
8. **Audit → Logs** → every action above appears here.

## 3. Evidence in this repository
| Evidence | Location |
|---|---|
| Automated test output | `docs/evidence/test-results.txt` |
| Static check output (lint, secrets, schema) | `docs/evidence/static-checks.txt` |
| Screenshots of each module | `docs/screenshots/` (see checklist there) |
| Live deployment | <https://coi-nnect.site.je/> |

Screenshots are captured from a local run (see `docs/screenshots/README.md` for the shot list and file names).
