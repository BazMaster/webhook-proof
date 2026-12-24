# Progress

## Done and checked

- Development environment in Docker, CI for PHP 8.3 to 8.5, Laravel 12 and 13, MySQL, PostgreSQL and SQLite.
- All five scenarios, Stripe, Cashier, the Spatie client and plain routes.
- Similar tools and five open projects were studied: `docs/decisions/0005-what-research-changed.md`.
- Three rounds of independent review. All blockers and serious problems are fixed and have tests. The handlers of the reviewer are now in `workbench/routes/collection.php`.
- A new user followed only the README in a new Laravel application. This found that sessions in the database, the default of Laravel, stopped the check. It is fixed, and the README is clearer.

## In progress

- Last look at the fixes, then the merge of pull request #1.

## Next

1. Release v0.1.0 and test the installation with `^0.1`.
2. Open the starter issues, set the description and topics of the repository.
