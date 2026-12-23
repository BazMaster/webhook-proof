<?php

declare(strict_types=1);

namespace WebhookProof\Tests;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as TestbenchTestCase;
use WebhookProof\Proof;
use WebhookProof\Report\Result;
use WebhookProof\WebhookProof;
use Workbench\App\Models\Account;
use Workbench\App\Models\Order;

abstract class TestCase extends TestbenchTestCase
{
    use DatabaseTruncation;
    use WithWorkbench;

    /**
     * The rows that all handlers of the workbench need.
     *
     * @return array<string, mixed>
     */
    protected function order(): array
    {
        $account = Account::create(['stripe_id' => 'cus_proof']);
        Order::create(['account_id' => $account->id, 'stripe_invoice' => 'in_proof', 'stripe_payment_intent' => 'pi_proof']);

        return ['id' => 'in_proof', 'customer' => 'cus_proof'];
    }

    protected function check(string $path): Proof
    {
        return WebhookProof::stripe('invoice.paid')->at($path)->given($this->order(...));
    }

    /**
     * Checks a small handler that exists only in this test, so other processes cannot run it.
     */
    protected function checkHandler(Closure $handler): Proof
    {
        Route::post('/test/webhook', $handler);

        return $this->check('/test/webhook')->withoutConcurrency();
    }

    protected function resultOf(Proof $proof, string $scenario): Result
    {
        return $proof->run()->results[$scenario];
    }
}
