# Safe Operations

## Environment files and production data

There are two kinds of checkout, and they get different rules.

- **The owner's checkout** (on the owner's machine, and the server's `~/squirby.ai`): its `.env`, `.env.local` and
  `.env.backup` hold production credentials and secrets. Never read them, print them or edit them. Its `*.sql`
  files in the project root are production database backups: never read, modify, delete or reference their
  contents. Never run `pull_mysql_db.sh` or `pull_storage.sh`. When a dev-only setting must change (see
  `project-conventions.md`, "Local Environment & Dev Server"), name the key and value for the owner to add.
- **A tq worktree** has its own `.env`, made from `.env.example`. It holds no production values, and tests need
  nothing more in it, so leave it as it is. It has no `.env.local`, `.env.backup` or SQL dumps.

## Files you must NEVER edit

1. The environment files and SQL dumps above.
2. **`vendor/`** — managed by Composer. Never edit files in this directory.
3. **`node_modules/`** — managed by npm. Never edit files in this directory.
4. **`storage/logs/`** — read for debugging only. Never write to or delete log files manually (use artisan commands).
5. **`composer.lock`** — only modified by `composer install` or `composer update`. Never edit manually.

## Files you should not edit without explicit approval

1. **`composer.json`** — adding dependencies changes the project's supply chain. Ask first.
2. **`bootstrap/app.php`** — core application bootstrapping. Changes here affect everything.
3. **`config/*.php`** — shared configuration. Small additions (like a new log channel) are fine; structural changes need approval.
4. **Existing migrations** — never modify one that has already run (`project-conventions.md`, "Data Integrity").
5. **Existing tests** — do not delete or significantly alter existing tests without approval. Add new tests freely.

## Commands you must NEVER run

- **`vendor/bin/pint`** — never run Pint (the code formatter) in any form. No `pint`, `pint --dirty`, `pint --test`, or any variation.

## Command safety

- **Always use `--no-interaction`** when running artisan commands to prevent hanging on prompts.
- **Never run destructive database commands** (`migrate:fresh`, `migrate:reset`, `db:wipe`) without explicit approval. Use `migrate` (forward-only) instead.

## Artisan safety

- `php artisan migrate` — safe (runs pending migrations forward)
- `php artisan migrate:fresh` — DANGEROUS (drops all tables). Never run without approval.
- `php artisan migrate:rollback` — ask first (reverts the last batch)
- `php artisan db:seed` — ask first (may duplicate data)
- `php artisan tinker` — safe for read queries, ask before writes
