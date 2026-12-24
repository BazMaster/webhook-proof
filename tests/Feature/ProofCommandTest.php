<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Process\Process;
use WebhookProof\Delivery\WorkerPool;
use WebhookProof\Tests\TestCase;
use WebhookProof\WebhookProof;

final class ProofCommandTest extends TestCase
{
    public function test_it_reports_a_broken_handler_with_links_and_exit_code_1(): void
    {
        $this->assertSame(1, Artisan::call('webhook:proof', ['name' => 'broken', '--without-concurrency' => true]));

        $output = Artisan::output();
        $this->assertStringContainsString('✓ duplicate delivery', $output);
        $this->assertStringContainsString('✗ out of order', $output);
        $this->assertStringContainsString('docs/fixes.md#out-of-order', $output);
        $this->assertStringContainsString('docs/fixes.md#retry-after-failure', $output);
        $this->assertStringContainsString('Not safe.', $output);
    }

    public function test_it_reports_a_correct_handler_with_exit_code_0(): void
    {
        $this->assertSame(0, Artisan::call('webhook:proof', ['name' => 'correct', '--without-concurrency' => true]));
        $this->assertStringContainsString('does not prove', Artisan::output());
    }

    public function test_a_scenario_that_could_not_run_gives_exit_code_2(): void
    {
        DB::beginTransaction();
        $code = Artisan::call('webhook:proof', ['name' => 'correct']);
        DB::rollBack();

        $this->assertSame(2, $code);
        $this->assertStringContainsString('not checked:', Artisan::output());
    }

    public function test_it_refuses_production(): void
    {
        $this->app['env'] = 'production';

        $this->assertSame(2, Artisan::call('webhook:proof', ['name' => 'correct']));
        $this->assertStringContainsString('Refused to run', Artisan::output());
    }

    public function test_the_worker_command_refuses_production_too(): void
    {
        $process = new Process(
            [PHP_BINARY, dirname(__DIR__, 2).'/workbench/artisan', 'webhook:proof-worker'],
            dirname(__DIR__, 2),
            ['APP_ENV' => 'production'],
            "invalid\n",
        );

        $process->run();

        $this->assertStringNotContainsString(WorkerPool::READY, $process->getOutput());
        $this->assertStringContainsString('This is "production"', $process->getOutput().$process->getErrorOutput());
    }

    public function test_an_unknown_name_lists_the_known_checks(): void
    {
        $this->assertSame(2, Artisan::call('webhook:proof', ['name' => 'nothing']));
        $this->assertStringContainsString('correct', Artisan::output());
    }

    public function test_only_runs_one_scenario_and_shows_the_others_as_skipped(): void
    {
        $code = Artisan::call('webhook:proof', ['name' => 'broken', '--only' => 'out of order', '-v' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertSame(1, substr_count($output, 'running: '));
        $this->assertStringContainsString('✗ out of order', $output);
        $this->assertSame(4, substr_count($output, 'not needed: skipped at your request'));

        // This handler is broken, but not in the chosen scenario.
        $this->assertSame(0, Artisan::call('webhook:proof', ['name' => 'broken', '--only' => 'duplicate delivery']));
    }

    public function test_an_unknown_scenario_lists_the_known_ones(): void
    {
        [$code, $json] = $this->callForJson(['name' => 'correct', '--only' => 'nothing']);

        $this->assertSame(2, $code);
        $this->assertSame(
            'Not proven. There is no scenario named "nothing". Known scenarios: "duplicate delivery", '
            .'"same object, new event id", "concurrent duplicates", "out of order", "retry after failure".',
            $json['error'],
        );
    }

    /** @param  array<string, mixed>  $options */
    #[TestWith([['name' => 'cashier', '--only' => 'out of order'], 'only one event given'])]
    #[TestWith([['name' => 'correct', '--only' => 'concurrent duplicates', '--without-concurrency' => true], 'skipped at your request'])]
    public function test_a_chosen_scenario_that_has_nothing_to_do_is_not_a_pass(array $options, string $reason): void
    {
        [$code, $json] = $this->callForJson($options);

        $this->assertSame(2, $code);
        $this->assertStringContainsString("No scenario was checked. \"{$options['--only']}\": {$reason}", $json['error']);
    }

    public function test_verbose_output_shows_how_long_each_scenario_took(): void
    {
        Artisan::call('webhook:proof', ['name' => 'correct', '--without-concurrency' => true, '-v' => true]);
        $this->assertSame(4, preg_match_all('/took \d+\.\d\d s/', Artisan::output()));

        Artisan::call('webhook:proof', ['name' => 'correct', '--without-concurrency' => true]);
        $this->assertStringNotContainsString('took', Artisan::output());
    }

    public function test_json_describes_the_whole_result(): void
    {
        $start = microtime(true);
        [$code, $json] = $this->callForJson(['name' => 'broken', '--without-concurrency' => true, '-v' => true]);
        $wholeTime = microtime(true) - $start;

        $this->assertSame(1, $code);
        $this->assertSame(['version', 'check', 'title', 'outcome', 'strict', 'error', 'results', 'not_compared'], array_keys($json));
        $this->assertSame(
            [1, 'broken', 'invoice.paid → /broken/webhook', 'failed', false, null],
            [$json['version'], $json['check'], $json['title'], $json['outcome'], $json['strict'], $json['error']],
        );
        $this->assertSame([
            'duplicate delivery' => 'pass',
            'same object, new event id' => 'check',
            'concurrent duplicates' => 'skipped',
            'out of order' => 'fail',
            'retry after failure' => 'fail',
        ], array_column($json['results'], 'status', 'name'));

        [$duplicate, , $skipped, $outOfOrder] = $json['results'];

        // This scenario waits a little more than one second to learn its expected result.
        $this->assertGreaterThan(1.1, $outOfOrder['seconds']);
        $this->assertLessThan($outOfOrder['seconds'], $duplicate['seconds']);
        $this->assertLessThan($wholeTime, array_sum(array_column($json['results'], 'seconds')));
        unset($outOfOrder['seconds']);
        $this->assertSame([
            'name' => 'out of order',
            'status' => 'fail',
            'messages' => ['charge.refunded → invoice.paid:', 'orders.status: "refunded" expected, got "paid"'],
            'how_to_fix' => 'https://github.com/BazMaster/webhook-proof/blob/main/docs/fixes.md#out-of-order',
        ], $outOfOrder);
        $this->assertNull($skipped['seconds']);
        $this->assertNull($skipped['how_to_fix']);
    }

    public function test_json_has_the_same_exit_codes(): void
    {
        $options = ['name' => 'broken', '--only' => 'same object, new event id'];

        [$code, $json] = $this->callForJson($options);
        $this->assertSame([0, 'passed', false], [$code, $json['outcome'], $json['strict']]);

        [$code, $json] = $this->callForJson([...$options, '--strict' => true]);
        $this->assertSame([1, 'failed', true], [$code, $json['outcome'], $json['strict']]);

        // Strict in the definition, not in the options.
        WebhookProof::define('strict', fn () => $this->check('/broken/webhook')->strict());
        [$code, $json] = $this->callForJson([...$options, 'name' => 'strict']);
        $this->assertSame([1, 'failed', true], [$code, $json['outcome'], $json['strict']]);

        DB::beginTransaction();
        [$code, $json] = $this->callForJson(['name' => 'broken', '--only' => 'concurrent duplicates']);
        DB::rollBack();
        $this->assertSame([2, 'not_proven', 'not_checked'], [$code, $json['outcome'], $json['results'][2]['status']]);

        $this->app['env'] = 'production';
        [$code, $json] = $this->callForJson($options);
        $this->assertSame([2, 'not_proven', []], [$code, $json['outcome'], $json['results']]);
        $this->assertStringStartsWith('Refused to run.', $json['error']);
    }

    public function test_nothing_but_json_is_printed(): void
    {
        WebhookProof::define('throwing', fn () => $this->check('/correct/webhook')->given(function (): void {
            echo 'debug';
            ob_start();
            throw new RuntimeException('No <info>factory</info>');
        }));

        $this->expectOutputString('');
        [$code, $json] = $this->callForJson(['name' => 'throwing']);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('RuntimeException: No <info>factory</info>', $json['error']);
    }

    public function test_only_without_a_name_does_not_run_everything(): void
    {
        [$code, $json] = $this->callForJson(['name' => 'correct', '--only' => null]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('There is no scenario named ""', $json['error']);
    }

    public function test_a_handler_that_closes_the_buffer_does_not_break_the_json(): void
    {
        Route::post('/test/webhook', function (): void {
            DB::table('orders')->update(['status' => 'paid', 'stripe_payment_intent' => Str::random()]);
            echo 'ok';
            ob_end_flush();
        });
        WebhookProof::define('flushing', fn () => $this->check('/test/webhook'));

        $this->expectOutputString('');
        [$code, $json] = $this->callForJson(['name' => 'flushing', '--only' => 'duplicate delivery']);

        $this->assertSame(0, $code, print_r($json, true));
        $this->assertSame(['orders.stripe_payment_intent'], $json['not_compared']);
    }

    public function test_json_survives_text_that_is_not_utf_8(): void
    {
        WebhookProof::define('binary', fn () => $this->check('/correct/webhook')->given(fn () => throw new RuntimeException("Bad \xB1 byte")));

        $this->assertStringContainsString("Bad \u{FFFD} byte", $this->callForJson(['name' => 'binary'])[1]['error']);
    }

    public function test_a_real_process_prints_only_json(): void
    {
        $process = $this->process('noisy', '--only=duplicate delivery');

        $this->assertSame(0, $process->run(), $process->getOutput().$process->getErrorOutput());
        $this->assertSame('passed', json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['outcome']);
    }

    public function test_exit_in_the_definitions_is_not_a_pass(): void
    {
        $process = $this->process('exit-early');

        $this->assertSame(2, $process->run());
        $this->assertSame('', $process->getOutput());
        $this->assertStringContainsString('Not proven', $process->getErrorOutput());
    }

    private function process(string ...$arguments): Process
    {
        $root = dirname(__DIR__, 2);

        return new Process([PHP_BINARY, "{$root}/workbench/artisan", 'webhook:proof', ...$arguments, '--json'], $root, ['APP_ENV' => 'testing']);
    }

    public function test_every_link_leads_to_a_heading_on_the_fix_page(): void
    {
        preg_match_all('/^## (.+)$/m', (string) file_get_contents(dirname(__DIR__, 2).'/docs/fixes.md'), $headings);

        foreach (['Duplicate delivery', 'Same object, new event id', 'Concurrent duplicates', 'Out of order', 'Retry after failure', 'Other databases', 'Changing numbers'] as $heading) {
            $this->assertContains($heading, $headings[1]);
        }
    }

    /**
     * The whole output must be JSON.
     *
     * @param  array<string, mixed>  $options
     * @return array{int, array<string, mixed>}
     */
    private function callForJson(array $options): array
    {
        $code = Artisan::call('webhook:proof', [...$options, '--json' => true]);

        return [$code, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];
    }
}
