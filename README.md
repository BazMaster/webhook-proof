# Webhook Proof

Find out if your Laravel webhook handler charges customers twice. One command.

```
$ php artisan webhook:proof broken

  invoice.paid → /broken/webhook

  ✓ duplicate delivery         no extra changes
  ? same object, new event id  check this: accounts.balance: 2000 expected, got 4000
                               credits: 1 expected, 2 created
  ✗ concurrent duplicates      accounts.balance: 2000 expected, got 8000
                               credits: 1 expected, 4 created
                               processed_events: 1 expected, 4 created
  ✗ out of order               charge.refunded → invoice.paid:
                               orders.status: "refunded" expected, got "paid"
  ✗ retry after failure        stopped before "update orders":
                               accounts.balance: 2000 expected, got 0
                               credits: 1 expected, 0 created
                               orders.status: "paid" expected, got "pending"
                               orders.paid_at: "2026-12-23 21:21:58" expected, got null

  Not safe. Fix the failed scenarios and run the check again.
```

This is the output for [a handler that looks careful](workbench/app/Http/BrokenHandler.php): it remembers events, and a simple duplicate test passes. The link "How to fix" under each problem is left out here.

Payment services may send the same event twice, at the same moment, or in the wrong order. Normal tests send it once, so these errors are found in production: a customer is credited twice, or pays and gets nothing. Webhook Proof sends signed events to your real route in all of these ways and compares the database after each one. You write no assertions.

## Quick start

You need PHP 8.3+, Laravel 12 or 13, and a local MySQL or PostgreSQL database.

```bash
composer require --dev bazmaster/webhook-proof:^0.1
php artisan vendor:publish --tag=webhook-proof
# Describe your event in tests/webhook-proofs.php (see below), then:
php artisan webhook:proof stripe
```

Your handler needs a customer or an order to work with. Create it in `tests/webhook-proofs.php`:

```php
use App\Models\Order;
use App\Models\User;
use WebhookProof\WebhookProof;

WebhookProof::define('stripe', fn () => WebhookProof::stripe('invoice.paid')
    ->given(function (): array {
        $user = User::factory()->create(['stripe_id' => 'cus_proof']);
        Order::factory()->for($user)->create(['stripe_invoice' => 'in_proof', 'stripe_payment_intent' => 'pi_proof']);

        // Fields of the Stripe invoice in the event.
        return ['id' => 'in_proof', 'customer' => 'cus_proof', 'amount_paid' => 2000];
    })
    ->followedBy('charge.refunded', ['payment_intent' => 'pi_proof'])
);
```

The names of models and columns are examples; use your own. `given()` returns the fields of the checked event. Other events get their fields as the second argument. Make sure that every event can find its row: if the refund does not find the order and your handler ignores that, "out of order" has nothing to compare and passes. All fields that you do not set have invented values: `cus_proof`, `in_proof`, `sub_proof`, `pi_proof`, `ch_proof`, `cs_test_proof`, and 2000 for the amount.

All rows are put back after the check.

Tried it? [Tell me what happened](https://github.com/BazMaster/webhook-proof/issues/9). One line is enough, also if you stopped at the first step.

## In a test

```php
use App\Models\Order;
use App\Models\User;
use WebhookProof\WebhookProof;

public function test_an_invoice_is_credited_once(): void
{
    WebhookProof::stripe('invoice.paid')
        ->given(function (): array {
            $user = User::factory()->create(['stripe_id' => 'cus_proof']);
            Order::factory()->for($user)->create(['stripe_invoice' => 'in_proof']);

            return ['id' => 'in_proof', 'customer' => 'cus_proof'];
        })
        ->assertSafe();
}
```

The `phpunit.xml` of a new Laravel application uses SQLite in memory. Set `DB_CONNECTION` and `DB_DATABASE` there to a MySQL or PostgreSQL test database.

The concurrent scenario uses other PHP processes, and they cannot see rows inside an open transaction. Use `DatabaseTruncation` instead of `RefreshDatabase` in such a test, or skip the scenario with `->withoutConcurrency()`. Without one of these the assertion fails, because a scenario that did not run is not a pass.

## What is checked

| Scenario | What happens |
|---|---|
| duplicate delivery | The same event arrives twice |
| same object, new event id | Two events with different ids describe one invoice |
| concurrent duplicates | 4 PHP processes handle the same event at the same moment. They are held at the dangerous places, so finding a race does not depend on luck |
| out of order | Events arrive in other orders, and an old one is repeated at the end. Needs a second event: `->followedBy()` or `->precededBy()` |
| retry after failure | The handler is stopped before each of its writes in turn, and the event is delivered again |

The expected result is learned from normal deliveries. Your handler runs twice from the same start, the second time with a clock that is one day ahead. Columns that differ (ids, random tokens) are not compared; the report lists them, except for ids. Times may differ by up to 36 hours.

| Sign | Meaning | Exit code |
|---|---|---|
| `✓` | No difference was found | 0 |
| `✗` | The result is wrong | 1 |
| `?` | Check this: only you can say if it is wrong, for example a second row in a log table | 0, or 1 with `--strict` |
| `-` | Not needed for this handler, skipped by you, or not checked. The text says which | 0 or 2 |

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
| `only('out of order')` | Run one scenario |

Options of the command:

| Option | Purpose |
|---|---|
| `--only="out of order"` | Run one scenario while you fix it. The names are in the table above. If it has nothing to do, the exit code is 2 |
| `-v` | Show the running scenario and how long each one took |
| `--json` | Print the result as JSON |
| `--strict` | Treat "check this" as a failure |
| `--without-concurrency` | Skip the scenario that needs MySQL or PostgreSQL |
| `--event=charge.refunded` | The Stripe event, if you have no definition |
| `--url=/stripe/webhook` | The route, if it cannot be guessed |

Settings: `config/webhook-proof.php`.

## JSON for CI

`php artisan webhook:proof stripe --json` prints one JSON object. The exit codes are the same. This example is shortened to one result:

```json
{
    "version": 1,
    "check": "stripe",
    "title": "invoice.paid → /stripe/webhook",
    "outcome": "failed",
    "strict": false,
    "error": null,
    "results": [
        {
            "name": "duplicate delivery",
            "status": "fail",
            "messages": ["credits: 1 expected, 2 created"],
            "how_to_fix": "https://github.com/BazMaster/webhook-proof/blob/main/docs/fixes.md#duplicate-delivery",
            "seconds": 0.041
        }
    ],
    "not_compared": []
}
```

- `outcome`: `passed` (exit code 0), `failed` (1) or `not_proven` (2).
- `status`: `pass`, `fail`, `check`, `not_needed`, `skipped` (by you) or `not_checked`.
- `error`: why the check could not be done. Then `title` is `null` and `results` is empty. If only one scenario could not run, `error` is `null` and the reason is in the result with the status `not_checked`.
- `results`: the five scenarios, and sometimes `other databases` or `changing numbers`. `seconds` and `how_to_fix` can be `null`.
- `not_compared`: columns with a new value every time.

All keys are always there. New keys, statuses and result names may be added; `version` changes if a key is renamed, removed or gets another meaning. The texts in `messages` and `error` may change at any time, so do not compare them. Text from `echo` and `dump()` in your code is dropped, but not text written directly to `STDOUT` or printed after your code closed all output buffers. If the process is stopped in the middle, for example by `exit()` in a handler, there is no JSON and the exit code is not 0.

## Is it safe to run?

The command changes your database and then restores the rows, so it refuses to run when in doubt:

- only in the `testing` and `local` environments;
- only on database hosts that are known to be local. Others must be added to `allowed_hosts`;
- never if the name of the database or host looks like production or staging;
- never if a live Stripe key is configured.

During a check, jobs run at once, mail and sessions stay in memory, and requests made with the Stripe SDK or the Laravel HTTP client are blocked. This also applies to `given()`. Your signing secret is replaced with an invented one.

A small test database is best: create `.env.testing` with its own `DB_DATABASE`, run `php artisan migrate --env=testing`, and then `php artisan webhook:proof stripe --env=testing`. Without this file Laravel uses `.env`. Do not use the application or a queue worker on the same database during the check, because their changes would be undone. The rows are also restored after `exit()` in a handler, and after Ctrl+C or `kill` if PHP has the `pcntl` extension (Linux and macOS). After `kill -9`, or Ctrl+C on Windows, test rows stay in the database.

## Limitations

- **A green result does not prove that your handler is safe.** It means that these scenarios, with this event and these rows, showed no error.
- Only the default database connection is compared and restored. Writes to other databases are reported as "check this", and their rows stay.
- Mail sent twice is not reported. Files, Redis data outside the Laravel cache, raw PDO queries (also after `setPdo()`), and requests made with other HTTP clients are not seen or blocked.
- Auto-increment counters are not put back, and small keys of the check stay in a Redis cache.
- A failure is an exception before a write, not a killed process. Code in `finally` still runs.
- Queued jobs run inside the request. The retries and delays of a real queue are not imitated, so work that is missing after a stop inside a queued job is "check this", not a failure.
- The concurrent scenario holds a process before up to 9 of its queries. In a handler with more than 10 queries, a race between two of the others can be missed. So can a race that needs three or more processes in a special order.
- The example Stripe events are short and invented. They have the usual fields, not all fields.
- Columns with random values are not compared, so an error in them is not found. A time that is wrong by less than 36 hours is not found either, such as a one-day pass that is extended twice.
- Every table is read into memory, up to 10 000 rows per table.
- Routes, fakes and settings that exist only inside a test are unknown to the other processes, so the concurrent scenario cannot use them.
- Stripe is the only payment service with built-in events.

## More

- [How to fix](docs/fixes.md) · [Scenarios in detail](docs/scenarios.md) · [Roadmap](docs/ROADMAP.md) · [Changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md) · [Security](SECURITY.md)

MIT license. This project is not connected with Stripe or Laravel.
