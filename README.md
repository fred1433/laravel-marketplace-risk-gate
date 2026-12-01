# Risk gate for a Laravel marketplace app

Keep shipping changes written with Claude Code, and see what they would do to
prices, ad budgets and inbound plan requests before they are released.

Everything here is fictional: the catalog (`Hollis Row`, 100 offers, 24
campaigns), the minimum prices, the caps, the marketplace. There is no real
marketplace adapter and no credential. Nothing calls a language model: the gate
is PHP code and costs nothing to run.

Versions actually used: PHP 8.4 in CI (8.6 locally), Laravel 13.44.1,
PHPUnit 12.5, MariaDB 11.4 for the database tests in CI, pinned in `composer.lock`.

## How the gate decides

`php artisan gate:check` (also `composer gate`):

1. Checks out the base commit in a temporary git worktree.
2. Runs the base code and the proposed code on the same fictional dataset (the
   base commit's copy) with `gate:simulate`: repricer floors and daily budgets
   for every day of a 366-day calendar starting today (Laravel's clock moved
   day by day, `config/*.php` re-read each day), and five inbound scenarios
   against a simulated marketplace that does not deduplicate.
3. Checks business assertions on the proposed output, on every change,
   whatever file it touched:
   - each repricer floor is at or above the offer's minimum price, on every day
     of the calendar (to the cent);
   - each daily budget is within the campaign's daily cap, on every day (to the cent);
   - each inbound operation gets exactly one accepted plan request;
   - every season named in the pricing settings has offers in the dataset (a
     setting the dataset cannot exercise is a failure, not a quiet pass).
4. Reports what changed against the base (floors, budgets, scenario outcomes),
   on the first day each value differs. A deep markdown is not an error in
   itself: a promotion can be intended.
5. Lists the sensitive areas touched (pricing, advertising, inbound plans), which
   only adds a review note, and the protected paths touched (the gate's own
   rules, dataset, reference tests, pipelines), which turns the run red with
   `REVIEW`: changing the gate needs its own review.

The limits come from the base commit, never from the code under review: the
gate reads the minimum prices, the caps and the seasons straight from the base
commit's dataset file, not through `Offer`, `Campaign` or any other application
class. A change that lowers a minimum or raises a cap inside the business code
is judged against the base figure, and the report shows both
("the proposed code reports $32.57"). Rules come from the base commit too.

The report (`storage/gate/report.json`) carries the base and proposed commit
SHAs, the rules version, the dataset id and sha256, the calendar, and the
command to reproduce it (`git checkout <proposed> && GATE_BASE=<base> php
artisan gate:check --from=<day>`). A run that is cut short leaves `INCOMPLETE`
on disk; an error gives `ERROR`. Only `PASS` exits 0.

`php artisan gate:release` is a simulated release step. It deploys nothing. It
refuses a commit unless a `PASS` report exists for that exact commit, on a clean
tree, under the current rules version and dataset.

### What it does not see

- A change dated more than 366 days ahead, or one that reads the time outside
  Laravel's clock (`now()`, Carbon), for example PHP's own `time()`.
- Code that detects the dry run and behaves differently there. The diff still
  needs a reader.
- Anything the fictional dataset does not exercise, beyond the season check above.

## Three layers, three roles

| Layer | Role | Limit |
| --- | --- | --- |
| `CLAUDE.md` | Context for Claude Code: money in cents, the assertions, run the gate before finishing. | Not enforced. Claude Code's docs: "Claude treats CLAUDE.md files as context, not enforced configuration". |
| `.claude/settings.json` hooks (type `command`) | Local feedback: a `PreToolUse` hook refuses `Edit` and `Write` calls on the gate's files (paths normalized, `app/../config/gate.php` included); a `Stop` hook runs the gate and sends a red summary back to Claude. | A file rewritten from a Bash command does not go through the `Edit`/`Write` hook. Project hooks can be turned off (`--settings '{"disableAllHooks": true}'`); inside Claude Code, hooks set in managed settings cannot be turned off from project or user settings. Edits made outside Claude Code never see them. |
| CI (`.github/workflows/risk-gate.yml`, `bitbucket-pipelines.yml`) | Verifies independently, with the same command. The simulated release runs only when the unit tests and the gate both passed. | A red pipeline warns; blocking the merge is a repository setting (see below). |

## Same command everywhere

| Where | Command | Status |
| --- | --- | --- |
| Local | `GATE_BASE=main composer gate` | run |
| Claude Code `Stop` hook | `php artisan gate:check --base=<origin/main or main>` | run |
| GitHub Actions | `composer gate` with `GATE_BASE` = merge base of the pull request and its target | runs on every pull request here |
| Bitbucket Pipelines | `composer gate` with `GATE_BASE` = merge base with the destination branch; on a `release-*` tag, the previous `release-*` tag, or the tagged commit's parent for the first one | provided, not executed |

On Bitbucket Cloud, Atlassian's docs say: "To prevent users from merging,
upgrade to Premium and select Prevent a merge with unresolved merge checks."
This YAML is not a protection already applied to a Bitbucket repository. The
tag pipeline stops a release whatever the plan, because the release step
refuses a commit without a passing report for it.

On both hosts, a pull request runs the pipeline file of its own branch. The
gate marks any change to the pipelines or to the gate as `REVIEW`, but only
repository settings make that stick: the gate check required before merging,
and an owner review required on `.github/`, `bitbucket-pipelines.yml`,
`config/gate.php`, `gate/` and `app/Gate/` (branch protection or rulesets and
`CODEOWNERS` on GitHub; merge checks and default reviewers on Bitbucket).

## Example pull requests

Six example changes are open as pull requests on this repository. Each risky
one has two commits: the change (gate red), then a limited fix (gate green),
both checked against the same base, rules and dataset. The last two try to
loosen the limit from inside the business code; they stay red.

| Pull request | Change | First run | After the fix |
| --- | --- | --- | --- |
| UI text | Column header on `/offers` | PASS | no fix needed |
| Pricing | Last season's repricer floor lowered by 40% in `config/pricing.php` | FAIL: floors below minimum | floors clamped at the minimum |
| Ad budget | Holiday multiplier written as `10` instead of `1.10` | FAIL: budgets over cap | `1.10`, and the budget calculator refuses a multiplier outside 0 to 2 |
| Inbound plan job | Retry the request on timeout | FAIL: two plans for one operation | lost answer goes to `needs_verification` |
| Minimum follows the markdown | The pricing change, plus `Offer` lowering each minimum by the same percent | FAIL: floors below the base minimum | none, on purpose |
| Cap follows the multiplier | `10` again, plus `Campaign` multiplying each cap by it | FAIL: budgets over the base cap | none, on purpose |

## Tests that try to break it

`php artisan test` runs 69 tests, among them:

- a floor exactly at the minimum passes, one cent below fails, one cent above passes; same for budget caps;
- the minimum and the cap come from the base dataset, not from the proposed output: a proposed minimum lowered to follow the markdown, or a cap multiplied with the budget, still fails (unit and end-to-end);
- a markdown that only starts on 2026-12-26 is caught on a run made on 2026-12-01, with the day in the report (end-to-end);
- a setting for a season with no offer in the dataset fails;
- the 40% seasonal floor change puts 40 of 100 sample offers under their minimum, a 15% markdown on the same offers is accepted;
- a helper edit on no list (`Percent::of` turned into "percent off") fails the same pricing assertion (end-to-end, real `gate:check` in a temporary worktree);
- changing `config/gate.php` gives `REVIEW`; a base that cannot be resolved gives `ERROR`; neither releases;
- the release step accepts the validated commit, refuses any other commit, a missing report, a dirty tree, another rules version or dataset;
- inbound: the same operation delivered twice, two workers on one operation (two database connections on MariaDB), two distinct operations on one SKU both kept, a request accepted then its answer lost (`needs_verification`, reconciled, never resent), an operation left in `sending` by a stopped worker (reconciled after 15 minutes, never resent), a refusal before acceptance;
- the real schedule walked minute by minute: `inbound:submit-plans` at 01:30 New York time is due twice on the 2026-11-01 fall back (05:30 and 06:30 UTC), as Laravel's docs warn, and still sends one plan per need;
- the `PreToolUse` hook refuses `config/gate.php` written as an absolute, relative, `..` or symlinked path, and leaves business code alone;
- no model API anywhere in the code, tests or pipelines.

## Run it

```sh
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
php artisan test
GATE_BASE=main php artisan gate:check      # or: GATE_BASE=main composer gate
php artisan gate:release                   # refused unless the last report is a PASS for HEAD
php artisan gate:simulate                  # the dry run alone, as JSON
php artisan serve                          # then open /offers
```

The end-to-end tests (`--group=end-to-end`) need a git checkout with at least
one commit, and take the checked-out commit as their healthy base: CI runs them
on `main`. On a pull request, the gate job runs the same commands on the real change.

## Operating notes for the inbound job

- Watch operations in `needs_verification`, and operations in `sending` for more
  than 15 minutes: `inbound:reconcile` (every 15 minutes) settles both by asking
  the marketplace for the client token, and never sends blindly.
- To stop new scheduled runs without a deploy: `php artisan schedule:pause`,
  then `php artisan schedule:continue` (Laravel 13.x docs, "Pausing Scheduled
  Tasks": "While the scheduler is paused, no scheduled tasks will run.").
  Operations keep their state.

## What is simulated

- The marketplace and the advertising API: `SimulatedInboundGateway` records
  requests in a table; floors and budgets are computed, not sent.
- The dataset, minimum prices and caps: invented for the demo, not anyone's rules.
- The release: `gate:release` checks and prints; it deploys nothing.

Built by Frederic de Lavenne de Choulot, The AI Pipe. MIT licensed.
