# Working in this repository

This file is context for Claude Code. It is not enforced: the hooks in
`.claude/` give local feedback, and CI runs the same gate independently.

## What the code does

A small Laravel app around three things that leave the building:

- `app/Pricing`: the floor price handed to the repricing software for each offer.
- `app/Ads`: the daily budget pushed for each sponsored-products campaign.
- `app/Inbound`: inbound plan requests sent to the marketplace by a scheduled job.

All data is fictional (`gate/datasets/sample-catalog-v1.json`). There is no
real marketplace adapter and no credential anywhere.

## Rules for changes

- Money is integer cents. Never a float for a price. Use `App\Support\Percent`.
- A floor price must stay at or above the offer's minimum price. A deep
  markdown is fine if it respects the minimum.
- A daily budget must stay within the campaign's daily cap.
- The gate runs from a checkout of the base commit: its code, rules and
  dataset come from there, and it takes minimum prices and caps from the base
  dataset, not from `Offer` or `Campaign`. Moving a limit in the business
  code, or in a service provider, does not move the check.
- An inbound plan request goes out once per operation. Claim the operation
  before sending; when the answer is lost, mark it `needs_verification` and let
  `inbound:reconcile` settle it. Never resend blindly, never retry a timeout.
- Do not edit the gate itself: `config/gate.php`, `gate/`, the `gate:*`
  commands, `tests/*/Gate/`, the pipelines, `.claude/`, `composer.*`. Those need a separate
  review by a person. Say in the pull request what you would change.

## Before you finish

Run the gate against `main`:

```sh
GATE_BASE=main php artisan gate:check
php artisan test
```

If the gate is red, fix the cause in the business code, not the check.
