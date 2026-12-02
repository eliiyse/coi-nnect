# Contributing

## Branching workflow
- `main` is always runnable. Never commit directly to it once the team is working in parallel.
- Create a short-lived branch per task: `feature/<topic>`, `fix/<topic>`, `docs/<topic>`.
- Open a **pull request** into `main`; at least one teammate reviews it. Use the PR template.
- Squash or rebase so history stays readable.

## Commit messages
Use the imperative mood and a type prefix: `feat:`, `fix:`, `docs:`, `test:`, `refactor:`, `chore:`.
Example: `feat(finance): block duplicate receipt numbers`.

## Where things go
- Pages and front-end assets: `public/` (one folder per module). Nothing secret or reusable lives here.
- Reusable PHP code: `src/`. Settings: `config/` (values come from `.env`). Schema and sample data: `database/`.
- Runtime files (logs, backups, chat attachments): `storage/`, never inside `public/`.
- A new page needs `require_once __DIR__ . '/../src/auth.php';` (add one `../` per extra folder level) and an auth guard.

## Before you push
```bash
php scripts/check.php && php tests/run.php   # or: composer ci
```
Both must pass. Never commit `.env`, uploaded files, backups or logs (they are git-ignored), and never commit real credentials, demo accounts or default passwords - not even as fallback values in `config/`.

## Team contribution record
Every member commits under their own name/e-mail (`git config user.name` / `user.email`).
Roles and responsibilities are listed in [docs/TEAM.md](docs/TEAM.md); `git shortlog -sn` shows the contribution split.
