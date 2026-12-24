# Plan for v0.1.0

## Goal

One command tells a Laravel developer whether a webhook handler can charge or credit a customer twice.

## Scope

In: Stripe events and plain routes; duplicate, concurrent, out of order and retry after a failure; Laravel Cashier and `spatie/laravel-webhook-client`; an artisan command and test assertions; a "how to fix" page for every failure.

Out: a dashboard, a cloud service, payment providers other than Stripe.

## How a check works

1. **Guard.** Refuse to run unless the environment is `testing` or `local`, the database is clearly not production, and no live Stripe key is configured.
2. **Sandbox.** Queued jobs run at once, mail stays in memory, HTTP and Stripe API calls are blocked or answered by fakes, the cache gets its own prefix.
3. **Start.** The `given()` callback creates the rows that the handler needs. A snapshot of all rows is the start state.
4. **Calibrate.** Deliver the event once, restore, deliver it again with the clock moved. What changed is the *expected result*. Columns that differ between the two runs (ids, times, random tokens) are noise and are not compared.
5. **Scenarios.** Each one restores the start state, delivers events in its own way and compares the changes with the expected result.
6. **Report.** Pass, fail, "check this" or "not checked", with a link to the fix. All rows are restored.

## Parts

| Part | Responsibility |
|---|---|
| `Proof` | What to check: event, route, starting rows. Runs the scenarios |
| `Providers/` | Build and sign events: Stripe, generic |
| `Adapters/` | What is special about a route: Cashier, spatie client, plain |
| `Safety/` | Refuse a database that may be production |
| `Sandbox/` | Keep side effects inside this machine |
| `Snapshot/` | Read rows, find changes, restore rows |
| `Delivery/` | Send an event in this process, or in several processes at once |
| `Scenarios/` | Duplicate, Concurrent, OutOfOrder, RetryAfterFailure |
| `Report/` | Results and console output |
| `Console/` | `webhook:proof` and the internal worker command |

## Stages

| # | Stage | Done when |
|---|---|---|
| 0 | Research | Similar tools and five open projects checked; decision recorded |
| 1 | Core | A duplicate is found in the broken handler and not in the correct one |
| 2 | Stripe | Signed events are accepted by Cashier's own signature check |
| 3 | Order and failures | Both scenarios fail on the broken handler and pass on the correct one |
| 4 | Concurrency | Same, with separate processes on MySQL and PostgreSQL |
| 5 | Convenience | Assertions, plain route, spatie adapter, fix pages |
| 6 | Release | CI is green, an independent review and a clean-copy run are done, v0.1.0 installs from GitHub |

## Dependencies

`laravel/framework` 12 or 13 and `symfony/process`. Cashier, the spatie client and `stripe/stripe-php` are optional.

## Risks

| Risk | Answer |
|---|---|
| The command damages real data | Guard with tests; restore rows and verify the restore |
| A green result that checked nothing | A handler that changes nothing is an error, not a pass |
| Races appear only sometimes | Workers start together and pause before every write |
| False alarms from times and ids | Calibration finds the noisy columns |
| Handlers call the Stripe API | Calls are blocked with a clear message; the user can supply fake answers |
