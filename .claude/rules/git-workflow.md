# Git Workflow

## The one hard rule

**Everything reaches `main` through a pull request.** Never push to `main`, never commit on it, and never
merge into it. A merge deploys nothing, but whatever is on `main` ships with the owner's next deploy, unreviewed
again, so `main` must always be safe to deploy (see Deployment).

Pushing any other branch is fine. Merging `origin/main` into your own branch is fine when that's the job.
The manager merges pull requests for the owner.

**One exception: the owner's `/fixitnow`.** In an interactive session where the owner runs `/fixitnow` (their
quick-fix skill), a small fix is committed by hand on the local `main` checkout, with no branch or pull request. The
owner reviews it before their next deploy. It still never pushes `main`, and an automated turn never does this.

## Branches

- **Issues driven by tq:** one issue, one branch, `issue/<n>-<slug>`, created and owned by the automation. An
  automated turn never merges, never opens a pull request, and never creates or switches a branch: the branch is
  already checked out.
- **Work by hand:** branch from `main` as `fix/<topic>`, `chore/<topic>` or `feature/<topic>`, lowercase
  kebab-case.

## Commits

tq's conventions own the commit prefixes, including every prefix the automation writes (`snapshot:`, `red:`,
`wip:`, `cleanup:`, `fix:`, `prompt:`, `plan(<area>):`, `docs(<area>):`, the "Harden … after review" form and the
rest). They arrive in every turn prompt. Logger adds:

| Prefix | Use for |
|--------|---------|
| `fix(<area>):` | A bug fix by hand, or a correction after review |
| `feat(<area>):` | A feature built by hand |
| `steering(<area>):` | A change to a rule (`CLAUDE.md`, `.claude/rules/`, `docs/architect-workflow.md`) |
| `chore:` | Tooling, dependencies, cleanup |

`<area>` is the feature slug. Keep the subject under about 70 characters, in the imperative, and put detail in
the body.

## Pull requests

One issue, one branch, one pull request, opened when the work is finished and reviewed. On an issue tq owns,
the automation opens it. The manager merges it for the owner.

## Rewriting history

- **Never amend or force-push a commit that has already been pushed.** Make a new commit on top instead.
- Never rebase onto `main`. Merge `origin/main` in instead.

## Deployment

- A push or merge to `main` deploys nothing. Since 2026-12-01 the owner deploys by hand through Laravel Forge,
  usually after a project's PRs have merged, and migrations run as part of that deploy (`project-conventions.md`,
  "Data Integrity"). There is no staging gate: a broken merge breaks production at the owner's next deploy.
- Production can be behind `main`. An instruction or check written for production says which build it needs, or
  asks the owner to confirm the server's commit first (`git log -1 --oneline` in `~/squirby.ai`).
- Production domain: `squirby.ai`
- Athlete app domain: `flagship.squirby.ai`
- After config changes, the owner may need to run `php artisan config:clear` on the server if config caching
  is active.
