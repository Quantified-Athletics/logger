# Logger

The durable sync backend and coaching web app for the Squirby platform, live at `squirby.ai`. Coaches and
athletes use its Blade web UI; Prism and the Athlete app sync through its API.

- **Stack:** Laravel 12, PHP 8, MySQL in production, Blade + Alpine.js + Tailwind, Breeze session auth for the
  web, Sanctum tokens for the API, PHPUnit (never Pest). Exact versions: `composer.json` and `package.json`.
- **Commands:** `php artisan test --parallel` (full suite, under a minute),
  `php artisan test tests/Feature/Path/SomeTest.php` or `--filter=name` while iterating. Tests run on in-memory
  SQLite and need no database setup. Always pass `--no-interaction` to artisan.
- **When to run the full suite:** before you finish a change (an execution milestone's checkpoint included),
  before a review's verdict, and always after a change to `LiftLog`, `LiftSet`, `User` or `Exercise`. Don't ask
  first. Where another rule file says otherwise, this line wins.
- **Rules:** `.claude/rules/` holds the rules. `safe-operations.md`, `project-conventions.md`, `git-workflow.md`
  and `laravel-boost.md` always apply; `sync-api-context.md` and `telemetry-dashboard.md` load when you touch
  those areas.

## Where things live

| What | Where |
|---|---|
| Web UI controllers, models, services | `app/Http/Controllers/`, `app/Models/`, `app/Services/` |
| Isolated feature modules | Domain folders such as `app/Sync/`, `app/Telemetry/` |
| Business logic | Action classes with `execute()`, for example `app/Actions/LiftLogs/` |
| Sync API routes | `routes/sync.php` |
| Plans and execution prompts | `docs/plans/`; shipped work moves to `docs/plans/completed/` |
| How plans and prompts are written and reviewed | `docs/architect-workflow.md` |
| Executor rules (copied into every execution prompt) | `docs/plans/template-prompt.md` |

## Hard rules

1. **Everything reaches `main` through a pull request, and `main` must always be safe to deploy.** Who merges,
   how deploys work and the one exception (the owner's `/fixitnow`): `git-workflow.md`.
2. **A migration must be safe to auto-apply before it reaches `main`.** What that means, when it runs and when it
   is done: `project-conventions.md`, "Data Integrity".
3. **Existing web UI behavior is sacred.** A change to `LiftLog`, `LiftSet`, `User` or `Exercise` runs the full
   suite.
4. **Trace every consumer of a data shape** before changing it, including API clients
   (`project-conventions.md`, "Consumer Impact Trace").
5. **Logic lives in Actions and services,** not controllers. Side effects are dispatched as events. Validation
   lives in Form Requests. Use Eloquent, not the `DB::` facade.
6. **Never run Pint or a destructive database command** (`safe-operations.md`).
7. **The request path is scarce:** reporting and analytics work stays cheap on it (`project-conventions.md`,
   "Infrastructure").
8. **Production data stays out of reach:** the environment files, SQL dumps and pull scripts listed in
   `safe-operations.md`.

## Automation (tq)

Issues are driven by tq (`~/Herd/agentic`). tq delivers the turn contracts, role definitions and general rules in
each turn prompt; this file and `docs/architect-workflow.md` are Logger's ground rules for every turn. Branches,
pull requests and what an automated turn may do with them: `git-workflow.md`.

- In an automated turn, never start a long-running server. The owner serves and reviews.
- A tq worktree's environment file: `safe-operations.md`, "Environment files and production data".
- Cross-app contract tests live outside this repository and aren't part of an automated turn. If a change
  alters a shape other apps depend on, say so in your handoff or reply so the owner can check it.

## Git

Commit prefixes, branches and PR rules are in `.claude/rules/git-workflow.md`. Stage files by name.
