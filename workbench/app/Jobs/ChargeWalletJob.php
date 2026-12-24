<?php

declare(strict_types=1);

namespace Workbench\App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Takes money from a balance. Without a transaction, a second try takes it again.
 */
final class ChargeWalletJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 5;

    public function __construct(private bool $inTransaction) {}

    public function handle(): void
    {
        Cache::lock('wallet')->block(20, fn () => $this->inTransaction
            ? DB::transaction($this->charge(...))
            : $this->charge());
    }

    private function charge(): void
    {
        if (DB::table('orders')->value('status') === 'paid') {
            return;
        }

        DB::table('accounts')->decrement('balance', 2000);
        DB::table('orders')->update(['status' => 'paid']);
    }
}
