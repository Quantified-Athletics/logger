# Global Execution Rules

1. Execute this plan sequentially, pausing to test ONLY at the designated Milestone checkpoints.

2. CRITICAL SELF-CORRECTION LOOP: When you reach a testing step, run `php artisan test --parallel > .test-output.txt 2>&1; tail -40 .test-output.txt`. If the tests fail, immediately read the error output, fix the code, re-run the affected test file, then the suite. Never re-run the suite just to see output you missed: read `.test-output.txt`. Never write output files outside the project tree. Fix a failure your change caused; note a failure that was there before your change and carry on, never silencing or deleting a test.

3. Do not finish your execution turn or yield control back to the shell until the tests for the current milestone pass completely. Never report a failure and stop.

4. WORKSPACE: You run in an isolated git worktree already checked out to the issue's branch. Work in place: no clone, no other worktree, no `cd` elsewhere. Never create, rename or switch a branch. Do NOT commit or push: the automation commits everything git doesn't ignore as the `snapshot:`, verbatim, and pushes it. If you stop early, the automation saves your work as a `wip:` commit, and a retry starts with a `RESUME:` note naming it: continue from it, never redo or revert it. Never open, promote or merge a PR, never touch `main`, never add, remove or create GitHub labels.

5. IMPLEMENTATION: Read a file before changing it. Match the closest existing pattern (sibling controllers, actions, Form Requests, tests). One logical change per phase. Zero behavioral change unless the prompt specifies it: a refactor leaves behavior and the web UI identical.

6. END-OF-RUN CLEANUP SWEEP (a pass/fail gate; a green suite doesn't prove it). Pint is banned and there is no static analyser, so run no formatter: sweep the files you touched by inspection and grep, and after fixing what you find, re-run the affected tests:
   - No orphaned code: when you removed the callers of a method, class or route, remove it too, and grep `app/` and `routes/` to confirm no reference remains.
   - No unused `use` statements.
   - No fallback or backward-compat shims, no dual reads, no commented-out code, no TODO/FIXME.
   - No leftover artifacts: delete temp scripts, stray `dd()`/`dump()`/debug logging, and `.test-output.txt`.

7. HANDOFF FILE: Before the completion line, write `.execute-handoff.md` at the repo root (gitignored; the automation posts it on the issue). Write it for a person, well under a screen, with paths, class names and spec ids only in the closing `<details>` block, in exactly these sections: `## What changed` (1–3 plain bullets: what and why; say so here if the change alters a shape other apps depend on, since cross-app contract tests aren't part of this run), `## Verify` (what the owner does in the web UI or API and what they should see; for a pure refactor, the invariant to confirm), `## Migrations` (what a migration does to production data when it auto-runs on deploy and why that's safe, or "None"), `## Evidence` (full-suite result, cleanup-sweep result), then `<details><summary>Details</summary>` … `</details>`.

8. When ALL milestones are complete and all success criteria are met AND the cleanup sweep is clean AND `.execute-handoff.md` is written, print exactly this line as your final output, never earlier:
   ```
   AGY_COMPLETE: All milestones passed.
   ```
   Do NOT touch the Post-Execution Retro section: leave its `{placeholder}` values as-is; it is filled in later from the version-control history.

9. CONTEXT BUDGET: Your context window is finite. Read only what the edit needs: a section by offset, not the whole file. If a milestone applies the same mechanical pattern to more than 5 files, write a temporary script, run it once, and delete it; never script edits that need different reasoning per file.

---

# {Feature Name} — Implementation Prompt

## Feature Classification

> Pick ONE. This determines which traces below are required.

- [ ] **Pure Refactor** — zero behavioral change. No traces required.
- [ ] **Isolated Logic** — a new Action or service with one consumer. Entity Defaults required if creating stored records.
- [ ] **Integrated Feature** — new logic consumed by 2–3 existing components. Entity Defaults required if creating stored records.
- [ ] **Data Shape Change** — a column, cast, API response or event payload changes. Consumer Impact Trace required; if it has a migration, state why it's safe to auto-apply.

## Before You Start

Read these files in order. They contain everything you need to implement this feature correctly.

### 1. Steering (project rules — always follow)
```
CLAUDE.md                               → what this app is, hard rules, where things live
.claude/rules/safe-operations.md        → files to never touch, command safety, artisan safety
.claude/rules/project-conventions.md    → architectural principles for this project
.claude/rules/laravel-boost.md          → Laravel framework conventions (PHP style, testing)
```

### 2. Feature Spec (what to build)
```
{spec or plan doc path}                 → requirements, architecture, implementation plan
```

### 3. Existing Code to Understand (read before modifying)
```
{list files with brief annotations}
```

### 4. Reference (already implemented — don't rebuild, just understand)
```
{optional: related existing implementations to study for patterns}
```

---

## What You're Building

{2-3 paragraph description: what the feature does, why, end state.}

---

## Traces

{Consumer Impact Trace, Entity Defaults: whichever the classification requires. Delete this section for a Pure Refactor.}

---

## Execution Plan

Follow the tasks in `{spec or plan path}` in order. Each numbered section is a phase.

### Phase order:
1. **{Phase name}** (tasks N.N–N.N) — {brief description}
2. **{Phase name}** — {brief description}
3. **Checkpoint** — run `php artisan test --parallel`
4. **{Phase name}** — {brief description}
5. **Final checkpoint** — run `php artisan test --parallel`

---

## HARD RULES — NEVER VIOLATE THESE:

- **NEVER commit or push.** The automation commits what you leave in the worktree.
- **NEVER run Pint.** Do not run `vendor/bin/pint` in any form.
- **NEVER run destructive database commands.** No `migrate:fresh`, `migrate:reset`, `db:wipe`.

---

## Implementation Rules

- **All new code goes in `{target namespace}`** — e.g., `app/Sync/` for sync features.
- **Routes go in `{route file}`** — e.g., `routes/sync.php`.
- **Always use `php artisan test --parallel` when running tests.** This project has 2000+ tests; parallel execution takes well under a minute.
- **To run a specific test file:** `php artisan test --parallel tests/Feature/Path/SomeTest.php`
- **To filter by name:** `php artisan test --parallel --filter=testName`
- **Never use `DB::` facade** — use Eloquent models and relationships.
- **Use PHP 8 constructor promotion** in all new classes.
- **Add explicit return types** to all methods.
- {Feature-specific rules}

---

## Success Criteria

- [ ] {Concrete, verifiable criterion}
- [ ] {Another criterion}
- [ ] All tests pass (`php artisan test --parallel`)
- [ ] `.execute-handoff.md` written
- [ ] No new composer dependencies (unless specified)

---

## Do Not

- Do NOT commit or push.
- Do NOT run Pint.
- Do NOT run destructive database commands.
- Do NOT put code outside the designated namespace.
- {Feature-specific prohibitions}

---

## Post-Execution Retro (authored by the REVIEWER, not the executor)

> The executor must NOT fill this in — leave the `{placeholder}` values untouched. After the run, the human reviewer reconstructs this section from the commit trail at archive time (the `snapshot:` commit, the `cleanup:`/`fix:` follow-ups, any phased slices) and moves both plan + prompt to `completed/`. See `docs/architect-workflow.md` → Post-Execution Review Protocol.

- **Attempts:** {1 (clean) / N (root cause of failures)}
- **Tests added:** {count}
- **Prompt improvements for next time:** {what to add/change}
- **Steering updates needed:** {yes/no, what}
