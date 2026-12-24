<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use WebhookProof\Proof;
use WebhookProof\Report\Status;
use WebhookProof\Tests\TestCase;

/**
 * Handlers of many shapes, from workbench/routes/collection.php.
 */
final class HandlerCollectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Races need MySQL or PostgreSQL.');
        }
    }

    /**
     * Accounts start with money, so that handlers can also take some.
     */
    protected function check(string $path): Proof
    {
        return parent::check($path)->given(function (): array {
            $fields = $this->order();
            DB::table('accounts')->update(['balance' => 10_000]);

            return $fields;
        });
    }

    /** @param list<string> $scenarios */
    #[DataProvider('wrongHandlers')]
    public function test_a_wrong_handler_fails_in_these_scenarios(string $handler, array $scenarios): void
    {
        $report = $this->check("/collection/{$handler}")
            ->followedBy('charge.refunded', ['payment_intent' => 'pi_proof'])
            ->run();

        foreach ($scenarios as $scenario) {
            $this->assertSame(Status::Fail, $report->results[$scenario]->status, "{$scenario}\n\n".$report->toText());
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function wrongHandlers(): iterable
    {
        $handlers = [
            'wrong-check-then-rmw' => ['concurrent duplicates', 'retry after failure'],
            'wrong-events-table-rmw' => ['concurrent duplicates'],
            'wrong-log-first' => ['concurrent duplicates'],
            'wrong-many-reads' => ['concurrent duplicates'],
            'wrong-job-debit' => ['retry after failure'],
            'wrong-job-split' => ['retry after failure'],
            'wrong-partial-lock' => ['concurrent duplicates'],
            'wrong-cache-has-put' => ['concurrent duplicates'],
            'wrong-cache-add-first' => ['retry after failure'],
            'wrong-unique-swallowed' => ['duplicate delivery', 'concurrent duplicates'],
            'wrong-unique-then-work' => ['retry after failure'],
            'wrong-job-no-dedupe' => ['duplicate delivery', 'concurrent duplicates'],
            'wrong-after-response' => ['duplicate delivery', 'concurrent duplicates', 'retry after failure'],
            'wrong-swallow-all' => ['retry after failure'],
            'wrong-late-status' => ['out of order'],
            'wrong-after-commit' => ['retry after failure'],
            'wrong-remembers-account' => ['duplicate delivery'],
        ];

        foreach ($handlers as $handler => $scenarios) {
            yield $handler => [$handler, $scenarios];
        }
    }

    public function test_a_transaction_without_a_lock_fails_on_postgresql(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('MySQL reads all rows as they were at the start of the transaction, so the total stays right.');
        }

        $this->assertSame(Status::Fail, $this->resultOf($this->check('/collection/wrong-tx-rmw'), 'concurrent duplicates')->status);
    }

    #[DataProvider('correctHandlers')]
    public function test_a_correct_handler_is_not_blamed(string $handler): void
    {
        $report = $this->check("/collection/{$handler}")->run();

        $this->assertTrue($report->isSafe(), $report->toText());
        $this->assertSame(Status::Pass, $report->results['concurrent duplicates']->status, $report->toText());
    }

    /** @return iterable<string, array{string}> */
    public static function correctHandlers(): iterable
    {
        yield 'conditional update' => ['correct-conditional-update'];
        yield 'insertOrIgnore in a transaction' => ['correct-insert-or-ignore-tx'];
        yield 'unique index, uuid, json and times' => ['correct-unique-catch-tx'];
        yield 'cache lock' => ['correct-cache-lock'];
        yield 'inbox and a job that takes money' => ['correct-job-debit'];
        yield 'cache lock of five seconds' => ['correct-short-cache-lock'];
        yield 'compare and swap' => ['correct-compare-and-swap'];
        yield 'check again under the lock' => ['correct-double-check'];
        yield 'soft delete' => ['correct-soft-delete'];
        yield 'inbox and queued job' => ['correct-inbox-and-queue'];
        yield 'rejects old events' => ['correct-rejects-old-events'];
    }

    public function test_a_stop_in_a_queued_job_is_a_question(): void
    {
        $result = $this->resultOf($this->check('/collection/correct-inbox-and-queue'), 'retry after failure');

        $this->assertSame(Status::Check, $result->status);
        $this->assertStringContainsString('unless your queue tries the job again', $result->messages[0]);
    }
}
