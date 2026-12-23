# Changelog

All notable changes are listed here. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-23

First prototype.

- `php artisan webhook:proof` and `WebhookProof::stripe(...)->assertSafe()`.
- Scenarios: duplicate delivery, same object with a new event id, concurrent duplicates, out of order, retry after failure.
- Signed Stripe events, Laravel Cashier, `spatie/laravel-webhook-client` and plain routes.
- Refuses to run outside `testing` and `local`, on databases that may be real, and with live Stripe keys.
- A page that explains how to fix each failure.

[Unreleased]: https://github.com/BazMaster/webhook-proof/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/BazMaster/webhook-proof/releases/tag/v0.1.0
