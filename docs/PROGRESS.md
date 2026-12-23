# Progress

## Done and checked

- Development environment in Docker, CI for PHP 8.3 to 8.5, Laravel 12 and 13, MySQL, PostgreSQL and SQLite.
- All five scenarios, Stripe, Cashier, the Spatie client and plain routes.
- Similar tools and five open projects were studied: `docs/decisions/0005-what-research-changed.md`.
- An independent review found 4 blockers and 8 serious problems. They are fixed and have tests. Its handlers are now in `workbench/routes/collection.php`.

## In progress

- Pull request #1 (`prototype`) is open and not merged.
- The second review says no to a release: 2 blockers (a changed connection after `DB::reconnect()` is not checked again; Ctrl+C can leave rows) and 4 serious findings (two missed races, a false alarm for short cache locks, an endless restore with some triggers, a hidden double credit in jobs).

## Next

1. Fix these findings with tests, and ask for a third look.
2. Merge pull request #1 when CI is green, and check CI on `main`.
3. Let a new user follow only the README on a clean copy (package `dev-main` in a new Laravel application).
4. Check the date in `CHANGELOG.md`, tag v0.1.0, publish the release, and test the installation with `^0.1`.
5. Open the starter issues, set the description and topics of the repository.
