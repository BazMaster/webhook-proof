# Progress

## Done and checked

- Development environment in Docker, CI for PHP 8.3 to 8.5, Laravel 12 and 13, MySQL, PostgreSQL and SQLite.
- All five scenarios, Stripe, Cashier, the Spatie client and plain routes.
- Similar tools and five open projects were studied: `docs/decisions/0005-what-research-changed.md`.
- Four rounds of independent review. All blockers and serious problems are fixed; the last round agreed to the release. The handlers of the reviewer are now in `workbench/routes/collection.php`.
- A new user followed only the README in a new Laravel application. This found that sessions in the database, the default of Laravel, stopped the check. It is fixed, and the README is clearer.

- v0.1.0 is released (2026-12-24). It was installed from GitHub with `^0.1` in a new Laravel application by following the README: the check failed for a naive handler and passed for a corrected one, and no rows were left.

- v0.1.1: `--only` runs one scenario, `-v` shows the time of each scenario, `--json` prints the result for CI (`docs/decisions/0006-json-output.md`). The tests pass on MySQL, PostgreSQL and SQLite, and the tests of each feature were seen to fail when it was removed. The command was also run by hand against the broken and the correct handler. An independent review was done and its findings were fixed.

## In progress

Nothing.

## Next

Collect feedback from the first users, then choose the next tasks of 0.2 in `docs/ROADMAP.md`.
