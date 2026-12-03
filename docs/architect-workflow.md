# Architect Workflow (Logger)

The general workflow (planning in milestones, writing execution prompts, reviewing executions, the commit
conventions) is **tq's**, in `mauzeh/agentic` `automation/rules/` (on this machine
`~/Herd/agentic/automation/rules/`): `planning.md`, `prompt-authoring.md`, `execution-review.md`,
`conventions.md`. Automated turns get those rules in their turn prompt; a hand session reads them there.

This file keeps only what is Logger's: where things live here, what every Logger prompt adds, and what a Logger
review checks.

## The three layers (Logger paths)

| Layer | Location | Read by |
|-------|----------|---------|
| PLAN | `docs/plans/{topic}-plan.md` (format below) | planner, author, executor (context) |
| PROMPT | `docs/plans/{topic}-p{N}-{slug}-prompt.md`, from `docs/plans/template-prompt.md` | executor |
| RULES | `CLAUDE.md` and `.claude/rules/*.md` | every turn |

The executor reads the plan, its prompt and the rules. The prompt's Global Execution Rules, copied verbatim from
`docs/plans/template-prompt.md`, are its executor-only rules. It never needs to know a reviewer exists:
executor-facing files only tell it to leave the retro untouched.

### Plan format

A plan in `docs/plans/` has these sections:

| Section | Purpose |
|---------|---------|
| **Before You Start** | Rule files and specs to read first. |
| **What You're Building** | Scope, why, end state. |
| **Existing Code to Understand** | Files to read before modifying. |
| **Execution Plan** | Numbered phases in execution order, with test checkpoints. |
| **Hard Rules** | Never commit, plus the `safe-operations.md` lines the work comes near. |
| **Implementation Rules** | Namespace, testing, style. |
| **Success Criteria** | Concrete exit conditions, all verified before declaring done. |
| **Do Not** | Feature-specific prohibitions. |
| **Post-Execution Retro** | Empty on handoff; filled in after completion. |

The plan is reference architecture, not execution instructions: the executor executes from the prompt. File
names follow tq's conventions (`conventions.md`, "Files"); leave the app's name out of them (no `logger-`
prefix), since the repository already scopes the app.

## Logger additions to every prompt

- **Every milestone ends on a full-suite test checkpoint** (the command and when it runs: `CLAUDE.md`). If a
  data-shape milestone lands, its checkpoint asserts the new shape.
- **Name destinations the Laravel way:** the exact path, the class and method signature (promoted constructor
  parameters, the `execute()` shape, the return type), and the domain folder, Action or Form Request it belongs
  in (`project-conventions.md`).
- **Consumer Impact Trace for every data-shape change** (`project-conventions.md`, "Consumer Impact Trace"),
  written into the prompt before the change is executed.
- **Specify migrations exactly:** new columns nullable, added to `$fillable` and `casts()`, no repurposed columns,
  no modified historical migrations. A migration that re-shapes data states its exact selection query and its
  down-migration behavior. Never leave "migrate the old data" to the executor.
- **State why a migration is safe to auto-apply** against the criteria in `project-conventions.md`, "Data
  Integrity", and name the SoftDeletes and foreign-key behavior it relies on. It runs on production at the owner's
  next deploy after the merge.
- **Entity defaults for new stored records:** when the feature creates stored records (a new model, a default
  row, a generated payload), the prompt gives their exact initial shape as a code block: every field, default
  value, nullability and cast. Never leave "create a blank X" to the executor.
- **Decompose at 4+ consumers.** One prompt changes at most 3 existing consumer components (controllers, shared
  models, strategies, views). Decompose when the feature adds a stored entity or column read in 4 or more places,
  or when an existing strategy or formatter must change: prompt 1 builds the logic with unit tests and no web UI
  integration, prompt 2 wires it into exactly one route or controller with one end-to-end feature test, prompt 3
  sweeps the remaining consumers, strategies, views and defaults. Skip it for pure refactors, single-consumer logic
  and mechanical renames. Why: large single-shot prompts concentrated most follow-up fixes in the integration
  wiring, while the pure logic was consistently right.

## Logger review checklist

On top of `execution-review.md`, a Logger review checks:

- **Verify:** the full suite passes (`CLAUDE.md`), and the work broke nothing in `safe-operations.md`, Pint
  included.
- **Migrations, every time one is in the diff:**
  - Safe to auto-apply, by the criteria in `project-conventions.md`, "Data Integrity". A green SQLite test
    can't prove it; that section lists the MySQL-only traps to check by hand.
  - Say in the review, in plain words, that the change contains a migration and what it does to production data,
    so the owner sees it before merging.
- **Conventions:** domain-folder placement, Action pattern, Form Requests, Eloquent over `DB::`, explicit return
  types, shared-model safety.
- **Dead code:** no unused code, no commented-out code, no backward-compat shims, no leftover TODO/FIXME.
- **Web UI:** a change a person can see gets click-by-click steps in the handoff. The tests alone don't prove it.

## Keep the rules current

If an execution reveals a new failure mode, add it to the relevant `.claude/rules/` file (or, if only
an executor needs it, to the template's Global Execution Rules) in the same issue, so the next run inherits the lesson.

## References

- Executor rules and prompt template: `docs/plans/template-prompt.md`
- Logger's rules: `CLAUDE.md` and `.claude/rules/`
- Completed archive: `docs/plans/completed/`
