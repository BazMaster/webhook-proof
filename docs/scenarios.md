# Scenarios in detail

Every scenario starts from the same rows and an empty cache, delivers events through the whole application (middleware, signature check, controller, listeners, jobs), and compares the database with the expected result.

## The expected result

1. The event is delivered once. The database after it is the expected result.
2. Everything is restored, and the event is delivered again with a new event id and a clock that is one day ahead.
3. Columns that differ between these two runs are noise. If a column holds a time, later differences up to 36 hours are allowed, so "extended by one month twice" is still found. Other noisy columns are not compared.

If the handler refuses the event, changes nothing, or creates another number of rows the second time, the check stops with exit code 2.

New rows are compared by their content, because their ids are always new.

## Duplicate delivery

Deliver, deliver again, compare. If the data is right but the second answer is not 2xx, the result is "check this": the sender would try again for days.

## Same object, new event id

Two events with the same content and different ids. Extra rows in tables that look like logs are normal here. Any other difference is "check this", never a failure.

## Concurrent duplicates

Four processes start Laravel, connect to the database and wait. Then all of them handle the event at once, in two ways.

1. *Together.* Before write number N, each process waits until the others also reach write number N or finish. So all processes have done their checks before any of them writes.
2. *One by one.* One process is held before its second query, another one does all of its work, and then the first goes on. This is repeated for each query, or for 9 of them if there are more than 10. This finds `balance = balance + 20`, which gives the right total by accident when all processes read the balance together.

Each wait ends after two seconds. With a correct lock the others cannot arrive, the waiting ends, and the result is right.

If some processes answer with an error, for example because of a unique index, the event is delivered once more, as the sender would do.

Needs MySQL, MariaDB or PostgreSQL. SQLite allows one writer at a time and hides these errors.

## Out of order

The expected result is the state after all events in their normal order. The orders that are tried: all events backwards, each pair of neighbours swapped, and each earlier event repeated at the end. An event that gets an error response is delivered again after the others.

`given()` creates the state before the *first* of these events.

## Retry after failure

The handler is stopped before its first write, the event is delivered again until it is accepted (at most three times), and the result is compared. Then the same before the second write, and so on. Open transactions are rolled back, as a database does when a connection is lost.

If the stop happens inside a queued job, missing work is "check this", because a real queue may try the job again. Work that was done twice is a failure. A number counts as "done twice" if it moved further from its first value than expected.

If the handler answers 2xx although it was stopped, there is no second delivery, because a real sender would not make one.

## Tables

| Tables | Difference is |
|---|---|
| `jobs`, `failed_jobs`, `job_batches`, `cache`, `cache_locks`, `sessions`, `migrations`, `pulse_*`, `telescope_*`, `webhook_calls` of the Spatie client, and your `ignore` list | not reported |
| Names that look like logs: `*_log`, `*_logs`, `*_events`, `*_history`, `*audit*`, `*webhook*`, `activity*`, `notifications` | "check this" |
| All others | a failure |
