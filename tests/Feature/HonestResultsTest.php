<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;
use WebhookProof\Exceptions\CannotProve;
use WebhookProof\Exceptions\UnsafeEnvironment;
use WebhookProof\Report\Status;
use WebhookProof\Tests\TestCase;
use WebhookProof\WebhookProof;

/**
 * A check that proved nothing must never look like a pass, and normal
 * behaviour must not look like an error.
 */
final class HonestResultsTest extends TestCase
{
    public function test_a_handler_that_changes_nothing_is_not_a_pass(): void
    {
        $this->expectException(CannotProve::class);
        $this->expectExceptionMessage('changed nothing');

        $this->checkHandler(fn () => response()->noContent())->run();
    }

    public function test_a_rejected_event_is_not_a_pass(): void
    {
        $this->expectException(CannotProve::class);
        $this->expectExceptionMessage('HTTP 500, RuntimeException: No such plan');

        $this->checkHandler(fn () => throw new RuntimeException('No such plan'))->run();
    }

    public function test_an_unknown_route_is_not_a_pass(): void
    {
        $this->expectException(CannotProve::class);

        WebhookProof::stripe('invoice.paid')->at('/no/such/route')->run();
    }

    public function test_an_assertion_fails_when_concurrency_could_not_be_checked(): void
    {
        DB::beginTransaction();

        try {
            $this->check('/correct/webhook')->assertSafe();
        } catch (AssertionFailedError $error) {
            $this->assertStringContainsString('->withoutConcurrency()', $error->getMessage());

            return;
        } finally {
            DB::rollBack();
        }

        $this->fail('The check passed, although one scenario did not run.');
    }

    public function test_it_refuses_to_run_in_production_before_it_touches_the_database(): void
    {
        $this->app['env'] = 'production';
        $called = false;

        try {
            $this->check('/correct/webhook')->given(function () use (&$called): void {
                $called = true;
            })->run();
            $this->fail('It ran in production.');
        } catch (UnsafeEnvironment) {
            $this->assertFalse($called);
        }
    }

    public function test_times_and_random_values_are_not_errors(): void
    {
        Schema::create('receipts', function ($table): void {
            $table->uuid('id')->primary();
            $table->string('token');
            $table->timestamp('sent_at');
            $table->integer('sent_at_unix');
        });

        try {
            $proof = $this->checkHandler(function () {
                DB::table('receipts')->delete();
                DB::table('receipts')->insert([
                    'id' => (string) Str::uuid(), 'token' => Str::random(), 'sent_at' => now(), 'sent_at_unix' => time(),
                ]);
            });

            $this->assertSame(Status::Pass, $this->resultOf($proof, 'duplicate delivery')->status);
        } finally {
            Schema::drop('receipts');
        }
    }

    public function test_a_period_that_is_extended_twice_is_an_error(): void
    {
        $proof = $this->checkHandler(function (): void {
            $paidUntil = DB::table('orders')->value('paid_at');
            DB::table('orders')->update(['paid_at' => ($paidUntil === null ? now() : now()->parse($paidUntil))->addMonth()]);
        });

        $result = $this->resultOf($proof, 'duplicate delivery');

        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringStartsWith('orders.paid_at:', $result->messages[0]);
    }

    public function test_extra_rows_in_a_log_table_are_a_question_and_can_be_ignored(): void
    {
        $handler = function (Request $request): void {
            DB::table('processed_events')->insert(['stripe_id' => 'x']);
            DB::table('orders')->update(['status' => 'paid']);
        };

        // The name "processed_events" looks like a log, but only the user can know.
        $this->assertSame(Status::Check, $this->resultOf($this->checkHandler($handler), 'duplicate delivery')->status);
        $this->checkHandler($handler)->assertSafe();
        $this->assertSame(
            Status::Pass,
            $this->resultOf($this->checkHandler($handler)->ignoreTables('processed_events'), 'duplicate delivery')->status,
        );

        $this->expectException(AssertionFailedError::class);
        $this->checkHandler($handler)->strict()->assertSafe();
    }

    public function test_a_failure_that_is_hidden_behind_a_200_response_is_an_error(): void
    {
        $proof = $this->checkHandler(function () {
            try {
                DB::table('orders')->update(['status' => 'paid']);
            } catch (\Throwable) {
                // Stripe never learns about the problem.
            }

            return response()->noContent();
        });

        $result = $this->resultOf($proof, 'retry after failure');

        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('answered 2xx', $result->messages[0]);
    }

    public function test_a_duplicate_that_is_refused_forever_is_a_question(): void
    {
        $proof = $this->checkHandler(function () {
            abort_if(DB::table('orders')->value('status') === 'paid', 409);
            DB::table('orders')->update(['status' => 'paid']);

            return response()->noContent();
        });

        $this->assertSame(Status::Check, $this->resultOf($proof, 'duplicate delivery')->status);
    }

    public function test_every_request_starts_with_a_new_session(): void
    {
        // The default of a new Laravel application. This database has no such table.
        config(['session.driver' => 'database']);
        Route::post('/test/session', function (): void {
            if (! session()->has('done')) {
                session(['done' => true]);
                DB::table('accounts')->increment('balance', 2000);
            }
        })->middleware(StartSession::class);

        $report = $this->check('/test/session')->withoutConcurrency()->run();

        $this->assertSame(Status::Fail, $report->results['duplicate delivery']->status, $report->toText());
        $this->assertSame('database', config('session.driver'));
    }

    public function test_an_ignored_table_may_get_a_different_number_of_rows(): void
    {
        $requests = 0;

        $this->checkHandler(function () use (&$requests): void {
            $requests++;

            foreach (range(1, $requests) as $_) {
                DB::table('webhook_calls')->insert(['name' => 'log', 'url' => '/']);
            }

            DB::table('orders')->update(['status' => 'paid']);
        })->ignoreTables('webhook_calls')->assertSafe();
    }
}
