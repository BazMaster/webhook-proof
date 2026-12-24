<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Fixtures;

use Illuminate\Support\Facades\DB;
use WebhookProof\Tests\TestCase;

/**
 * Not part of the test suite. SafetyTest runs it in another process.
 */
final class StoppedTest extends TestCase
{
    public function test_it_is_stopped_in_the_middle(): void
    {
        $this->checkHandler(function (): void {
            DB::table('orders')->update(['status' => 'paid']);

            getenv('STOP_BY') === 'signal' ? posix_kill((int) getmypid(), SIGINT) : exit(0);
        })->assertSafe();
    }
}
