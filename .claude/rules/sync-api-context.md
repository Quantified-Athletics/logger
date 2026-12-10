---
paths:
  - "app/Sync/**"
  - "routes/sync.php"
  - "tests/Feature/Sync/**"
  - "tests/Unit/Sync/**"
---

<!--
  WHY THIS FILE EXISTS:
  
  This steering file provides project-specific context for an LLM implementing
  the Sync API feature. It loads only
  when touching sync files, because it's only relevant when working on the sync API.
  
  It is also intended to be read by a separate LLM (e.g., Gemini, Claude in another
  tool) that operates inside this Laravel project without awareness of the broader
  product ecosystem. This file gives that LLM enough context to implement correctly
  without needing access to sibling projects.
-->

# Sync API — Project Context

## What this app is

A fitness logging web application used by ~15 athletes and 2 coaches at a single gym. Athletes log exercises (sets, reps, weight), track personal records (PRs), follow each other, and celebrate PRs via a social feed. Coaches manage exercises and review athlete progress.

The app has a server-rendered Blade front-end (Alpine.js + Tailwind) and uses session-based auth (Laravel Breeze). There is no existing API — `routes/api.php` is empty.

## The Sync API

An external front-end application (a React app, not part of this codebase) needs to durably store and retrieve workout logs, personalization data, and preferences via a REST API.

Operations and monitoring are documented in `docs/sync/sync-api-operations-and-monitoring.md`.

### The library pull's gym part

`GET /api/sync/library?since=<version>&gym=<gym>` (public, `device-id`, `throttle:library`) answers the standard library as without `gym`, then one more key, `"gym": {"id", "full", "records", "removed"}` (#94). `records` holds the gym's own record (`GymExerciseRecordService::feedRecord()`: sparse on a standard id, whole on a gym-only one) for every gym exercise changed after `since`, by id; `removed` the ids it removed after `since`. When the standard part is full, so is the gym part: every live gym record, nothing removed. The records aren't layered: Athlete layers them over its standard records itself. One `version` covers both parts, and the ETag hashes the gym too. An unknown gym is a 404. Without `gym` the body is the standard pull alone. Only Athlete reads the gym part; never serve anything from the Prism changes feed through it.

### The library mark

Change ids are the library version, and a database restored from a backup reuses them, so a version alone can name two
histories. Every pull answers `mark` (`ExerciseLibraryChange::state()`: the latest change's id and UTC time, `"0"` with
no history), and the Prism changes feed sends it as `libraryMark` beside `libraryVersion`. A client keeps the mark with
the version and sends it back as `&mark=`; when it isn't the history's mark at `since` (`markAt()`), the answer is full.
No `mark` is the old behaviour. The pull's ETag hashes the history's mark and the client's, never the version alone.

## Key architectural rules

1. **All sync code lives in `app/Sync/`** — controllers, actions, services, models, middleware, commands. Do not scatter sync-related files into `app/Http/Controllers/`, `app/Services/`, etc.
2. **Do not modify existing web UI behavior.** The web UI (Blade views, existing controllers, existing routes) must continue to work unchanged. Sync code is additive only.
3. **Routes live in `routes/sync.php`**, registered separately in the RouteServiceProvider. Not in `routes/api.php` or `routes/web.php`.
4. **Sanctum is used for API auth only.** The web UI continues to use session auth. Adding `HasApiTokens` to the User model is the only change to existing auth.
5. **No new composer dependencies without approval** (exception: `laravel/sanctum` is pre-approved for this feature).
6. **A header a browser client sends or reads goes in `config/cors.php`.** The web apps call the sync API from
   other origins: a new request header (such as `If-None-Match`) belongs in `allowed_headers`, and a response
   header the script reads (such as `ETag`) in `exposed_headers`. A feature test passes without either.
7. **A sync write that accepts empty input must refuse an unreadable body.** Laravel parses broken or non-JSON
   content as no input, so a Form Request that defaults missing lists to `[]` answers `200` and the client
   believes its data was saved. Check the raw body, and test it with a truncated one.

## Data model awareness

### Existing tables you'll interact with

- `users` — name, email, password, weight_unit. Add `HasApiTokens` trait.
- `exercises` — name, canonical_name, log_type (Athlete's log types; `config/log_types.php` gives each one its strategy), user_id, gym_id (a row has one owner or none; neither = standard, asked for only through `Exercise::standard()`, never a raw `whereNull('user_id')`). `owner_key` (generated) with `canonical_name` is unique. Has aliases via `exercise_aliases`. A gym's row is Prism's exercise for that gym (`canonical_name` = Prism's exercise id): on a standard id it holds only what differs from the standard record, null meaning "the standard value" (`GymRecordDiff`, `GymExerciseRecordService`). `prism_exercise_overlay` is no longer read or written. A Prism removal soft-deletes the gym's row and its aliases, except a row with lift logs (soft-deleted logs included), which `UpsertPrismExercisesAction` retires instead, as `Exercise::canBeDeletedBy` never deletes it (#97): `retired_at` is set, the row and its aliases stay live for its logs, the feed (`feedRecord` null) sends it as removed, and a new save from the gym clears `retired_at`; the rest of the push still applies. Nothing else brings a retired row back or rewrites it: the admin edit refuses it and the overlay import skips it. So code that wants what a gym row holds asks `storedRecord()`, never `feedRecord() ?? []`, and a query that maps rows through `feedRecord()` filters `retired_at` out. A synced log can land on a gym-only row (a gym row whose `canonical_name` no standard row holds; #80), and it is never written to by that log. Every log, on a gym row too, is shown, validated, PR-detected and recalculated by its exercise's resolved `log_type` (#96); a log's own `lift_logs.log_type` is a record of what was entered and decides nothing. A log's sets need not fit its exercise's type (a hold synced onto a lift, a rest), so code that reads sets must cope with any field missing: `BaseExerciseType::formatMobileSummaryDisplay` shows a set that lacks its type's effort, or whose band doesn't match its type, by the fields it has. Log Now and the logs page build from the latest log, so test a mismatched log as the latest one, with enough reps to reach the progression suggestions' thresholds. `availableToUser` returns gym rows to an admin (for the admin exercise list) and to an athlete only those they have logs on, so whatever picks, matches or creates by name adds `notGymOwned()`; reads of existing logs (logs page, history, editing a log on its current exercise) let gym rows through. A new web log ("Log Now": `LiftLogController::create`, `LiftLogService`'s create mode, `CreateLiftLogAction`) can go on a gym row only when `availableToUser` returns it, and is shown, validated and saved by the row's resolved log type, as on any other row. Feed reads ask `shownInFeed()`, never `show_in_feed` alone: a gym row can't turn the flag on. Every row's `log_type` is worked out when it is read (`Exercise::logType()`, `ExerciseLogTypes`, #141), a gym row's on its layered record, always as the log type rules' answer: there is no override (#132) and no stored copy, so nothing writes it. A lift log never decides or changes any exercise's log type, whoever owns it (#96): a row's log type is the rules' answer whatever its logs hold, and a synced log on the athlete's own exercise updates its name, never its `log_type`. An edit that changes a row's log type has its PRs rebuilt by the scheduled `prs:follow-exercises` (every five minutes): the rows changed since its last run and the gym rows on a changed standard row, or every PR when `log_type_rules.json` changed (#141). Every completed log rebuilds that athlete's PRs on its exercise (`recalculateAllPRsForExercise`). Both PR rebuild paths, the per-exercise one and the batch one, write through `PrReconciler` (#111): a PR that still holds keeps its row and id, so its high-fives, comments and read marks stay attached, and one no longer computed is soft-deleted, never hard-deleted; a writer that saves many rows does it inside one transaction. A PR's key (`PrNaturalKey`) is `user|exercise|lift_log|pr_type|pr_slot` for every type (#120), and a unique index on the generated column `personal_records.pr_natural_key` refuses a second live PR with the same key; trashed rows and rows without a slot are out of it. A synced log has its sets checked against the strategy of the `log_type` it was sent with, on every row (`LogTypeTable::strategyOrFallbackFor`), never against its exercise's (#96).
- `lift_logs` — exercise_id, user_id, logged_at, comments, is_pr, pr_count. Soft deletes.
- `lift_sets` — lift_log_id, weight, unit, reps, time, band_color, notes. Soft deletes.
- `personal_records` — user_id, exercise_id, lift_log_id, pr_type, value, previous_pr_id.

### The cardio hack (being fixed in this feature)

Currently, cardio exercises store distance in the `reps` column (e.g., 500m = `reps: 500`) and force `weight: 0`. The `CardioExerciseType` strategy interprets `reps` as meters at display time.

This feature adds a proper `distance` column to `lift_sets` and migrates existing cardio data out of `reps`. After migration, `CardioExerciseType` reads from `distance` instead of `reps`.

### ExerciseType strategy pattern

Each strategy (regular, bodyweight, banded_resistance, banded_assistance, cardio, static_hold, timed_output, load_output) has a class in `app/Services/ExerciseTypes/`, picked from the exercise's `log_type`. There is no `exercise_type` column on `exercises`. These strategies handle:
- Validation rules for the web UI logging form
- Data processing (normalize input for storage)
- Display formatting
- PR detection metrics
- Chart generation

The sync API does NOT reuse these strategies for validation — it has its own `SetFieldMapper` service. But the strategies are affected by the cardio migration (they need to read `distance` instead of `reps`).

### PR detection

PR detection runs automatically when a `LiftLogCompleted` event is dispatched. The sync API should dispatch this event after storing a log. PR detection is not the sync API's responsibility — it piggybacks on the existing event system.

## Conventions specific to this project

- **Actions pattern:** Business logic lives in Action classes (see `app/Actions/LiftLogs/CreateLiftLogAction.php` for the pattern). Actions are injected via constructor, have a single `execute()` method.
- **Exercise matching:** The sync API resolves exercises with a deterministic `ExerciseResolverService`, ids before names, each gym step matching only when exactly one gym's live gym-only row qualifies (a retired row still counts as held by id, matches by id only for an athlete with lift logs on it, and never by name; #97): standard by canonical_name/former id → the athlete's own by canonical_name → gym-only by canonical_name → standard by name/alias → gym-only by name/gym alias → the athlete's own by name → auto-create.
- **Soft deletes everywhere:** LiftLog, LiftSet, Exercise, ExerciseAlias all use SoftDeletes. Always scope queries to exclude trashed records.
- **Activity logging:** Models use Spatie ActivityLog trait. New models in `app/Sync/` do not need this (they're simple data stores).
- **Unit handling:** `lift_sets.unit` stores the weight unit per set (lbs or kg). The user's preference is on `users.weight_unit`. Both can change independently — a user might switch mid-session.

## Testing conventions

- PHPUnit only (no Pest). Use `php artisan make:test --phpunit`.
- Test commands, and when to run the full suite: `CLAUDE.md`.
- Use model factories for test data.
- Tests for sync code go in `tests/Unit/Sync/` and `tests/Feature/Sync/`.
