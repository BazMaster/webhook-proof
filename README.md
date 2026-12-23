# Webhook Proof

Find out if your Laravel webhook handler charges customers twice. One command.

```
$ php artisan webhook:proof stripe

  invoice.paid → /stripe/webhook

  ✓ duplicate delivery         no extra changes
  ✓ same object, new event id  no extra changes
  ✗ concurrent duplicates      accounts.balance: 2000 expected, got 8000
                               credits: 1 expected, 4 created
                               How to fix: …/docs/fixes.md#concurrent-duplicates
  ✗ out of order               charge.refunded → invoice.paid:
                               orders.status: "refunded" expected, got "paid"
                               How to fix: …/docs/fixes.md#out-of-order
  ✗ retry after failure        stopped before "update orders":
                               credits: 1 expected, 0 created
                               How to fix: …/docs/fixes.md#retry-after-failure

  Not safe. Fix the failed scenarios and run the check again.
```

Payment services may send the same event twice, at the same moment, or in the wrong order. Normal tests send it once, so these errors are found in production: a customer is credited twice, or pays and gets nothing. Webhook Proof sends signed events to your real route in all of these ways and compares the database after each one. You write no assertions.

## Quick start

You need PHP 8.3+, Laravel 12 or 13, and a local MySQL or PostgreSQL database.

```bash
composer config repositories.webhook-proof vcs https://github.com/BazMaster/webhook-proof
composer require --dev bazmaster/webhook-proof:^0.1
php artisan vendor:publish --tag=webhook-proof
# Describe your event in tests/webhook-proofs.php (see below), then:
php artisan webhook:proof stripe
```

Your handler needs a customer or an order to work with. Create it in `tests/webhook-proofs.php`:

```php
WebhookProof::define('stripe', fn () => WebhookProof::stripe('invoice.paid')
    ->given(function (): array {
        $user = User::factory()->create(['stripe_id' => 'cus_proof']);
        Order::factory()->for($user)->create(['stripe_invoice' => 'in_proof']);

        // Fields of the Stripe invoice in the event.
        return ['id' => 'in_proof', 'customer' => 'cus_proof', 'amount_paid' => 2000];
    })
    ->followedBy('charge.refunded')
);
```

All rows are put back after the check.

## In a test

```php
use WebhookProof\WebhookProof;

public function test_an_invoice_is_credited_once(): void
{
    WebhookProof::stripe('invoice.paid')
        ->given(fn () => ['customer' => User::factory()->create(['stripe_id' => 'cus_proof'])->stripe_id])
        ->assertSafe();
}
```

The concurrent scenario uses other PHP processes, and they cannot see rows inside an open transaction. Use `DatabaseTruncation` instead of `RefreshDatabase` in such a test, or skip the scenario with `->withoutConcurrency()`. Without one of these the assertion fails, because a scenario that did not run is not a pass.

## What is checked

| Scenario | What happens |
|---|---|
| duplicate delivery | The same event arrives twice |
| same object, new event id | Two events with different ids describe one invoice |
| concurrent duplicates | 4 PHP processes handle the same event at the same moment. They wait for each other before each write, so a race does not depend on luck |
| out of order | Events arrive in other orders, and an old one is repeated at the end. Needs a second event: `->followedBy()` or `->precededBy()` |
| retry after failure | The handler is stopped before each of its writes in turn, and the event is delivered again |

The expected result is learned from normal deliveries. Your handler runs twice from the same start, the second time with a clock that is one day ahead. Columns that differ (ids, random tokens) are not compared, and times may differ a little.

| Sign | Meaning | Exit code |
|---|---|---|
| `✓` | No difference was found | 0 |
| `✗` | The result is wrong | 1 |
| `?` | Check this: only you can say if it is wrong, for example a second row in a log table | 0, or 1 with `--strict` |
| `-` | Not needed for this handler, or not checked. The text says which | 0 or 2 |

Exit code 2 also means that the check itself could not be done. For example, the handler refused the event or changed nothing.

Every failure has a section in [How to fix](docs/fixes.md).

## What works

- Your own Stripe route, with the signature check of `stripe/stripe-php`.
- Laravel Cashier, including listeners of `WebhookReceived` and `WebhookHandled`.
- `spatie/laravel-webhook-client`.
- A signing secret in the configuration is replaced automatically. If yours is in the database, store `WebhookProof\Providers\Stripe::TEST_SECRET` there in `given()`.
- Any other route: `WebhookProof::route('/webhooks/pay', 'payment.done', example: [...], sign: fn (string $body) => ['X-Signature' => ...], idKey: 'id')`.

Useful methods:

| Method | Purpose |
|---|---|
| `at('/stripe/webhook')` | The route, if it cannot be guessed |
| `with(['amount_paid' => 500])` | Change the example event |
| `stripeAnswers(['GET /v1/subscriptions/sub_1' => [...]])` | Answers for a handler that calls the Stripe API. A repeated `POST` without the same idempotency key is reported |
| `ignoreTables('audit_*')`, `ignoreColumns('users.last_seen')` | Things that do not matter |
| `strict()` | Treat "check this" as a failure |

Options of the command: `--event`, `--url`, `--without-concurrency`, `--strict`. Settings: `config/webhook-proof.php`.

## Is it safe to run?

The command changes your database and then restores it, so it refuses to run when in doubt:

- only in the `testing` and `local` environments;
- only on database hosts that are known to be local. Others must be added to `allowed_hosts`;
- never if the name of the database or host looks like production or staging;
- never if a live Stripe key is configured.

During a check, jobs run at once, mail stays in memory, and requests made with the Stripe SDK or the Laravel HTTP client are blocked. Your signing secret is replaced with an invented one.

A small test database is best: `php artisan webhook:proof stripe --env=testing`. Do not use the application or a queue worker on the same database during the check, because their changes would be undone. If the process is killed in the middle, test rows stay in the database.

## Limitations

- **A green result does not prove that your handler is safe.** It means that these scenarios, with this event and these rows, showed no error.
- Only the default database connection is compared. Writes to others are reported as "check this". Files, Redis data outside the Laravel cache, and calls made with other HTTP clients are not seen or blocked.
- A failure is an exception before a write, not a killed process. Code in `finally` still runs.
- Queued jobs run inside the request. The retries and delays of a real queue are not imitated.
- The example Stripe events are short and invented. They have the usual fields, not all fields.
- Columns with random values are not compared, so an error in them is not found.
- Every table is read into memory, up to 10 000 rows per table.
- Handlers that build a class or a route only inside a test cannot run in other processes.
- Stripe is the only payment service with built-in events.

## More

- [How to fix](docs/fixes.md) · [Scenarios in detail](docs/scenarios.md) · [Roadmap](docs/ROADMAP.md) · [Changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md) · [Security](SECURITY.md)

MIT license. This project is not connected with Stripe or Laravel.
