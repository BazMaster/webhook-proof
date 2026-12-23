<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use WebhookProof\Delivery\WorkerPool;
use WebhookProof\Tests\TestCase;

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
        $this->assertStringContainsString('runs only in the "testing" and "local" environments', $process->getOutput().$process->getErrorOutput());
    }

    public function test_an_unknown_name_lists_the_known_checks(): void
    {
        $this->assertSame(2, Artisan::call('webhook:proof', ['name' => 'nothing']));
        $this->assertStringContainsString('correct', Artisan::output());
    }

    public function test_every_link_leads_to_a_heading_on_the_fix_page(): void
    {
        preg_match_all('/^## (.+)$/m', (string) file_get_contents(dirname(__DIR__, 2).'/docs/fixes.md'), $headings);

        foreach (['Duplicate delivery', 'Same object, new event id', 'Concurrent duplicates', 'Out of order', 'Retry after failure', 'Other databases'] as $heading) {
            $this->assertContains($heading, $headings[1]);
        }
    }
}
