# Demo & verification guide (no live hosting needed)

## 1. Run locally (≈ 3 minutes)
```bash
cp .env.example .env            # set DB_USER / DB_PASS
php scripts/setup_db.php --seed
php -S localhost:8000 -t public
```
Open <http://localhost:8000> and sign in with `admin` / `Demo@12345`.

## 2. Suggested 5-minute walkthrough
1. **Login** (`admin`) → dashboard counters and charts.
2. **Students** → search, filter, paginate; add/edit a student; import a CSV master list.
3. **Events & Attendance** → create an event with an image; record attendance; request a correction.
4. **Finance** → add a transaction with a receipt; switch to `audit` → verify it.
5. **Compliance** → generate a letter from a template; print / save as Word.
6. **Reports** → export any report as CSV and PDF.
7. **System → Roles** → show the RBAC matrix; log in as `student` to show restricted menus.
8. **Audit → Logs** → every action above appears here.

## 3. Evidence in this repository
| Evidence | Location |
|---|---|
| Automated test output | `docs/evidence/test-results.txt` |
| Static check output (lint, secrets, schema) | `docs/evidence/static-checks.txt` |
| Screenshots of each module | `docs/screenshots/` (see checklist there) |
| Demo video link | add to the README once recorded |

Screenshots are captured from a local run (see `docs/screenshots/README.md` for the shot list and file names).
