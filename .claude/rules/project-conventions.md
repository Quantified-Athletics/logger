# Project Conventions

Architectural principles specific to this Laravel app. These apply to all work, not just specific features.

## Data Integrity

- **Never repurpose a column for something it wasn't designed for.** If you need to store distance, add a `distance` column. Don't stuff it into `reps` and rely on context to interpret it. New features get proper schema.
- **Don't duplicate data across columns.** One source of truth per datum. If you need the same information in a different shape, derive it at read time — don't store it twice. Two copies desync.
- **Migrations are forward-only in production.** Never modify a migration that has been run. Create a new migration to alter the schema. Rollback is for development only.
- **A migration is not "done" until it has RUN.** Authoring a migration and passing its feature test (which uses in-memory SQLite via `RefreshDatabase`) is NOT the same as the migration having run against the real MySQL DB. A committed-but-Pending migration silently leaves the app on pre-migration behavior for the affected rows. (Learned when a re-type migration sat Pending and the app kept dispatching the old exercise-type strategy, producing a cross-app PR mismatch that looked like a code bug.)
- **Migrations run AUTOMATICALLY on deploy.** Forge runs migrations as part of the Logger deploy pipeline, so a merged migration runs against production MySQL at the owner's next deploy (how and when deploys happen: `git-workflow.md`, "Deployment") — you do NOT run `php artisan migrate` by hand. Verification shifts accordingly: after that deploy (not after the merge), confirm `php artisan migrate:status` shows it **Ran** (or trust the deploy log). The risk is no longer "forgot to run it" but "pushed a bad/irreversible migration that auto-runs on prod" — so a migration MUST be safe to auto-apply (additive/nullable, reversible `down()`, no destructive data ops without explicit intent) BEFORE it reaches `main`.
- **A data migration never calls an app class that a later change may delete** (a service, action or model helper). It inlines the logic it needs, so it still runs on a fresh database years later. (Learned in #141, when deleting `ExerciseLogTypeMaterialiser` meant editing two migrations that had already run.)
- **Deleting rows in a data migration: mind SoftDeletes and self-referential FKs.** Two traps, both real:
  - **SoftDeletes:** most core models (`LiftLog`, `LiftSet`, `Exercise`, `PersonalRecord`, …) use `SoftDeletes`, so an Eloquent `->delete()` (including inside services like `PRRecalculationService::recalculateAllPRsForExercise`) only sets `deleted_at` — the row is NOT physically removed. If a migration must eliminate rows (e.g. before dropping an enum value they use), hard-delete via the query builder (`DB::table('...')->where(...)->delete()`), which also bypasses the soft-delete scope. A raw `DB::table()->count()` still sees soft-deleted rows, so asserts built on it will trip over them.
  - **Self-referential FKs:** `personal_records.previous_pr_id` is a self-FK with `ON DELETE NO ACTION`. MySQL checks it row-by-row mid-statement, so a bulk `DELETE ... WHERE pr_type IN (...)` that removes a parent before its child in the same statement fails with a 1451 integrity violation — even when the end state would be consistent. Null out the inbound references first (`UPDATE ... SET previous_pr_id = NULL WHERE previous_pr_id IN (<ids to delete>)`), THEN delete. (SQLite in tests does not enforce this the same way, so the test can pass while MySQL fails — see the "run it" rule above.)
- **Index and constraint names must fit MySQL's 64 characters.** SQLite has no limit, so tests pass while the
  production deploy fails part-way through the migration. Laravel builds a name from the table and every column:
  with a long table name or a multi-column index, pass a short name explicitly.
- **MySQL keeps a constraint's name through a table rename, and names are unique per database.** `lift_logs` was
  once `workouts` and still holds `workouts_user_id_foreign`, so a later `workouts` table can't take the default
  name. A migration that recreates a table passes the names the schema really has. SQLite doesn't see this: run
  the `down()` on MySQL.
- **SQLite doesn't enforce a column's size or type.** A value too big for a small integer column passes the tests
  and fails the write on MySQL. Every path that writes such a column checks the range, sync pushes included.
- **A unique index counts soft-deleted rows.** Before repointing or creating a row under a unique key (such as
  one user alias per user and exercise), look with `withTrashed()` too: a query that sees only live rows passes,
  and the write then fails.
- **A data migration runs today's code at its own place in the order.** A service it calls may only touch tables
  and columns created by an earlier-dated migration: when such a service starts writing a new table, date that
  table's migration before the data migration. A test database is empty when the data migration runs, so the
  suite passes while a deploy with rows fails: test the two in file order, with rows seeded.
- **A change that must keep a materialised value compares against the stored value.** Recomputing the "before"
  from today's rules hides a row that is behind them, and saving that row then changes it. Test with a stale row.
- **MySQL returns a JSON object's keys in its own order.** Eloquent's `array` cast compares maps order and all,
  so compare a stored map without regard to key order before calling it changed. SQLite keeps the order.
- **A form that shows a value as text must give it back unchanged.** Check the stored data for the separators the
  text format uses (standard aliases hold commas), test a save of the page exactly as it was rendered, and never
  write a field whose text came back untouched.

## Architecture

- **Domain folders for isolated features.** New feature modules that don't belong in the existing web UI flow get their own `app/X/` directory (controllers, actions, services, models, middleware, commands). Don't scatter new feature code across `app/Http/Controllers/`, `app/Services/`, etc. unless it's genuinely shared.
- **Existing web UI behavior is sacred.** Changes to shared models (LiftLog, LiftSet, User, Exercise) must not break existing views, controllers, or tests. When to run the full suite: `CLAUDE.md`.
- **Dispatch events, don't inline side effects.** When an action has downstream consequences (PR detection, notifications), dispatch an event. Don't inline the logic in the controller or action. The event system decouples concerns. PR detection piggybacks on `LiftLogCompleted`.
- **Logic belongs where its dependencies live.** Put new behavior in the layer that already owns everything it
  needs (models, services, events, config); never route a decision through an extra parameter or callback just to
  reach a dependency that lives elsewhere. For the Actions pattern that usually means the Action, which gets its
  dependencies through constructor injection, not the controller that calls it.
- **Resolve upstream.** Transform data at the earliest point in the pipeline where it is produced, not by patching
  several downstream consumers.

## Consumer Impact Trace

Before a data shape changes (a model column added or removed, a cast, an API response body, a value moving
between columns as cardio distance moved from `reps` to `distance`, an event payload), trace every consumer and
answer, for each changed structure:

1. **What reads it?** Every model accessor, controller, action, service (such as the `ExerciseType` strategies),
   Blade view, API resource and test that uses the field, and every API client in the other apps.
2. **What interprets it at display time?** Strategies and formatters that decode a column (such as
   `CardioExerciseType` reading `reps` as meters) change in the same milestone.
3. **Which tests assert the old shape?** Name them and how they change.

Why: most fixes after a shape change were a consumer left behind: the producer was right, and a formatter,
serializer or test still assumed the old shape. The riskiest version here is a column-semantics change with
several readers (strategies, web UI, sync API).

## Infrastructure

- **Logger's request path is scarce.** Logger runs on Forge Hobby, sharing the box with the production database. Reporting, dashboard and analytics work must be cheap on the request path: treat server CPU and memory as contended with real users.

## Naming

- **No brand names in code.** Class names, URLs, and route prefixes describe function, not marketing. The product may be renamed at any time. Use descriptive, generic names.
- **Descriptive over clever.** `ExerciseResolverService` not `Resolver`. `StoreSyncLogAction` not `StoreAction`. The name should tell you what it does without reading the code.

## Shared Model Changes

When adding columns to existing tables (`lift_logs`, `lift_sets`, `users`, `exercises`):

1. Make new columns nullable (don't break existing rows)
2. Add to the model's `$fillable` array
3. Add appropriate casts if needed
4. Verify existing functionality still works (tests pass, web UI unaffected)
5. If the column changes how existing data is interpreted (like moving cardio distance from `reps` to `distance`), update all upstream readers in the same PR

## Local Environment & Dev Server

These notes describe the owner's checkout. Who may read or edit its environment files, and how a tq worktree
differs, is in `safe-operations.md`, "Environment files and production data".

- **Local dev loads `.env.local`, not `.env`.** The owner's machine has a complete, self-contained `.env.local` (its own `APP_KEY`, DB config, and `APP_URL=http://dev.quantifiedathletics.com:8000`). When adding or changing a dev-only setting, edit **`.env.local`** — editing `.env` alone will appear to work on the CLI (e.g. `php artisan config:show`, `tinker`) while the running HTTP server, which booted from `.env.local`, ignores it. To be safe, keep the key in both files. (Learned chasing a CORS failure where `.env` had the right value and `tinker` confirmed it, but the server kept using the hardcoded config fallback because `.env.local` lacked the key.)
- **CORS allowed origins live in `CORS_ALLOWED_ORIGINS`** (comma-separated), read by `config/cors.php`. The Athlete app's dev server must be in this list or its sync/telemetry calls get blocked by CORS. When the Athlete dev server runs on a non-default port (e.g. `5500` instead of Vite's `5173`), add that `http://localhost:<port>` origin to `CORS_ALLOWED_ORIGINS` in `.env.local`. Wildcards are not usable here: telemetry is flushed with credentialed requests, so the response must echo a concrete origin.
- **`artisan serve` reads env only at boot.** It does NOT hot-reload `.env`/`.env.local` changes. After editing env, you must restart the server process for it to take effect — a frontend (Vite) reload does nothing for the backend. If multiple `artisan serve` instances race for port 8000, the first to bind wins and the others fail silently, so make sure only one is running.
