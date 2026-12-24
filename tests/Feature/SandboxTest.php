<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Feature;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Stripe\StripeClient;
use WebhookProof\Exceptions\CannotProve;
use WebhookProof\Exceptions\UnsafeEnvironment;
use WebhookProof\Report\Status;
use WebhookProof\Tests\TestCase;

/**
 * Side effects outside the compared database.
 */
final class SandboxTest extends TestCase
{
    public function test_queued_jobs_run_at_once_on_every_connection(): void
    {
        config(['queue.default' => 'database']);

        $result = $this->resultOf($this->checkHandler(function (): void {
            AddCredit::dispatch()->onConnection('redis');
        }), 'duplicate delivery');

        $this->assertContains('accounts.balance: 100 expected, got 200', $result->messages);
    }

    public function test_a_job_sent_after_the_response_runs_once_per_delivery(): void
    {
        $handler = function (): void {
            if (Cache::add('done', true)) {
                AddCredit::dispatchAfterResponse();
            }
        };

        $report = $this->checkHandler($handler)->run();
        $this->assertSame(Status::Pass, $report->results['duplicate delivery']->status);
        $this->assertArrayNotHasKey('changing numbers', $report->results);
    }

    public function test_the_cache_is_empty_in_every_scenario_and_restored_later(): void
    {
        Cache::put('done', 'value of the application');

        $report = $this->checkHandler(function (): void {
            if (Cache::add('done', true)) {
                DB::table('accounts')->increment('balance', 100);
            }
        })->run();

        $this->assertArrayNotHasKey('changing numbers', $report->results);

        $this->assertSame('value of the application', Cache::get('done'));
    }

    public function test_the_stripe_api_is_never_called(): void
    {
        $this->expectException(CannotProve::class);
        $this->expectExceptionMessage("->stripeAnswers(['GET /v1/subscriptions/sub_proof' => [...]])");

        $this->checkHandler(function (): void {
            try {
                (new StripeClient('sk_test_invented'))->subscriptions->retrieve('sub_proof');
            } catch (\Throwable) {
                // Even a handler that hides the problem cannot be checked.
            }

            DB::table('orders')->update(['status' => 'paid']);
        })->run();
    }

    public function test_a_second_charge_through_the_stripe_api_is_an_error(): void
    {
        $charge = fn (array $options) => function () use ($options): void {
            (new StripeClient('sk_test_invented'))->charges->create(['amount' => 100, 'currency' => 'usd'], $options);
        };
        $answers = ['POST /v1/charges' => ['id' => 'ch_1', 'object' => 'charge']];

        $result = $this->resultOf($this->checkHandler($charge([]))->stripeAnswers($answers), 'duplicate delivery');
        $this->assertSame(['Stripe API POST /v1/charges: 1 expected, 2 sent'], $result->messages);

        // Stripe itself ignores the second call with the same key.
        $result = $this->resultOf(
            $this->checkHandler($charge(['idempotency_key' => 'order-1']))->stripeAnswers($answers),
            'duplicate delivery',
        );
        $this->assertSame(Status::Pass, $result->status);
    }

    public function test_other_http_requests_are_blocked(): void
    {
        $this->expectException(CannotProve::class);

        $this->checkHandler(function (): void {
            Http::post('https://example.com/charge');
        })->run();
    }

    public function test_mail_is_not_sent_and_settings_are_put_back(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.invalid']);

        $this->checkHandler(function (): void {
            Mail::raw('Thank you', fn ($message) => $message->to('customer@example.com'));
            DB::table('orders')->update(['status' => 'paid']);
        })->assertSafe();

        $this->assertSame('smtp.invalid', config('mail.mailers.smtp.host'));
        $this->assertSame('whsec_invented_secret_of_the_application', config('services.stripe.webhook_secret'));
    }

    public function test_a_second_connection_to_a_doubtful_database_is_refused_during_the_check(): void
    {
        config(['database.connections.billing' => ['driver' => 'mysql', 'host' => 'db.example.com', 'database' => 'billing']]);

        $this->expectException(UnsafeEnvironment::class);

        $this->checkHandler(function (): void {
            DB::connection('billing')->table('charges')->insert(['amount' => 1]);
        })->run();
    }

    public function test_an_open_transaction_of_a_crashed_handler_is_cancelled(): void
    {
        $this->checkHandler(function (): void {
            DB::beginTransaction();
            DB::table('accounts')->update(['balance' => 100]);
            DB::table('orders')->update(['status' => 'paid']);
            DB::commit();
        })->assertSafe();

        $this->assertSame(0, DB::transactionLevel());
    }
}

final class AddCredit implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
        DB::table('accounts')->increment('balance', 100);
    }
}
