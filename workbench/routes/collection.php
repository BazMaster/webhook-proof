<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Workbench\App\Http\RememberingHandler;
use Workbench\App\Jobs\ChargeWalletJob;
use Workbench\App\Jobs\PayJob;
use Workbench\App\Models\Account;
use Workbench\App\Models\Order;
use Workbench\App\Support\PaymentRecorder;

$order = fn (): Order => Order::where('stripe_invoice', 'in_proof')->firstOrFail();
$paid = fn (Request $r): bool => $r->json('type') === 'invoice.paid';

// Small handlers with one idea each. Their names say if they are right or wrong.
$handlers = [
    // The order says if the work was done, but nothing is locked; balance is read and written back.
    'wrong-check-then-rmw' => function () use ($order): void {
        $o = $order();
        if ($o->status === 'paid') {
            return;
        }
        $o->update(['status' => 'paid', 'paid_at' => now()]);
        $a = Account::findOrFail($o->account_id);
        $a->balance += 2000;
        $a->save();
    },
    // The same in one transaction, still without a lock.
    'wrong-tx-rmw' => function () use ($order): void {
        DB::transaction(function () use ($order): void {
            $o = $order();
            if ($o->status === 'paid') {
                return;
            }
            $a = Account::findOrFail($o->account_id);
            $o->update(['status' => 'paid', 'paid_at' => now()]);
            $a->balance += 2000;
            $a->save();
        });
    },
    // Event ids are remembered without a unique index; balance is read and written back.
    'wrong-events-table-rmw' => function (Request $r): void {
        if (DB::table('processed_events')->where('stripe_id', $r->json('id'))->exists()) {
            return;
        }
        DB::transaction(function () use ($r): void {
            DB::table('processed_events')->insert(['stripe_id' => $r->json('id')]);
            $a = Account::firstOrFail();
            $a->balance += 2000;
            $a->save();
        });
    },
    // A lock protects only the first, unimportant write. The payment has a race.
    'wrong-partial-lock' => function () use ($order): void {
        DB::transaction(function (): void {
            $a = Account::lockForUpdate()->firstOrFail();
            DB::table('accounts')->where('id', $a->id)->update(['updated_at' => now()]);
        });
        $o = $order();
        if ($o->status === 'paid') {
            return;
        }
        usleep(20000);
        $o->update(['status' => 'paid', 'paid_at' => now()]);
        DB::table('accounts')->increment('balance', 2000);
    },
    'wrong-cache-has-put' => function (Request $r): void {
        if (Cache::has($r->json('id'))) {
            return;
        }
        DB::transaction(fn () => DB::table('accounts')->increment('balance', 2000));
        Cache::put($r->json('id'), true, 3600);
    },
    'wrong-cache-add-first' => function (Request $r): void {
        if (Cache::add($r->json('id'), true, 3600)) {
            DB::table('accounts')->increment('balance', 2000);
        }
    },
    'wrong-unique-swallowed' => function (): void {
        try {
            DB::table('payments')->insert(['id' => (string) Str::uuid(), 'invoice' => 'in_proof']);
        } catch (UniqueConstraintViolationException) {
        }
        DB::table('accounts')->increment('balance', 2000);
    },
    'wrong-unique-then-work' => function (Request $r): void {
        if (DB::table('inbox')->insertOrIgnore(['event_id' => $r->json('id')]) === 1) {
            DB::table('accounts')->increment('balance', 2000);
        }
    },
    'wrong-job-no-dedupe' => function (): void {
        PayJob::dispatch(false);
    },
    'wrong-after-response' => function (): void {
        PayJob::dispatchAfterResponse(false);
    },
    'wrong-swallow-all' => function (): void {
        try {
            PaymentRecorder::paid('in_proof', 2000);
        } catch (Throwable) {
        }
    },
    'wrong-late-status' => function (Request $r) use ($paid): void {
        DB::update('update orders set status = ? where stripe_payment_intent = ?', [$paid($r) ? 'paid' : 'refunded', 'pi_proof']);
    },
    'wrong-after-commit' => function () use ($order): void {
        DB::transaction(function () use ($order): void {
            $o = Order::lockForUpdate()->findOrFail($order()->id);
            if ($o->paid_at !== null) {
                return;
            }
            $o->update(['status' => 'paid', 'paid_at' => now()]);
            DB::afterCommit(fn () => DB::table('accounts')->increment('balance', 2000));
        });
    },
    // A one-day pass, extended without any check.
    'wrong-one-day-pass' => function (): void {
        $until = DB::table('orders')->value('paid_at');
        DB::table('orders')->update(['paid_at' => ($until === null ? now() : now()->parse($until))->addDay()]);
    },
    'wrong-mail-twice' => function (): void {
        Mail::raw('You were charged', fn ($m) => $m->to('customer@example.com'));
        DB::table('orders')->update(['status' => 'paid']);
    },
    'wrong-http-swallowed' => function (): void {
        DB::table('orders')->update(['status' => 'paid']);
        rescue(fn () => Http::post('https://example.com/charge'), report: false);
    },
    // Ends the script for a duplicate, as plain PHP examples do.
    'wrong-exit' => function (): void {
        if (DB::table('accounts')->value('balance') > 0) {
            http_response_code(200);
            exit;
        }
        DB::table('accounts')->increment('balance', 2000);
    },
    // Every request is logged first, so the first write is not the dangerous one.
    'wrong-log-first' => function (Request $r): void {
        DB::table('webhook_calls')->insert(['name' => 'stripe', 'url' => '/']);

        if (DB::table('processed_events')->where('stripe_id', $r->json('id'))->exists()) {
            return;
        }
        DB::transaction(function () use ($r): void {
            DB::table('processed_events')->insert(['stripe_id' => $r->json('id')]);
            $balance = DB::table('accounts')->value('balance');
            DB::table('accounts')->update(['balance' => $balance + 2000]);
        });
    },
    // The balance is read early, long before the first write.
    'wrong-many-reads' => function (Request $r): void {
        if (DB::table('processed_events')->where('stripe_id', $r->json('id'))->exists()) {
            return;
        }
        $balance = DB::table('accounts')->value('balance');
        foreach (range(1, 4) as $_) {
            DB::table('orders')->first();
        }
        DB::transaction(function () use ($r, $balance): void {
            DB::table('processed_events')->insert(['stripe_id' => $r->json('id')]);
            DB::table('accounts')->update(['balance' => $balance + 2000]);
        });
    },
    // The job saves the money before the mark "done". It is locked, so only a second try pays twice.
    'wrong-job-split' => function (): void {
        PayJob::dispatch(false, true);
    },
    'wrong-job-debit' => function (): void {
        ChargeWalletJob::dispatch(false);
    },

    // The event is remembered first and the job does the rest. The queue tries a failed job again.
    'correct-job-debit' => function (Request $r): void {
        if (DB::table('inbox')->insertOrIgnore(['event_id' => $r->json('id'), 'done_at' => now()]) === 1) {
            ChargeWalletJob::dispatch(true);
        }
    },
    'correct-short-cache-lock' => fn () => Cache::lock('in_proof', 5)->block(30, function (): void {
        DB::transaction(function (): void {
            if (DB::table('orders')->value('status') === 'paid') {
                return;
            }
            DB::table('processed_events')->insert(['stripe_id' => 'x']);
            DB::table('orders')->update(['status' => 'paid']);
            DB::table('accounts')->increment('balance', 2000);
        });
    }),
    // A stale copy gets an error, and the sender tries again.
    'correct-compare-and-swap' => fn () => DB::transaction(function (): void {
        $status = DB::table('orders')->value('status');
        if ($status === 'paid') {
            return;
        }
        abort_if(DB::table('orders')->where('status', $status)->update(['status' => 'paid']) === 0, 409);
        DB::table('accounts')->increment('balance', 2000);
    }),
    // Look without a lock, and again with it.
    'correct-double-check' => function (): void {
        if (DB::table('orders')->value('status') === 'paid') {
            return;
        }
        DB::transaction(function (): void {
            if (DB::table('orders')->lockForUpdate()->value('status') === 'paid') {
                return;
            }
            DB::table('orders')->update(['status' => 'paid']);
            DB::table('accounts')->increment('balance', 2000);
        });
    },
    'correct-conditional-update' => function () use ($order): void {
        DB::transaction(function () use ($order): void {
            $o = $order();
            if (Order::whereKey($o->id)->whereNull('paid_at')->update(['status' => 'paid', 'paid_at' => now()]) === 1) {
                Account::whereKey($o->account_id)->increment('balance', 2000);
            }
        });
    },
    'correct-insert-or-ignore-tx' => function (Request $r): void {
        DB::transaction(function () use ($r): void {
            if (DB::table('inbox')->insertOrIgnore(['event_id' => $r->json('id'), 'done_at' => now()]) === 1) {
                DB::table('accounts')->increment('balance', 2000);
            }
        });
    },
    'correct-unique-catch-tx' => function (): void {
        try {
            DB::transaction(function (): void {
                DB::table('payments')->insert(['id' => (string) Str::uuid(), 'invoice' => 'in_proof', 'payload' => json_encode(['at' => now(), 'n' => 1]), 'created_at' => now()]);
                DB::table('accounts')->increment('balance', 2000);
            });
        } catch (UniqueConstraintViolationException) {
        }
    },
    'correct-cache-lock' => function () use ($order): void {
        Cache::lock('in_proof', 30)->block(20, function () use ($order): void {
            DB::transaction(function () use ($order): void {
                $o = $order();
                if ($o->paid_at !== null) {
                    return;
                }
                $o->update(['status' => 'paid', 'paid_at' => now()]);
                Account::whereKey($o->account_id)->increment('balance', 2000);
            });
        });
    },
    'correct-soft-delete' => fn () => DB::transaction(function (): void {
        Order::lockForUpdate()->firstOrFail();
        DB::table('payments')->insertOrIgnore(['id' => (string) Str::uuid(), 'invoice' => 'in_proof', 'deleted_at' => now()]);
    }),
    // Stripe's advice: store the event once, answer fast, work in a queued job that is retried.
    'correct-inbox-and-queue' => function (Request $r): void {
        DB::transaction(function () use ($r): void {
            if (DB::table('inbox')->insertOrIgnore(['event_id' => $r->json('id')]) === 1) {
                PayJob::dispatch(true)->onConnection('database')->afterCommit();
            }
        });
    },
    'correct-rejects-old-events' => function (Request $r): void {
        abort_if(now()->getTimestamp() - $r->json('created') > 600, 400, 'Too old');
        PaymentRecorder::paid('in_proof', 2000);
    },
];

foreach ($handlers as $name => $handler) {
    Route::post("/collection/{$name}", $handler);
}
Route::post('/collection/wrong-remembers-account', RememberingHandler::class);
