# Antigravity Steering

Standard rules and context for any external LLM implementing a plan from this project. Read this file first, then read the specific plan document.

This app is the durable sync backend and coaching web app for the Squirby platform (Laravel 12, PHP 8.4, MySQL, Blade + Alpine.js + Tailwind, Breeze session auth for web, Sanctum token auth for the API).

---

## 1. Required Reading (Always Read First)

```
CLAUDE.md                               → what this app is, hard rules, where things live
.claude/rules/safe-operations.md        → files never to edit, command safety, artisan safety, Pint ban
.claude/rules/project-conventions.md    → data integrity, domain folders, event dispatch, naming
.claude/rules/laravel-boost.md          → Laravel 12 conventions (PHP style, Eloquent, testing)
```

When working on the Sync API specifically, also read `.claude/rules/sync-api-context.md` (sync API
architecture, data model, cardio migration, `app/Sync/` layout).

---

## 2. Safety Rules

- **Always pass `--no-interaction`** to artisan commands so they never hang on a prompt.
- For read-only DB inspection, prefer `php artisan tinker` with a read query.

### Protected Files (Never Edit)

- `.env`, `.env.backup`, `.env.local`: credentials. Never read into output, never modify. The one in your worktree holds example values only; never open the ones in the owner's checkout.
- `vendor/`, `node_modules/`: managed by Composer/npm.
- `composer.lock`: only changed by Composer.
- `*.sql` root backups: production database dumps. Never read, modify, delete, or echo them. Never run `pull_mysql_db.sh` or `pull_storage.sh`.
- `storage/logs/`: read for debugging only; never write or delete manually.
- **Existing migrations that have run in production:** never modify. Create a new migration instead.
- **Existing tests:** never delete or significantly alter without approval. Add new tests freely.

### Files that need explicit approval before editing

- `composer.json`, `bootstrap/app.php`, `config/*.php` (structural changes), existing shared models (`LiftLog`, `LiftSet`, `User`, `Exercise`).

---

## 3. Workspace & Git Rules

The automation runs you in an isolated git worktree, already checked out to the issue's branch. Work **in
place** in this worktree: do NOT create a clone or another worktree, and do not `cd` elsewhere. **You do
not commit or push: when you exit, the automation commits everything you left in the worktree, verbatim, as
the `snapshot:` and pushes it.**

- **Work only on the branch you are given. Never create, rename, or switch a branch.** Branching is the
  automation's job, never yours.
- **Leave your result in the worktree; the automation commits it.** Everything in the worktree that git doesn't
  ignore becomes the snapshot, so the cleanup sweep matters: delete temp scripts and scratch files first. The
  snapshot is verbatim executor output, never amended.
- **If you stop early, your work is still kept.** The automation saves whatever you leave as a `wip:` commit,
  and a retry starts with a `RESUME:` note naming that commit: continue from it, never redo or revert it.
- **Do NOT open, promote, or merge a PR, and never touch `main`.** Whatever is on `main` ships with the next deploy.
- **Never add, remove, or create GitHub labels.** The automation owns every label and status comment.

---

## 4. Verification

### Milestone-Based Testing

Do NOT run tests after every individual step. Tests run only at designated **milestone checkpoints** defined in the prompt document.

### Test Commands

Always run the suite in parallel — this project has 2000+ tests and parallel (ParaTest) is ~10x faster:

```bash
php artisan test --parallel
```

Run a single file or filter while iterating on a fix:

```bash
php artisan test tests/Feature/Sync/SomeTest.php
php artisan test --filter=testMethodName
```

Pipe verbose output to a file inside the project so you can re-inspect without re-running:

```bash
php artisan test --parallel > .test-output.txt 2>&1; tail -40 .test-output.txt
```

- **NEVER re-run the full suite just to see output you missed.** The `.test-output.txt` file has it. Read the file.
- Never write output files to `/tmp/` or outside the project tree.
- Delete `.test-output.txt` at the end of your execution.

### Self-Correction Loop

When you reach a milestone test checkpoint:

1. Execute the test command.
2. If tests **pass** — proceed to the next milestone.
3. If tests **fail** — you MUST immediately:
   - Read the error output
   - Identify and fix the failing code
   - Re-run the affected test file, then the suite
   - Repeat until all tests pass
4. **Do NOT finish your execution turn or yield control back to the shell until the tests for the current milestone pass completely.**

This loop is non-negotiable. Never report a failure and stop. Never ask for help with a test failure. Fix it yourself.

### Scope of Fixes

- If a test failure is caused by YOUR changes — fix it immediately.
- If a test was already failing before your changes (pre-existing, unrelated) — note it and continue. Never silence or delete existing tests.

### Post-Execution Retro (leave untouched)

The prompt `.md` file ends with a `## Post-Execution Retro` section containing `{placeholder}` values.
**Do NOT fill it in.** It is populated later, after execution, from the version-control history. Your
obligation ends at a clean End-of-Run Cleanup Sweep and the handoff file, then the completion signal.

### End-of-Run Cleanup Sweep (MANDATORY — before AGY_COMPLETE)

The "No dead code" principle (§10) is a pass/fail GATE, not a hope. Before printing the completion signal,
you MUST sweep the files you touched — a green PHPUnit suite does NOT prove the absence of dead code (an
unused method, an orphaned class, or a compat shim all pass).

> **Tooling note:** Pint is BANNED (`safe-operations.md`), and this project has no
> PHPStan/Larastan configured. So this sweep is done by INSPECTION + grep, NOT by running a linter. Do
> not run Pint or any formatter.

1. **No orphaned/removed-code residue.** If you removed the caller(s) of a method/class/route, remove the
   dead code too — never leave a no-op stub or empty "legacy" method "to be safe." Grep the removed symbol
   (method name, class, route name) across `app/` + `routes/` to confirm zero references remain.
2. **No unused imports (`use` statements).** Inspect the `use` block of every file you edited; remove any
   `use` you no longer reference.
3. **No fallback / backward-compat shims.** No `?? $oldColumn` dual-reads, no "just in case" branches, no
   commented-out old code, no TODO/FIXME. If a boundary/migration is done correctly the old shape is
   unreachable — a surviving fallback is dead code by construction (see §12 Consumer Impact Trace).
4. **No leftover artifacts.** Delete any temporary `.php` scripts you wrote; no stray `dd()`/`dump()`/
   `Log::` debug noise beyond intended logging; delete `.test-output.txt`.

If it finds nothing, say so. If it finds something, fix it and re-run the affected tests BEFORE AGY_COMPLETE.

### Reviewer Handoff File (MANDATORY — write before AGY_COMPLETE)

The automation posts this file verbatim as the turn-end comment on the issue. You are the only agent that knows
the change, so before `AGY_COMPLETE`, write `.execute-handoff.md` at the repo root (always this exact name; it
is gitignored).

Write it for a person: start with what the change does, keep file paths, class names and spec ids out of the
main text, and put technical detail in a collapsed `<details>` block at the end. Use exactly these sections:

```markdown
## What changed
- 1–3 plain-language bullets: what the change does and why. Not a changelog of every line.

## Verify
- A concrete walkthrough of the behavior to confirm: what to do and what the owner should see, in the web UI or
  through the API. For a pure refactor, say nothing visible changed and give the invariant to confirm.

## Migrations
- Whether this change contains a migration. If it does: what it does to production data when it auto-runs on
  deploy, and why that's safe. Otherwise, "None".

## Evidence
- Full-suite result (e.g. "2294 passed"), cleanup-sweep result.

<details><summary>Details</summary>

- File paths, class names or spec ids that help a code reviewer.
</details>
```

Keep the whole file well under a screen. If the change alters a shape other apps depend on (the sync API, a log
type, a field mapping), say so under **What changed**: cross-app contract tests aren't part of this run.

### Completion Signal

After all milestones pass, the cleanup sweep is clean, AND `.execute-handoff.md` is written, print exactly this line as your final output:

```
AGY_COMPLETE: All milestones passed.
```

Do not print it prematurely. Do not print it if any milestone has not passed.

---

## 5. Dependency Rules

- Do NOT add new composer or npm dependencies unless the plan explicitly says so.
- Use only what's already in `composer.json` / `package.json`.

---

## 6. Database & Data Integrity Rules

- **Migrations are forward-only in production.** Never modify a migration that has already run. Create a new migration to alter the schema.
- **NEVER run destructive database commands** — no `migrate:fresh`, `migrate:reset`, `db:wipe`. Use `migrate` (forward-only). `migrate:rollback`, `db:seed`, and `tinker` writes require approval.
- **A migration must be safe to auto-apply.** Forge runs it on production when the PR merges: additive and nullable, a reversible `down()`, no destructive data operation without explicit intent. Your SQLite tests don't prove it on MySQL.
- **Index and constraint names must fit MySQL's 64 characters.** SQLite has no limit, so tests pass while the
  production deploy fails part-way through the migration. Laravel builds a name from the table and every column:
  with a long table name or a multi-column index, pass a short name explicitly.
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
- **New columns on existing tables must be nullable**, added to the model's `$fillable`, and given casts in the `casts()` method where needed. If a column changes how existing data is interpreted, update all upstream readers in the same milestone.
- **Never repurpose a column** for something it wasn't designed for. New features get proper schema.
- **One source of truth per datum.** Don't store the same information in two shapes — derive it at read time.

---

## 7. Architecture Conventions

- **A header a browser client sends or reads goes in `config/cors.php`.** The web apps call the sync API from
  other origins: a new request header (such as `If-None-Match`) belongs in `allowed_headers`, and a response
  header the script reads (such as `ETag`) in `exposed_headers`. A feature test passes without either.
- **A sync write that accepts empty input must refuse an unreadable body.** Laravel parses broken or non-JSON
  content as no input, so a Form Request that defaults missing lists to `[]` answers `200` and the client
  believes its data was saved. Check the raw body, and test it with a truncated one.
- **Domain folders for isolated features.** New feature modules that don't belong in the existing web UI flow get their own `app/X/` directory (controllers, actions, services, models, middleware, commands). Sync code lives in `app/Sync/`; its routes live in `routes/sync.php`. Don't scatter new feature code across `app/Http/Controllers/`, `app/Services/`, etc. unless it's genuinely shared.
- **Existing web UI behavior is sacred.** Changes to shared models (`LiftLog`, `LiftSet`, `User`, `Exercise`) must not break existing views, controllers, or tests. If you touch a shared model, run the full suite.
- **Dispatch events, don't inline side effects.** Downstream consequences (PR detection, notifications) are dispatched as events, not inlined into a controller or action. PR detection piggybacks on `LiftLogCompleted`.
- **Actions pattern.** Business logic lives in Action classes with a single `execute()` method, injected via constructor. See `app/Actions/LiftLogs/CreateLiftLogAction.php`.
- **Soft deletes everywhere.** `LiftLog`, `LiftSet`, `Exercise`, `ExerciseAlias` use SoftDeletes. Always scope queries to exclude trashed records.
- **Sanctum for API auth only.** The web UI keeps session auth (Breeze). Adding `HasApiTokens` to `User` is the only auth change for the sync API.

---

## 8. PHP / Laravel Style (from laravel-boost.md)

- **Use Eloquent, avoid the `DB::` facade.** Prefer `Model::query()`, relationship methods with return-type hints, and eager loading to prevent N+1.
- **PHP 8 constructor property promotion** in every `__construct()`. No empty zero-parameter constructors.
- **Explicit return types** on all methods and functions; type-hint all parameters.
- **Form Request classes for validation**, not inline validation in controllers. Match the sibling convention (array vs string rules).
- **`config()` not `env()`** outside config files.
- **Named routes + `route()`** for URL generation.
- **PHPDoc over inline comments.** Only comment genuinely complex logic.
- **No brand names in code.** Class names, URLs, and route prefixes describe function, not marketing. Use descriptive names (`StoreSyncLogAction`, not `StoreAction`).
- **`php artisan make:` for new files** (migrations, models, controllers, tests) with `--no-interaction`. Use `make:test --phpunit` — this project is PHPUnit only, never Pest.

---

## 9. Plan Document Format

Each plan doc in `docs/plans/` follows this structure. Read all sections before starting:

| Section | Purpose |
|---------|---------|
| **Before You Start** | Steering files and specs to read first. |
| **What You're Building** | Scope, why, end state. |
| **Existing Code to Understand** | Files to read before modifying. |
| **Execution Plan** | Numbered phases in execution order, with test checkpoints. |
| **Hard Rules** | Never commit, never Pint, never destructive DB. |
| **Implementation Rules** | Namespace, testing, style. |
| **Success Criteria** | Concrete exit conditions — verify all before declaring done. |
| **Do Not** | Feature-specific prohibitions. |
| **Post-Execution Retro** | Empty on handoff; filled in after completion. |

**IMPORTANT:** The plan/spec is reference architecture — NOT execution instructions. The `-prompt.md` file (from `docs/plans/template-prompt.md`) provides the execution steps. Read the plan for context, execute from the prompt.

### File naming (plans & prompts)

- A plan is `{plan-topic}-plan.md`.
- When a plan is executed via multiple prompts, each prompt is
  `{plan-topic}-p{N}-{prompt-topic-slug}-prompt.md` — the plan's topic, the prompt's sequence number
  within that plan (`p1`, `p2`, …), and a short slug of that prompt's own topic.
- A single-prompt plan may use `{plan-topic}-prompt.md`.
- Do NOT include the app/repo name in the filename — the repository already scopes the app, so a prefix
  like `logger-` is redundant. `{plan-topic}` is the subject of the work, not the app.

---

## 10. General Implementation Principles

- **Read before writing.** Always read a file before modifying it. Never propose changes to code you haven't seen.
- **One logical change per phase.** Complete and verify each phase before moving to the next.
- **Match existing patterns.** Before writing new code, find the closest existing pattern (sibling controllers, actions, Form Requests, tests) and mirror its structure and naming. Don't introduce new conventions or libraries unless the plan calls for it.
- **Resolve upstream.** When adding a data transformation, do it at the earliest point in the pipeline where the data is produced — not by patching multiple downstream consumers.
- **Zero behavioral changes unless specified.** If the plan says "refactor," existing behavior and web UI must be identical afterward. If it says "change behavior to X," only X changes.
- **No dead code.** No unused imports, no commented-out code, no backward-compat shims, no leftover TODO/FIXME.
- **Test enforcement.** Every change is programmatically tested — write or update a test, then run it. Most tests are feature tests; use factories and factory states for test data.

---

## 11. Context Efficiency — Protect Your Token Budget

Your context window is finite and non-renewable within an execution. Every file read, every test output, every tool call consumes budget. Running out mid-task means half-finished migrations and human cleanup. Treat context like money.

### The Read Rule

**Only read what you need to make the edit.** The cost of reading is proportional to lines, not files.

| Situation | Approach |
|-----------|----------|
| Changing 1–3 lines in a known location | `str_replace` with exact match from grep context |
| Logic depends on surrounding code | Read the relevant section (offset + limit), not the whole file |
| Adding a `use` import or a `$fillable` entry | Read only the top of the class |
| Same mechanical edit across many files | Write a temporary script, run once, delete |

### The Script-First Rule

When a milestone applies the SAME mechanical transformation (string replacement, adding a trait/import, renaming a method call) to more than 5 files, write a temporary `.php` (or Node `.cjs` for frontend assets) script, run it once, run tests, then delete it.

**Scripts are PROHIBITED when** each file needs different structural reasoning (changing a method's internal logic, wiring new relationships, edits that depend on surrounding context). Those are individual edits.

### Budget Warning Signs

If you've read more than 15 full files in one milestone, or you're re-reading a file to find a line you already located via grep, or you're doing the same edit for the 6th time — stop and switch to a script.

---

## 12. Consumer Impact Trace — Mandatory for Data Shape Changes

When a plan changes any data shape — adding/removing model columns, changing a cast, altering an API response body, moving a value between columns (like the cardio `reps` → `distance` migration), or changing an event payload — the prompt **must** include a consumer trace before the change is executed.

For each changed structure, answer:

1. **What reads this?** List every model accessor, controller, action, service (e.g., `ExerciseType` strategies), Blade view, API resource, and test that consumes the field.
2. **What interprets it at display time?** Strategy classes and formatters that decode a column (e.g., `CardioExerciseType` reading `reps` as meters) must be updated in the same milestone.
3. **What tests assert on the old shape?** List them and include update instructions.

> *Rationale: across the athlete app's history, a large share of post-implementation fixes were downstream consumers left unupdated after a shape change — the producer was correct but a formatter, serializer, or test still assumed the old shape. In this app the highest-risk version is a schema/column-semantics change with multiple readers (strategies, web UI, sync API). Trace all readers before you change the shape.*

---

## 13. Logic Belongs Where Its Dependencies Live

Place new behavior in the layer that already owns all the dependencies it needs (models, services, events, config). Never route a decision through an extra parameter or callback just to reach a dependency that lives elsewhere.

Before specifying where logic goes, answer: "What does this logic need to execute?" then "Which layer already has all of those?" That's where it goes. If no single layer owns everything, the prompt must explicitly instruct wiring the missing dependency into the target layer — not leave it implicit.

For the Actions pattern this usually means: business logic lives in the Action (which receives its dependencies via constructor injection), not in the controller that dispatches it.

---

## 14. Prompt Decomposition for Large Features

A single prompt should not introduce new behavior that requires modifying more than **3 existing consumer components** (controllers, shared models, strategies, views) in one shot. If a feature needs more integration points, decompose into sequential prompts:

- **Prompt 1 — Pure logic + unit tests.** Build the Action, service, migration, model changes with full test coverage. Zero web UI integration.
- **Prompt 2 — Single integration point + feature test.** Wire the logic into exactly one route/controller with one feature test proving the path works end to end.
- **Prompt 3 — Integration sweep.** Enable the feature across remaining consumers, update affected strategies/views, handle edge cases and defaults.

Apply decomposition when the feature adds a new stored entity or column consumed by 4+ places, or when at least one existing strategy/formatter must change. Skip it for pure refactors, single-consumer logic, or mechanical renames.

### Entity Defaults — Mandatory for New Stored Objects

When the feature creates new stored records (a new model, a default row, a generated payload), the prompt MUST specify the exact initial shape — every field, default value, nullability, and cast — as a code block. Never leave "create a blank X" to the executor's imagination.

> *Rationale: in the athlete app, large single-shot prompts that built new state and integrated it into many consumers at once concentrated the majority of follow-up fixes in the integration wiring, while the pure logic was consistently correct. Sequencing keeps each prompt's context focused. The same failure mode applies here to features that touch many controllers, strategies, and views at once.*
