<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Feature;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Symfony\Component\Process\Process;
use WebhookProof\Exceptions\CannotProve;
use WebhookProof\Exceptions\UnsafeEnvironment;
use WebhookProof\Report\Status;
use WebhookProof\Sandbox\FakeStripeApi;
use WebhookProof\Tests\TestCase;

/**
 * The check must never touch other data, and must clean up after itself.
 */
final class SafetyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Two more connections to a file. The name of one of them looks like production.
        foreach (['second' => 'second', 'refused' => 'shop_production'] as $connection => $name) {
            $file = sys_get_temp_dir()."/{$name}.sqlite";
            file_put_contents($file, '');
            config(["database.connections.{$connection}" => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
            DB::connection($connection)->statement('create table charges (amount int)');
            DB::purge($connection);
        }
    }

    #[DataProvider('hiddenUses')]
    public function test_nothing_is_written_to_a_refused_database(bool $inGiven, Closure $use): void
    {
        $proof = $this->checkHandler(function () use ($inGiven, $use): void {
            DB::table('orders')->update(['status' => 'paid']);
            $inGiven || $use();
        });

        if ($inGiven) {
            $proof->given(function () use ($use): array {
                $use();

                return $this->order();
            });
        }

        try {
            $proof->run();
            $this->fail('The check did not stop.');
        } catch (UnsafeEnvironment $exception) {
            $this->assertStringContainsString('shop_production', $exception->getMessage());
        }

        $this->assertSame(0, DB::connection('refused')->table('charges')->count());
    }

    /** @return iterable<string, array{bool, Closure}> */
    public static function hiddenUses(): iterable
    {
        $write = fn () => DB::connection('refused')->table('charges')->insert(['amount' => 1]);

        yield 'the handler hides the error and tries again' => [false, function () use ($write): void {
            rescue($write, report: false);
            rescue($write, report: false);
        }];
        yield 'a tenant connection is led to another database' => [false, function (): void {
            $settings = config('database.connections');
            config(['database.connections.second' => $settings['second']]);
            DB::connection('second')->table('charges')->count();

            config(['database.connections.second' => $settings['refused']]);
            rescue(function (): void {
                DB::reconnect('second');
                DB::connection('second')->table('charges')->insert(['amount' => 1]);
            }, report: false);
        }];
        yield 'the settings are changed only for the reconnect' => [false, function (): void {
            $settings = config('database.connections');
            config(['database.connections.second' => $settings['refused']]);
            rescue(fn () => DB::reconnect('second'), report: false);

            config(['database.connections.second' => $settings['second']]);
            rescue(fn () => DB::connection('second')->table('charges')->insert(['amount' => 1]), report: false);
        }];
        yield 'in given()' => [true, fn () => rescue($write, report: false)];
    }

    public function test_writes_to_another_local_database_are_reported(): void
    {
        $report = $this->checkHandler(function (): void {
            DB::table('orders')->update(['status' => 'paid']);
            DB::connection('second')->table('charges')->insert(['amount' => 1]);
        })->run();

        $this->assertSame(Status::Check, $report->results['other databases']->status);
        $this->assertSame(['not compared and not restored: insert charges (connection second)'], $report->results['other databases']->messages);
    }

    public function test_a_remote_read_server_is_refused(): void
    {
        $name = DB::getDefaultConnection();

        if ($name === 'sqlite') {
            $this->markTestSkipped('SQLite has no servers.');
        }

        config(["database.connections.{$name}.read" => ['host' => ['db.example.com']]]);

        $this->expectException(UnsafeEnvironment::class);
        $this->expectExceptionMessage('db.example.com');

        try {
            $this->check('/correct/webhook')->run();
        } finally {
            config(["database.connections.{$name}.read" => null]);
        }
    }

    public function test_rows_above_the_limit_are_removed_too(): void
    {
        config(['webhook-proof.max_rows_per_table' => 2]);

        try {
            $this->check('/correct/webhook')->given(function (): void {
                foreach (range(1, 4) as $i) {
                    DB::table('accounts')->insert(['stripe_id' => "cus_{$i}"]);
                }
            })->run();
            $this->fail('The limit was ignored.');
        } catch (CannotProve) {
            $this->assertSame(0, DB::table('accounts')->count());
        }
    }

    public function test_given_runs_inside_the_sandbox(): void
    {
        $stripeClient = null;
        $httpIsBlocked = false;

        // Look at the clients instead of using them: if this test fails, nothing must be sent.
        $this->check('/correct/webhook')->withoutConcurrency()->given(function () use (&$stripeClient, &$httpIsBlocked): array {
            $stripeClient = (new \ReflectionProperty(ApiRequestor::class, '_httpClient'))->getValue();
            $httpIsBlocked = Http::preventingStrayRequests();

            return $this->order();
        })->run();

        $this->assertInstanceOf(FakeStripeApi::class, $stripeClient);
        $this->assertTrue($httpIsBlocked);
    }

    public function test_an_error_in_given_leaves_everything_as_it_was(): void
    {
        config(['cache.default' => 'array']);
        Cache::put('mine', 'kept');
        Mail::fake();
        Http::preventStrayRequests();
        $mail = app('mail.manager');
        $stripe = new CurlClient;
        ApiRequestor::setHttpClient($stripe);

        try {
            $this->check('/correct/webhook')->given(function (): void {
                $this->order();
                throw new RuntimeException('Factory error');
            })->run();
            $this->fail('The error was hidden.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Factory error', $exception->getMessage());
        }

        $this->assertSame('kept', Cache::get('mine'));
        $this->assertSame($mail, app('mail.manager'));
        $this->assertTrue(Http::preventingStrayRequests());
        $this->assertSame($stripe, (new \ReflectionProperty(ApiRequestor::class, '_httpClient'))->getValue());
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_exit_in_a_handler_is_not_a_pass_and_rows_are_restored(): void
    {
        $process = new Process(
            [PHP_BINARY, dirname(__DIR__, 2).'/workbench/artisan', 'webhook:proof', 'exit', '--without-concurrency'],
            dirname(__DIR__, 2),
            ['APP_ENV' => 'testing'],
        );

        $this->assertSame(2, $process->run(), $process->getOutput());
        $this->assertStringContainsString('Not proven', $process->getErrorOutput());
        $this->assertSame(0, DB::table('accounts')->count());
        $this->assertSame(0, DB::table('orders')->count());
    }

    #[TestWith(['exit'])]
    #[TestWith(['signal'])]
    public function test_rows_are_restored_when_a_phpunit_run_is_stopped(string $how): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Another process needs a real database.');
        }

        $root = dirname(__DIR__, 2);
        $process = new Process(
            [PHP_BINARY, "{$root}/vendor/bin/phpunit", '--no-progress', "{$root}/tests/Fixtures/StoppedTest.php"],
            $root,
            ['STOP_BY' => $how],
        );

        $this->assertNotSame(0, $process->run(), $process->getOutput());
        $this->assertStringContainsString('The database is being restored', $process->getErrorOutput());
        $this->assertSame(0, DB::table('accounts')->count());
        $this->assertSame(0, DB::table('orders')->count());
    }

    #[DataProvider('signals')]
    public function test_a_stopped_check_restores_the_rows(string $environment, int $signal): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Another process needs a real database.');
        }

        $process = new Process(
            [PHP_BINARY, dirname(__DIR__, 2).'/workbench/artisan', 'webhook:proof', 'correct', '-v'],
            dirname(__DIR__, 2),
            ['APP_ENV' => $environment],
        );
        $process->start();
        $process->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'running: concurrent'));
        usleep(random_int(0, 2_000_000));
        $process->signal($signal);

        $this->assertSame(2, $process->wait(), $process->getOutput().$process->getErrorOutput());
        $this->assertSame(0, DB::table('accounts')->count());
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('credits')->count());
    }

    /** @return iterable<string, array{string, int}> */
    public static function signals(): iterable
    {
        yield 'Ctrl+C, testing' => ['testing', 2];
        yield 'Ctrl+C, local' => ['local', 2];
        yield 'kill, testing' => ['testing', 15];
    }

    public function test_a_fake_of_a_service_that_is_down_is_fine(): void
    {
        $this->checkHandler(function (): void {
            DB::table('orders')->update(['status' => 'paid']);
            rescue(fn () => Http::post('https://example.com/notify'), report: false);
        })->given(function (): array {
            Http::fake(['example.com/*' => Http::failedConnection()]);

            return $this->order();
        })->assertSafe();
    }

    public function test_a_hidden_http_request_stops_the_check(): void
    {
        $this->expectException(CannotProve::class);
        $this->expectExceptionMessage('POST https://example.com/charge');

        $this->checkHandler(function (): void {
            DB::table('orders')->update(['status' => 'paid']);
            rescue(fn () => Http::post('https://example.com/charge'), report: false);
        })->run();
    }

    public function test_a_faked_http_request_is_fine(): void
    {
        $this->checkHandler(function (): void {
            DB::table('orders')->update(['status' => 'paid']);
            Http::post('https://example.com/notify')->throw();
        })->given(function (): array {
            Http::fake(['example.com/*' => Http::response(['ok' => true])]);

            return $this->order();
        })->assertSafe();
    }

    public function test_a_number_that_changes_every_time_is_reported(): void
    {
        $report = $this->checkHandler(function (): void {
            DB::table('accounts')->update(['balance' => random_int(1, 1_000_000)]);
        })->run();

        $this->assertSame(Status::Check, $report->results['changing numbers']->status);
        $this->assertStringContainsString('accounts.balance', $report->results['changing numbers']->messages[0]);
    }
}
