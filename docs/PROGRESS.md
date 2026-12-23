# Progress

## Done and checked

- Development environment in Docker, CI for PHP 8.3 to 8.5, Laravel 12 and 13, MySQL, PostgreSQL and SQLite.
- All five scenarios, Stripe, Cashier, the Spatie client and plain routes.
- Similar tools and five open projects were studied: `docs/decisions/0005-what-research-changed.md`.
- An independent review found 4 blockers and 8 serious problems. They are fixed and have tests. Its handlers are now in `workbench/routes/collection.php`.

## In progress

- Pull request #1 (`prototype`) is open and not merged.
- Second look at the fixes by the reviewer: asked for, no answer recorded yet.

## Next

1. Read the second review and fix blockers and serious findings.
2. Merge pull request #1 when CI is green, and check CI on `main`.
3. Let a new user follow only the README on a clean copy (package `dev-main` in a new Laravel application).
4. Check the date in `CHANGELOG.md`, tag v0.1.0, publish the release, and test the installation with `^0.1`.
5. Open the starter issues, set the description and topics of the repository.
