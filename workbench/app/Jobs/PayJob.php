<?php

declare(strict_types=1);

namespace Workbench\App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Workbench\App\Support\PaymentRecorder;

final class PayJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 5;

    public function __construct(private bool $correct) {}

    public function handle(): void
    {
        $this->correct
            ? PaymentRecorder::paid('in_proof', 2000)
            : DB::table('accounts')->increment('balance', 2000);
    }
}
