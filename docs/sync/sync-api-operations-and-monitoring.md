# Sync API Operations & Monitoring Guide

This document outlines the operations, observability, performance monitoring, and administrative actions for the Squirby Sync API.

## Observability & Request Logging

Every request sent to the `/api/sync/*` endpoints is logged prior to any processing. This serves as a safety net to ensure that client data is durably captured on the server, even if downstream application logic encounters an error.

### Log File Location
Logs are written to daily rotating files located at:
```
storage/logs/sync/requests-YYYY-MM-DD.log
```

### Log Format
Each line in the log file is a single JSON object containing the following structure:
```json
{
  "ts": "2026-06-15T03:00:00-07:00",
  "ip": "127.0.0.1",
  "method": "POST",
  "path": "api/sync/logs",
  "status": 200,
  "duration_ms": 45,
  "query": {}
}
```

### Finding Failed Requests
Since the request logging captures the response status code, failed requests can be identified by filtering for non-200 statuses:
```bash
grep -v '"status":200' storage/logs/sync/requests-$(date +%Y-%m-%d).log
```

Additional methods:
1. Auditing the main application logs (`storage/logs/laravel.log`) for exceptions referencing `/api/sync/*` routes.
2. Checking client-side logs for HTTP status codes >= 400.
3. Re-submitting logged requests through the replay command (e.g. via dry-run) to inspect response status codes.

---

## Performance Monitoring

Response time is logged on every sync request via the `duration_ms` field.

### Quick Commands

**Slowest requests today:**
```bash
grep '"duration_ms"' storage/logs/sync/requests-$(date +%Y-%m-%d).log | sort -t: -k2 -n | tail -10
```

**Average response time for the changes endpoint:**
```bash
grep "changes" storage/logs/sync/requests-*.log | grep -oP '"duration_ms":\K[0-9]+' | awk '{s+=$1; n++} END {print s/n "ms avg over " n " requests"}'
```

**Requests exceeding 500ms:**
```bash
grep '"duration_ms"' storage/logs/sync/requests-*.log | awk -F'"duration_ms":' '{split($2,a,","); if(a[1]+0 > 500) print}'
```

### Thresholds

| Endpoint | Expected | Investigate | Critical |
|----------|----------|-------------|----------|
| `POST /logs` | <50ms | >200ms | >500ms |
| `GET /changes` | <100ms | >500ms | >1000ms |
| `GET /restore` | <200ms | >1000ms | >3000ms |
| `POST /blueprint` | <50ms | >200ms | >500ms |

### When to Optimize

The `GET /changes` endpoint fetches all logs for a user without pagination. At current scale (<500 logs per user) this is fine. When any of the following occur, reintroduce the `since` timestamp cursor:
- Any single `/changes` request exceeds 500ms consistently
- A user exceeds 1000 logs in the database
- The response payload exceeds 500KB

---

## Replaying Requests

If a request failed or needs to be audited, it can be replayed using the `sync:replay-failed` Artisan command. This command parses the sync requests log, filters according to criteria, and dispatches them through the application's HTTP kernel without making real network requests.

### Usage
```bash
php artisan sync:replay-failed [options]
```

### Options
- `--days=N`: Scan logs from the last `N` days (default: `1`).
- `--endpoint=substring`: Filter requests matching the path (e.g., `--endpoint=logs`).
- `--user=identifier`: Filter requests by User ID or username.
- `--dry-run`: Preview matching requests without executing them.

### Examples
To preview all requests from today:
```bash
php artisan sync:replay-failed --dry-run
```

To replay requests from the last 3 days for a specific user:
```bash
php artisan sync:replay-failed --days=3 --user=john_doe
```

---

## Purging Old Logs

To prevent log files from consuming excessive disk space, a purging command is provided to clean up logs older than a specified age.

### Usage
```bash
php artisan sync:purge-logs [options]
```

### Options
- `--days=N`: Delete sync log files older than `N` days (default: `30`).

### Example
To purge logs older than 14 days:
```bash
php artisan sync:purge-logs --days=14
```

---

## Exercise Auto-Creation

When a client submits a completion log, the API's **Exercise Resolver** will resolve it to a global exercise. If the exercise does not exist, a new global exercise is automatically created.

### Optional canonical_name Field
Clients can send an optional `canonical_name` field (e.g. direct client slug) alongside the required `exercise_name` field in `POST /api/sync/logs`. When provided, this slug is used directly for the canonical name lookup.

### Matching Priority
1. Exact match on `exercises.canonical_name` (using `canonical_name` if provided, otherwise falling back to `Str::snake(exercise_name)`).
2. Case-insensitive match on `exercises.title` (using `exercise_name`).
3. Case-insensitive match on global `exercise_aliases.alias_name` (using `exercise_name`, restricted to global aliases with `user_id = NULL`).
4. Auto-creation (using `canonical_name` for the canonical name and `exercise_name` for the title).

### Identification
Auto-created exercises are created as global exercises:
- `user_id = NULL`
- `show_in_feed = true`
- They have a `created_at` timestamp corresponding to a sync request.

### Merging Duplicates
If a user syncs an exercise with a typo or slight variation, it may result in a duplicate exercise. Administrators can resolve this by using the admin exercise merge feature to merge the auto-created exercise into the canonical global exercise.

When a merge is performed, the system automatically creates a global alias (`user_id = NULL`) on the target exercise with the source exercise's `canonical_name` (unless it is redundant with the title or already exists). This prevents future duplicate creation from the same client slug.

**Workflow**:
1. **Duplicate Auto-Created**: Client sends a sync request with `canonical_name` = `'benchpress'` and `exercise_name` = `'Benchpress'`, creating a duplicate exercise.
2. **Admin Merge**: An administrator merges `'Benchpress'` into the canonical global exercise `'Barbell Bench Press'`.
3. **Alias Created**: A global alias with `alias_name` = `'benchpress'` is automatically created on `'Barbell Bench Press'`.
4. **Future Resolution**: Future sync requests with `canonical_name` = `'benchpress'` resolve directly to `'Barbell Bench Press'` without creating duplicates.

---

## Exercise Library Read Token

`GET /api/sync/library` is public (#64): it needs no token, so Athlete pulls the standard library
signed out, on first launch. It is throttled by `throttle:library` (`rate_limits.library`), keyed on
`X-Device-Id`, falling back to the IP. It answers an `ETag` derived from `since` and the current library
version, and a matching `If-None-Match` gets `304` with no body. A token on the request is ignored, so
a full-access token and the read token get the same answer as no token.

The read token is a token whose only ability is `exercise-library:read`
(`ExerciseLibraryPullService::READ_ABILITY`). Relay still sends it as `Authorization: Bearer <token>`,
but the library route no longer needs it. It gets 403 on every route that checks a token,
`POST /api/sync/library/ops` included; that route still needs a full-access token from an editor.

Mint one for an existing user; the token is printed once, so store it straight away:

```bash
php artisan exercise-library:read-token relay@example.com
```

An unknown email fails with "No user has that email." and mints nothing. To revoke the token, delete
its row (`name` = `exercise-library-read`) from `personal_access_tokens`.

## Capabilities

The `capabilities` object tells a client what the signed-in user may do. It is only used to decide what
the client shows; the server still decides what the user may do. `App\Sync\SignedInUser` builds it, and
each of these carries the same object:

- the body of every sign-in (password login, register, Apple), as `capabilities`;
- the query of the Google sign-in redirect, as `capabilities` in JSON;
- `GET /api/sync/me`, as `capabilities`;
- the `X-Capabilities` header (JSON) on every authenticated sync answer.

```json
{ "library_editor": false, "admin": false, "prism": "editor", "gym": "flagship" }
```

| Key | Meaning |
|---|---|
| `library_editor` | An `Admin` on the `exercise_library.editors` list (#138) |
| `admin` | The user has `Admin` |
| `prism` | `"editor"` with `Programmer` (it wins over `Coach`), `"viewer"` with `Coach`, else `null` (#150) |
| `gym` | The user's `gym_id`, else `null`. An `Admin` with no gym may open any gym (#150) |

Clients ignore keys they don't know, so new keys may be added. Existing keys are never renamed or moved.
A staff-domain user without `Programmer` or `Coach` becomes a `Coach` of that gym when they sign in with
Google or Apple, and the answer to that sign-in already shows it. A password login or registration never
grants a role, because it doesn't prove the address (#152).

### Prism access (#150)

Every `/api/sync/prism/{gym}/…` route carries `App\Sync\Middleware\EnsurePrismAccess` on its route group in
`routes/sync.php`, given the level it needs, and decides from the same `prism` and `gym` values:

| Routes | Needs |
|---|---|
| `GET /prism/{gym}/changes`, `POST /prism/{gym}/programs/{program_uuid}/comments` | `viewer` (an editor passes) |
| every other `POST /prism/{gym}/…` | `editor` |

`{gym}` must also be the user's `gym`, unless the user is an `Admin`. A refusal is `403 {"status":"forbidden"}`,
before the controller runs, so nothing is written; it still carries `X-Capabilities`. An unknown gym is a `404`
only for a user who may open any gym; anyone else gets the `403`. No controller checks Prism roles, and a test
(`PrismAccessEnforcementTest`) fails if a `/prism/` route lacks the middleware.

## Rate Limiting

The API is protected by a two-tier rate limiter to prevent clients or network retry loops from overwhelming the database.

### Limits
1. **Per-user limit**: 30 requests per minute.
2. **Global limit**: 60 requests per minute across all users.

### Throttled Response (HTTP 429)
When a client exceeds either limit, the API returns:
- Status Code: `429 Too Many Requests`
- Body:
  ```json
  {
    "status": "error",
    "message": "Too many requests. Try again in X seconds."
  }
  ```
- Headers:
  - `Retry-After`: Number of seconds the client must wait before retrying.

---

## Idempotency Key Usage

To handle client retries safely without generating duplicate logs, the `POST /api/sync/logs` endpoint supports idempotency keys.

### Usage
1. The client should generate a unique UUID for each completion log and send it in either:
   - The `X-Idempotency-Key` HTTP header.
   - The `idempotency_key` field in the request body.
2. When the key is received, the API checks for an existing log for that user matching the key.
3. If a match is found, the API returns the existing log's ID with a `200 OK` status and skips database writes.
4. If no key is provided, a new log is created every time.


---

## Pull Sync (Changes Endpoint)

The `GET /api/sync/changes` endpoint returns all logs for the authenticated user. The Athlete app calls this on every page load and tab-visible event to reconcile local state with the server.

### Response Format
```json
{
  "status": "ok",
  "logs": [
    {
      "id": 1234,
      "exerciseId": "back_squat",
      "exerciseName": "Back Squat",
      "date": "2026-06-15",
      "logType": "barbell",
      "sets": [{"weight": 135, "reps": 5}],
      "note": null,
      "weightUnit": "lbs",
      "updated_at": "2026-06-15T12:00:00+00:00",
      "track": "peak",
      "blockIndex": 0,
      "movementIndex": 0
    }
  ],
  "deleted_ids": [336, 341]
}
```

### Merge Strategy (Client-Side)
The Athlete app uses per-log `updated_at` timestamps (Logger clock only) for last-write-wins merge:
1. For each server log, derive the composite key
2. If the local `laravelLogTimestamps[key]` is >= server's `updated_at`, skip (local is same or newer)
3. Otherwise, overwrite local with server version
4. Safeguard: never overwrite a local log with sets with a server log that has empty sets

### Log Type Resolution (Server-Side)
When serializing logs for the response, the `logType` field is determined by:
1. `LiftLog.log_type` (set when synced from Athlete)
2. `Exercise.log_type` (the Athlete-canonical type, populated by ExerciseResolverService)
3. Fallback: `barbell`

---

## Exercise Log Type Alignment

The `exercises.log_type` column stores the Athlete-canonical log type (one of 15 values). It determines how sets are serialized/deserialized, and `config/log_types.php` gives each log type its strategy.

### Athlete Log Types
`barbell`, `single-dumbbell`, `dual-dumbbell`, `bodyweight`, `bodyweight-reps`, `kettlebell`, `static-hold`, `weighted-carry`, `dual-kettlebell`, `cardio`, `cardio-calories`, `cardio-distance`, `added-weight`, `ball`, `banded`

### How It Gets Populated
- On sync: `ExerciseResolverService` never writes to a standard exercise a log matches. A name it doesn't know becomes the athlete's own exercise, with the `log_type` sent; a later log under that canonical name updates that exercise's `log_type` and name
- An athlete's exercise names are unique. A log under a new canonical name but a name the athlete already has uses that exercise (restored if deleted), and a rename onto another of their names is skipped
- Migration backfill: earlier migrations gave every existing exercise a log type
- An exercise saved without a log type gets `barbell`

### Querying Exercises Missing Log Type
```sql
SELECT id, name, canonical_name, log_type
FROM exercises
WHERE log_type IS NULL OR log_type = ''
ORDER BY name;
```

To manually set a log type:
```sql
UPDATE exercises SET log_type = 'cardio-calories' WHERE canonical_name = 'cardio';
```

---

## Upsert Behavior

When a `POST /api/sync/logs` request is received, the store action:
1. Checks idempotency key (exact retry deduplication)
2. Checks for existing log at the same slot (user + exercise + date + track + block_index + movement_index)
3. If slot match found: updates the existing record and replaces its sets
4. If no match: creates a new LiftLog + LiftSets

This ensures that editing and re-saving a log on the Athlete side updates the existing record rather than creating duplicates.
---

## Deployment: Migrations vs. Seeding (and the Prism gym seed)

**TL;DR:** The deploy runs **migrations only — it does NOT seed.** Database seeders are a
manual, approval-gated operation. Consequently, the two Prism gym rows (`the-cove`, `flagship`)
that Prism sync depends on will **not** appear automatically on a production deploy — they must be
seeded once, by hand, with the targeted `GymSeeder`.

### What the deploy actually does

- The only automated DB step is the forward migration. When a deploy happens:
  `.claude/rules/git-workflow.md`, "Deployment". How migrations run in it:
  `.claude/rules/project-conventions.md`, "Data Integrity".
- **No seeding runs on deploy.** There is no `db:seed`, no `migrate --seed`, and no
  `migrate:fresh` in any deploy/CI config. Every reference to seeding in the repo is in
  READMEs/docs/local-dev instructions only.
- Repo convention already treats seeding as manual + approval-gated:
  `safe-operations.md` → "`php artisan db:seed` — ask first (may duplicate data)".

### Why you must NOT run `db:seed` generically on production

`DatabaseSeeder` calls 11 seeders, and **only `GymSeeder` is idempotent** (`updateOrCreate`). The
rest use bare `create()` and are **local-dev fixtures**, not production data. Running the full
`db:seed` against a populated DB would:

- **Duplicate reference data** — `RoleSeeder`, `UnitSeeder`, the 26 hardcoded exercises in
  `GlobalExercisesSeeder`, `IngredientSeeder`, `MealSeeder`,
  `ProgramSeeder`, and the CSV importers (`LiftLogSeeder`, `DailyLogSeeder`, `MeasurementSeeder`)
  all insert new rows on every run.
- **Likely abort partway** — `UserSeeder` does `User::create('admin@example.com', …)` and
  `users.email` is `unique` (`0001_01_01_000000_create_users_table.php`), so a second run throws on
  the unique constraint. Because `GymSeeder` is **last** in `DatabaseSeeder`, an abort here means the
  gyms are never created even though the run "did something."
- **Plant known-credential demo accounts** — `UserSeeder` sets password `'password'` on
  `admin@example.com` / `another@example.com`. Local fixtures only; must never land in production.

Seeder idempotency audit (as of 2026-10):

| Seeder | Idempotent? | Notes |
|--------|-------------|-------|
| `GymSeeder` | ✅ `updateOrCreate` | Safe to re-run; the only prod-safe one. |
| `GlobalExercisesSeeder` | ⚠️ partial | carry-splits use `firstOrCreate`; 26 hardcoded exercises use bare `create`. |
| `MeasurementSeeder` | ⚠️ partial | type via `firstOrCreate`; `BodyLog` rows bare `create` from CSV. |
| `RoleSeeder`, `UnitSeeder`, `UserSeeder`, `IngredientSeeder`, `MealSeeder`, `ProgramSeeder`, `LiftLogSeeder`, `DailyLogSeeder` | ❌ | Bare `create` / CSV import; duplicate or crash on re-run. |

### Required one-time manual step: seed the Prism gyms in production

Because the deploy doesn't seed, after the Prism-sync Logger branch deploys to production you MUST
run the **targeted** gym seeder once, or every Prism sync call returns `404 "Gym not found."`
(`findGymOrFail`):

```bash
php artisan db:seed --class=GymSeeder --force
```

- `--class=GymSeeder` runs **only** the idempotent gym seeder — never the full `DatabaseSeeder`.
- `--force` is required to run in production (bypasses the interactive confirm); safe here because
  `GymSeeder` is `updateOrCreate`.
- Prerequisite: the Prism-sync migrations (which create the `gyms` table) must have deployed first.
- The gym ids `the-cove` / `flagship` are a cross-app join key and MUST match Prism's
  `src/constants/accessControl.js` (`GYM_DOMAINS`) byte-for-byte. The root contract
  (`squirby/contracts/`) is the place that reconciles this.

### Local dev

For local development the same targeted command (no `--force` needed outside production) seeds the
gyms so the Prism round-trip works:

```bash
php artisan db:seed --class=GymSeeder
```

Local setup is in `README.md`. Which database commands need approval: `.claude/rules/safe-operations.md`.
