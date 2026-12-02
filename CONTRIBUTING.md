# Contributing

## Branching workflow
- `main` is always runnable. Never commit directly to it once the team is working in parallel.
- Create a short-lived branch per task: `feature/<topic>`, `fix/<topic>`, `docs/<topic>`.
- Open a **pull request** into `main`; at least one teammate reviews it. Use the PR template.
- Squash or rebase so history stays readable.

## Commit messages
Use the imperative mood and a type prefix: `feat:`, `fix:`, `docs:`, `test:`, `refactor:`, `chore:`.
Example: `feat(finance): block duplicate receipt numbers`.

## Before you push
```bash
php scripts/check.php && php tests/run.php
```
Both must pass. Never commit `.env`, uploaded files, backups or logs (they are git-ignored).

## Team contribution record
Every member commits under their own name/e-mail (`git config user.name` / `user.email`).
Roles and responsibilities are listed in [docs/TEAM.md](docs/TEAM.md); `git shortlog -sn` shows the contribution split.
