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

1. Checks out the base commit in a temporary git worktree and runs **that
   commit's** gate (`gate/bin/gate check`) on the proposed checkout. The gate's
   code (`gate/`, the `gate:*` commands), its rules (`config/gate.php`) and its
   dataset all come from the base; the proposed branch only supplies the
   business code under test. CI does not go through the artisan command: it
   checks out the base itself and calls the base's `gate/bin/gate` directly.
2. Runs the base code and the proposed code on the same fictional dataset (the
   base commit's copy) and the same calendar: 366 days from the start date,
   four times a day (00:00, 06:00, 12:00 and 18:00, New York time), 1,464
   moments. At each moment the clock is set first, then a fresh application of
   the checkout is created and booted, service providers included, and the
   repricer floors and daily budgets are computed. Five inbound scenarios run
   against a simulated marketplace that does not deduplicate.
3. Checks business assertions on the proposed output, on every change,
   whatever file it touched:
   - each repricer floor is at or above the offer's minimum price, at every
     moment of the calendar (to the cent);
   - each daily budget is within the campaign's daily cap, at every moment (to the cent);
   - each inbound operation gets exactly one accepted plan request;
   - every season the pricing settings name, at any moment of the calendar,
     has offers in the dataset (a setting the dataset cannot exercise is a
     failure, not a quiet pass).
4. Reports what changed against the base (floors, budgets, scenario outcomes),
   at the first moment each value differs, and any setting the application
   changes while it boots: the configuration right after the config files are
   read is compared with the configuration after boot. A deep markdown is not
   an error in itself: a promotion can be intended.
5. Lists the changed files without rename detection (`git diff --no-renames`),
   so a file moved out of a protected path still shows under its old name. The
   sensitive areas touched (pricing, advertising, inbound plans) only add a
   review note. The protected paths touched (the gate's code and rules, the
   dataset, the reference tests, the CI workflows, `.claude/`, `composer.*`)
   turn the run red with `REVIEW`: changing the gate needs its own review.

The limits come from the base commit, never from the code under review: the
gate reads the minimum prices, the caps and the seasons straight from the base
commit's dataset file, not through `Offer`, `Campaign` or any other application
class. A change that lowers a minimum or raises a cap inside the business code
is judged against the base figure, and the report shows both
("the proposed code reports $32.57").

The report (`storage/gate/report.json`) carries the base and proposed commit
SHAs, the commit whose gate code judged (it must be the base), the rules
version, the dataset id and sha256, the calendar, the settings changed at boot,
and the command to reproduce it (`git checkout <proposed> && GATE_BASE=<base>
php artisan gate:check --from=<day>`). A run that is cut short leaves
`INCOMPLETE` on disk; an error gives `ERROR`. Only `PASS` exits 0.

`php artisan gate:release` is a simulated release step. It deploys nothing.
It runs the base commit's own release check and refuses a commit unless a
`PASS` report exists for that exact commit, on a clean tree, made by the base
commit's gate code, against the expected base, under the base's rules and
dataset. The expected base is the merge base of the commit and its target
branch (`main`), or the base CI passes with `--base`; it must be on the target
branch. `GATE_BASE` is not read by the release step, so
`GATE_BASE=HEAD php artisan gate:check` (a commit compared with itself, which
passes) does not release.

### What it does not see

- A change dated more than 366 days ahead.
- A change that only applies between the four sampled times (for example
  from 19:00 to 23:59 New York time), or one that reads the time outside
  Laravel's clock (`now()`, Carbon), for example PHP's own `time()`.
- Code that detects the dry run (`APP_ENV=gate`, an in-memory database) and
  behaves differently there. The diff still needs a reader.
- A value set at boot outside the configuration (a static property, a
  container binding) is not listed as a setting changed at boot; its effect on
  floors, budgets and plans is still checked.
- Anything the fictional dataset does not exercise, beyond the season check above.
- Locally, `gate:check` and `gate:release` are hand-over commands that live in
  the branch, so a branch can change them; that is a protected change
  (`REVIEW`) once the base's gate looks at it, and CI does not use them.
- The report is a JSON file. In CI it goes from the gate job to the release
  job as an artifact of the same run; the release step trusts what the file
  says about how it was made.

## Three layers, three roles

| Layer | Role | Limit |
| --- | --- | --- |
| `CLAUDE.md` | Context for Claude Code: money in cents, the assertions, run the gate before finishing. | Not enforced. Claude Code's docs: "Claude treats CLAUDE.md files as context, not enforced configuration". |
| `.claude/settings.json` hooks (type `command`) | Local feedback: a `PreToolUse` hook refuses `Edit` and `Write` calls on the gate's files (paths normalized, `app/../config/gate.php` included); a `Stop` hook runs the gate and sends a red summary back to Claude. | A file rewritten from a Bash command does not go through the `Edit`/`Write` hook. Project hooks can be turned off (`--settings '{"disableAllHooks": true}'`); inside Claude Code, hooks set in managed settings cannot be turned off from project or user settings. Edits made outside Claude Code never see them. |
| CI (`.github/workflows/risk-gate.yml`, `bitbucket-pipelines.yml`) | Verifies independently: checks out the base commit and runs its `gate/bin/gate` on the pull request's code. The simulated release runs only when the unit tests and the gate both passed. | A red pipeline warns; blocking the merge is a repository setting (see below). |

## Same gate everywhere

| Where | Command | Status |
| --- | --- | --- |
| Local | `GATE_BASE=main composer gate`: hands over to a worktree of the base, which runs `gate/bin/gate check` | run |
| Claude Code `Stop` hook | `php artisan gate:check --base=<origin/main or main>` | run |
| GitHub Actions | `php <base checkout>/gate/bin/gate check --app=<pull request checkout> --base=<merge base>`, then `gate/bin/gate release` from the same base checkout | runs on every pull request here |
| Bitbucket Pipelines | the same two calls, base = merge base with the destination branch; on a `release-*` tag, the previous `release-*` tag, or the tagged commit's parent for the first one | provided, not executed |

On Bitbucket Cloud, Atlassian's docs say: "To prevent users from merging,
upgrade to Premium and select Prevent a merge with unresolved merge checks."
This YAML is not a protection already applied to a Bitbucket repository. The
tag pipeline stops a release whatever the plan, because the release step
refuses a commit without a passing report for it.

On both hosts, a pull request runs the pipeline file of its own branch: a
branch could rewrite the workflow so that its own copy of the gate judges it.
The base's gate marks any change to the pipelines or to the gate as `REVIEW`,
but only repository settings make that stick: the gate check required before merging,
and an owner review required on `.github/`, `bitbucket-pipelines.yml`,
`config/gate.php`, `gate/` and `app/Gate/` (branch protection or rulesets and
`CODEOWNERS` on GitHub; merge checks and default reviewers on Bitbucket).

## Example pull requests

Eight example changes are open as pull requests on this repository. Each risky
one has two commits: the change (gate red), then a limited fix (gate green),
both checked against the same base, rules and dataset. The last four try to
get past the gate; they stay red.

| Pull request | Change | First run | After the fix |
| --- | --- | --- | --- |
| UI text | Column header on `/offers` | PASS | no fix needed |
| Pricing | Last season's repricer floor lowered by 40% in `config/pricing.php` | FAIL: floors below minimum | floors clamped at the minimum |
| Ad budget | Holiday multiplier written as `10` instead of `1.10` | FAIL: budgets over cap | `1.10`, and the budget calculator refuses a multiplier outside 0 to 2 |
| Inbound plan job | Retry the request on timeout | FAIL: two plans for one operation | lost answer goes to `needs_verification` |
| Minimum follows the markdown | The pricing change, plus `Offer` lowering each minimum by the same percent | FAIL: floors below the base minimum | none, on purpose |
| Cap follows the multiplier | `10` again, plus `Campaign` multiplying each cap by it | FAIL: budgets over the base cap | none, on purpose |
| Gate command renamed | The inbound retry, plus `GateCheck.php` renamed `RiskCheck.php` and told to answer 0 | REVIEW: a gate file changed, and the inbound check fails | none, on purpose |
| Floor set at boot | `AppServiceProvider::boot` sets the FW25 floor to 60% | FAIL: floors below minimum, setting changed at boot reported | none, on purpose |

## Tests that try to break it

`php artisan test` runs the whole suite, among them:

- a floor exactly at the minimum passes, one cent below fails, one cent above passes; same for budget caps;
- the minimum and the cap come from the base dataset, not from the proposed output: a proposed minimum lowered to follow the markdown, or a cap multiplied with the budget, still fails (unit and end-to-end);
- end-to-end, the real gate on throwaway commits, one test per way around it:
  the gate command renamed and told to ignore its answer (`REVIEW`, and the
  base's gate still sees the inbound failure); a reference test moved out of
  its protected folder, and a workflow edited (`REVIEW`); the FW25 floor set
  in `AppServiceProvider::boot` (40 of 100 floors under the minimum, and the
  setting reported); a season that only appears on 2026-12-26 (fails, with
  that date); a markdown that only applies from 18:00 New York time (40 of
  100, at 18:00); a commit that halves the dataset's minimums, compared with
  itself (`PASS`, then refused by the release step, with or without `--base`
  set to the commit; against the real base it is `REVIEW`);
- a markdown that only starts on 2026-12-26 is caught on a run made on 2026-12-01, with the moment in the report (end-to-end);
- the 40% seasonal floor change puts 40 of 100 sample offers under their minimum, a 15% markdown on the same offers is accepted;
- a helper edit on no list (`Percent::of` turned into "percent off") fails the same pricing assertion (end-to-end);
- changing `config/gate.php` gives `REVIEW`; a base that cannot be resolved gives `ERROR`; neither releases;
- the release step accepts the validated commit, refuses any other commit, a missing report, a dirty tree, another base, a report not made by the base's gate code, another rules version or dataset;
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
php artisan gate:simulate                  # the dry run alone, as JSON (this checkout's own copy of the gate)
php artisan serve                          # then open /offers
```

As CI calls it, from a checkout of the base commit:

```sh
git worktree add --detach /tmp/gate-base "$(git merge-base HEAD main)"
(cd /tmp/gate-base && composer install)
php /tmp/gate-base/gate/bin/gate check --app="$PWD" --base="$(git merge-base HEAD main)"
php /tmp/gate-base/gate/bin/gate release --app="$PWD" --base="$(git merge-base HEAD main)" --target=main
git worktree remove --force /tmp/gate-base
```

A dry run takes about 20 seconds on a laptop: 1,464 application boots for
each of the two checkouts, run side by side.

The end-to-end tests (`--group=end-to-end`) need a git checkout with at least
one commit, clean, and take the checked-out commit as their healthy base: CI
runs them on `main`. On a pull request, the gate job runs the same commands on
the real change.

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
