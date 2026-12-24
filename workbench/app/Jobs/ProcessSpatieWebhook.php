<?php

declare(strict_types=1);

namespace Workbench\App\Jobs;

use Spatie\WebhookClient\Jobs\ProcessWebhookJob;
use Workbench\App\Support\PaymentRecorder;

final class ProcessSpatieWebhook extends ProcessWebhookJob
{
    public function handle(): void
    {
        $invoice = $this->webhookCall->payload['data']['object'];
        PaymentRecorder::paid($invoice['id'], $invoice['amount_paid']);
    }
}
