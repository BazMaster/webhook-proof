<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use WebhookProof\Proof;
use WebhookProof\Report\Result;
use WebhookProof\Report\Status;
use WebhookProof\Tests\TestCase;
use WebhookProof\WebhookProof;
use Workbench\App\Http\PlainHandler;

/**
 * The most important promise: wrong handlers are found, correct ones are not blamed.
 */
final class WorkbenchHandlersTest extends TestCase
{
    public function test_the_correct_handler_passes_every_scenario(): void
    {
        $report = $this->withRefund($this->check('/correct/webhook'))->run();

        $this->assertStatuses([
            'duplicate delivery' => Status::Pass,
            'same object, new event id' => Status::Pass,
            'concurrent duplicates' => $this->ifConcurrent(Status::Pass),
            'out of order' => Status::Pass,
            'retry after failure' => Status::Pass,
        ], $report->results);
    }

    public function test_the_broken_handler_is_caught(): void
    {
        $report = $this->withRefund($this->check('/broken/webhook'))->run();

        $this->assertStatuses([
            'duplicate delivery' => Status::Pass, // It does remember events, so this simple test is not enough.
            'same object, new event id' => Status::Check,
            'concurrent duplicates' => $this->ifConcurrent(Status::Fail),
            'out of order' => Status::Fail,
            'retry after failure' => Status::Fail,
        ], $report->results);

        if ($this->hasRealDatabase()) {
            $this->assertContains('credits: 1 expected, 4 created', $report->results['concurrent duplicates']->messages);
        }

        $this->assertSame(
            ['charge.refunded → invoice.paid:', 'orders.status: "refunded" expected, got "paid"'],
            $report->results['out of order']->messages,
        );
        $this->assertContains('orders.status: "paid" expected, got "pending"', $report->results['retry after failure']->messages);
    }

    public function test_the_naive_handler_fails_on_a_simple_duplicate(): void
    {
        $result = $this->resultOf($this->check('/naive/webhook')->withoutConcurrency(), 'duplicate delivery');

        $this->assertSame(Status::Fail, $result->status);
        $this->assertEqualsCanonicalizing(
            ['credits: 1 expected, 2 created', 'accounts.balance: 2000 expected, got 4000'],
            $result->messages,
        );
    }

    #[DataProvider('packages')]
    public function test_it_works_with_other_packages(string $path): void
    {
        $proof = $this->check($path);

        ($this->hasRealDatabase() ? $proof : $proof->withoutConcurrency())->strict()->assertSafe();
    }

    /** @return iterable<string, array{string}> */
    public static function packages(): iterable
    {
        yield 'Laravel Cashier' => ['/stripe/webhook'];
        yield 'spatie/laravel-webhook-client' => ['/spatie/webhook'];
    }

    public function test_it_works_with_a_plain_route_and_another_signature(): void
    {
        $proof = WebhookProof::route(
            '/plain/webhook',
            'payment.done',
            example: ['id' => 'evt_1', 'invoice' => 'in_proof', 'amount' => 2000],
            sign: fn (string $body): array => ['X-Signature' => hash_hmac('sha256', $body, PlainHandler::TEST_KEY)],
            idKey: 'id',
        )->given(function (): void {
            $this->order();
        });

        ($this->hasRealDatabase() ? $proof : $proof->withoutConcurrency())->strict()->assertSafe();
    }

    public function test_the_database_is_the_same_after_the_check(): void
    {
        $this->order();
        DB::table('accounts')->update(['balance' => 5]);
        $before = $this->allRows();

        WebhookProof::stripe('invoice.paid')->at('/naive/webhook')->withoutConcurrency()->run();

        $this->assertEquals($before, $this->allRows());
    }

    private function withRefund(Proof $proof): Proof
    {
        return $proof->followedBy('charge.refunded', ['payment_intent' => 'pi_proof']);
    }

    private function hasRealDatabase(): bool
    {
        return DB::getDriverName() !== 'sqlite';
    }

    private function ifConcurrent(Status $status): Status
    {
        return $this->hasRealDatabase() ? $status : Status::NotChecked;
    }

    /**
     * @param  array<string, Status>  $expected
     * @param  array<string, Result>  $results
     */
    private function assertStatuses(array $expected, array $results): void
    {
        $this->assertSame(
            array_map(fn (Status $status): string => $status->value, $expected),
            array_map(fn ($result): string => $result->status->value, $results),
            print_r($results, true),
        );
    }

    /** @return array<string, mixed> */
    private function allRows(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->orderBy('id')->get()->all(),
            ['accounts' => 'accounts', 'orders' => 'orders', 'credits' => 'credits', 'processed_events' => 'processed_events'],
        );
    }
}
