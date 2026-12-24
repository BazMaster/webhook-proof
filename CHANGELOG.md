# Changelog

All notable changes are listed here. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.1] - 2026-12-24

### Added

- `--only="out of order"` and `->only('out of order')` run one scenario. If it has nothing to do, the exit code is 2.
- `-v` shows how long each scenario took.
- `--json` prints the result as JSON for CI. The format is described in the README.

### Changed

- The report writes "not needed:" before the reason of a scenario that was not needed or was skipped.

### Fixed

- `exit()` in the definitions file ended the command with exit code 0. Now it is 2.
- A handler that closes the output buffer stopped the check.

## [0.1.0] - 2026-12-24

First prototype.

- `php artisan webhook:proof` and `WebhookProof::stripe(...)->assertSafe()`.
- Scenarios: duplicate delivery, same object with a new event id, concurrent duplicates, out of order, retry after failure.
- Signed Stripe events, Laravel Cashier, `spatie/laravel-webhook-client` and plain routes.
- Refuses to run outside `testing` and `local`, on databases that may be real, and with live Stripe keys.
- A page that explains how to fix each failure.

[Unreleased]: https://github.com/BazMaster/webhook-proof/compare/v0.1.1...HEAD
[0.1.1]: https://github.com/BazMaster/webhook-proof/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/BazMaster/webhook-proof/releases/tag/v0.1.0
