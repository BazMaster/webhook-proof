# How to fix

Each section explains one line of the report: what happened, why it matters and what to change.

The short answer for most handlers is one pattern: **lock the row, look if the work is done, do the work, all in one transaction.**

```php
DB::transaction(function () use ($invoiceId, $amount) {
    $order = Order::where('stripe_invoice', $invoiceId)->lockForUpdate()->firstOrFail();

    if ($order->paid_at !== null) {
        return; // Already done.
    }

    $order->update(['paid_at' => now(), 'status' => 'paid']);
    $order->account->credits()->create(['order_id' => $order->id, 'amount' => $amount]);
});
```

If you keep a balance, change it with `$user->increment('balance', $amount)`. `$user->balance += $amount` can lose the payment of another order that is handled at the same time.

A complete handler of this kind is in [`PaymentRecorder.php`](../workbench/app/Support/PaymentRecorder.php). A wrong one that looks careful is in [`BrokenHandler.php`](../workbench/app/Http/BrokenHandler.php).

## Duplicate delivery

**What happened.** The same event arrived twice, one after the other, and the second one changed the data again.

**Why it matters.** Payment services promise to deliver an event *at least* once. If your answer is slow or gets lost, the event comes again. [Stripe says so](https://docs.stripe.com/webhooks#handle-duplicate-events).

**What to do.** Before the work, look if it was already done. The best place to look is the thing itself: `paid_at` on the order, or a credit that belongs to this invoice. Set values instead of adding to them where you can.

If the line says that a repeated event got an error response, answer with 2xx instead. The work is done, and an error only makes the sender try again.

## Same object, new event id

**What happened.** Two events with different ids described the same invoice, and both had an effect.

**Why it matters.** A list of processed event ids does not help here. [Stripe says](https://docs.stripe.com/webhooks#handle-duplicate-events) that two separate events can be made for the same thing, and advises to compare the id of the object together with the event type.

**What to do.** Remember the id of the object, not only of the event: `unique(['stripe_invoice'])` on the credits table.

This line is a question and not a failure, because for some events a second effect is right. If that is your case, no change is needed.

## Concurrent duplicates

**What happened.** The same event arrived in several processes at once. All of them saw that it was new, and all of them did the work.

**Why it matters.** `if (! exists()) { create(); }` is two steps. Another process can do the first step in between. A test that sends events one after another can never show this.

**What to do.** Let the database decide who is first. Choose one:

- lock the row that the event is about with `lockForUpdate()` inside a transaction, and check after the lock;
- add a unique index and insert first, in the same transaction as the work. `insertOrIgnore()` returns 0 for a duplicate;
- change the row only if it is still in the old state, and continue only if one row was changed:
  `Order::whereKey($id)->whereNull('paid_at')->update(['paid_at' => now()]) === 1`.

`firstOrCreate()` helps only together with a unique index. `Cache::lock()` helps if all servers share the cache, but the check must still happen after the lock is taken.

## Out of order

**What happened.** The events arrived in another order than they happened, and the final data is different.

**Why it matters.** [Stripe does not promise the order](https://docs.stripe.com/webhooks#event-ordering). A late `invoice.paid` can turn a refunded order back into a paid one, or a late `customer.subscription.updated` can bring a cancelled subscription back.

**What to do.** Choose one:

- allow only sensible changes of the status: `pending → paid → refunded`, never back;
- store the `created` time of the last event, and skip older ones;
- do not trust the event, and ask the API for the current state of the object;
- if an earlier event is really needed first, answer with an error. The sender will try again later.

The report shows the order that gave the wrong result. A repeated old event at the end, such as `paid → refunded → paid`, is tested too.

## Retry after failure

**What happened.** The handler stopped halfway, as in a crash or a lost connection. The event was delivered again, and the result is still wrong. The report names the write before which the handler was stopped.

There are three typical cases.

**The effect happened twice.** The work was saved, but the mark "done" was not. Put both in one `DB::transaction()`.

**The effect never happened.** The event was marked as processed first, then the work failed, and the retry was skipped. The customer paid and got nothing. Put both in one transaction, or set the mark last.

**The handler answered 2xx after a failure.** A `try/catch` hid the error, so the sender thinks that all is well. Let the exception go through, or answer with a 5xx.

A call to another service cannot be rolled back with a transaction. Give it an [idempotency key](https://docs.stripe.com/api/idempotent_requests) made from the id of the object, so that a repeated call does nothing.

## Other databases

**What happened.** The handler, or `given()`, also writes to another database. Webhook Proof compares and restores only the default one, so the new rows are still there.

**What to do.** Check that database by hand and remove the rows. A transaction on one connection does not cover another one, so a crash between them can leave half of the work.

## Changing numbers

**What happened.** The same event was handled twice from the same start, and a number in an existing row was different each time. Webhook Proof cannot say which one is right, so it does not compare this column.

**Why it matters.** If the column is a balance or a counter, the handler may depend on something that is kept between requests, such as a static property or a file.

**What to do.** Find out why the number changes. If it is random on purpose, add the column to `ignoreColumns()`.

## The check itself could not run

These messages mean that nothing was proven. They are not a statement about your handler.

| Message | What to do |
|---|---|
| changed nothing in the database | The handler did not find its customer or order. Create the rows in `given()` and return the matching ids |
| was not accepted: HTTP 400, 401 or 403 | Add the config key of your signing secret to `secret_config_keys` |
| was not accepted: HTTP 404 | The route is wrong, or the handler did not find its order. Create the rows in `given()` and give each event the matching ids: `->followedBy('charge.refunded', ['payment_intent' => 'pi_proof'])` |
| was not accepted: HTTP 419 | Exclude the route from CSRF protection |
| called the Stripe API | Give an example answer with `stripeAnswers()` |
| sent a request to another service | Fake the service with `Http::fake()` in `given()`. Other processes do not know this fake, so also use `withoutConcurrency()` |
| The PHP process was ended | Return a response instead of calling `exit()` or `die()` |
| needs MySQL or PostgreSQL | Run the check on a real database, or accept the gap with `withoutConcurrency()` |
| other processes cannot see rows of an open transaction | Use `DatabaseTruncation` or `DatabaseMigrations` instead of `RefreshDatabase` in this test |
| not known to be local | If the server holds only test data, add it to `allowed_hosts` |
| does not do the same thing every time | The handler creates a random number of rows. If the table does not matter, add it to `ignoreTables()` |
