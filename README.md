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
   base commit's copy) with `gate:simulate`: repricer floors, daily budgets, and
   five inbound scenarios against a simulated marketplace that does not
   deduplicate.
3. Checks business assertions on the proposed output, on every change,
   whatever file it touched:
   - each repricer floor is at or above the offer's minimum price (to the cent);
   - each daily budget is within the campaign's daily cap (to the cent);
   - each inbound operation gets exactly one accepted plan request.
4. Reports what changed against the base (floors, budgets, scenario outcomes).
   A deep markdown is not an error in itself: a promotion can be intended.
5. Lists the sensitive areas touched (pricing, advertising, inbound plans), which
   only adds a review note, and the protected paths touched (the gate's own
   rules, dataset, reference tests, pipelines), which turns the run red with
   `REVIEW`: changing the gate needs its own review.

Rules and dataset come from the base commit, so a change cannot loosen the
check that judges it. The report (`storage/gate/report.json`) carries the base
and proposed commit SHAs, the rules version, the dataset id and sha256, and the
command to reproduce it. A run that is cut short leaves `INCOMPLETE` on disk; an
error gives `ERROR`. Only `PASS` exits 0.

`php artisan gate:release` is a simulated release step. It deploys nothing. It
refuses a commit unless a `PASS` report exists for that exact commit, on a clean
tree, under the current rules version and dataset.

## Three layers, three roles

| Layer | Role | Limit |
| --- | --- | --- |
| `CLAUDE.md` | Context for Claude Code: money in cents, the three assertions, run the gate before finishing. | Not enforced. Claude Code's docs: "Claude treats CLAUDE.md files as context, not enforced configuration". |
| `.claude/settings.json` hooks (type `command`) | Local feedback: a `PreToolUse` hook refuses edits to the gate's files; a `Stop` hook runs the gate and sends a red summary back to Claude. | Can be turned off (`--settings '{"disableAllHooks": true}'`), and an `Edit`/`Write` hook does not see a file rewritten from a Bash command. Hooks set in managed settings cannot be turned off from project or user settings. |
| CI (`.github/workflows/risk-gate.yml`, `bitbucket-pipelines.yml`) | Verifies independently, with the same command. | A red pipeline warns; blocking the merge is a repository setting (see below). |

## Same command everywhere

| Where | Command | Status |
| --- | --- | --- |
| Local | `GATE_BASE=main composer gate` | run |
| Claude Code `Stop` hook | `php artisan gate:check --base=<origin/main or main>` | run |
| GitHub Actions | `composer gate` with `GATE_BASE` = the pull request's base SHA | runs on every pull request here |
| Bitbucket Pipelines | `composer gate` with `GATE_BASE` = merge base with the destination branch, or the previous `release-*` tag | provided, not executed |

On Bitbucket Cloud, Atlassian's docs say: "To prevent users from merging,
upgrade to Premium and select Prevent a merge with unresolved merge checks."
This YAML is not a protection applied to any repository. The tag pipeline
stops a release whatever the plan, because the release step refuses a commit
without a passing report for it.

## Example pull requests

Four example changes are open as pull requests on this repository. Each risky
one has two commits: the change (gate red), then a limited fix (gate green),
both checked against the same base, rules and dataset.

| Pull request | Change | First run | After the fix |
| --- | --- | --- | --- |
| UI text | Column header on `/offers` | PASS | no fix needed |
| Pricing | Last season's repricer floor lowered by 40 % in `config/pricing.php` | FAIL: floors below minimum | floors clamped at the minimum |
| Ad budget | Holiday multiplier written as `10` instead of `1.10` | FAIL: budgets over cap | `1.10` |
| Inbound plan job | Retry the request on timeout | FAIL: two plans for one operation | lost answer goes to `needs_verification` |

## Tests that try to break it

`php artisan test` runs 46 tests, among them:

- a floor exactly at the minimum passes, one cent below fails, one cent above passes; same for budget caps;
- the 40 % seasonal floor change puts 40 of 100 sample offers under their minimum, a 15 % markdown on the same offers is accepted;
- a helper edit on no list (`Percent::of` turned into "percent off") fails the same pricing assertion (end-to-end, real `gate:check` in a temporary worktree);
- changing `config/gate.php` gives `REVIEW`; a base that cannot be resolved gives `ERROR`; neither releases;
- the release step accepts the validated commit, refuses any other commit, a missing report, a dirty tree, another rules version or dataset;
- inbound: the same operation delivered twice, two workers on one operation (two database connections on MariaDB), two distinct operations on one SKU both kept, a request accepted then its answer lost (`needs_verification`, reconciled, never resent), a refusal before acceptance;
- the real schedule walked minute by minute: `inbound:submit-plans` at 01:30 New York time is due twice on the 2026-11-01 fall back (05:30 and 06:30 UTC), as Laravel's docs warn, and still sends one plan per need;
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

## What is simulated

- The marketplace and the advertising API: `SimulatedInboundGateway` records
  requests in a table; floors and budgets are computed, not sent.
- The dataset, minimum prices and caps: invented for the demo, not anyone's rules.
- The release: `gate:release` checks and prints; it deploys nothing.

Built by Frederic de Lavenne de Choulot, The AI Pipe. MIT licensed.
