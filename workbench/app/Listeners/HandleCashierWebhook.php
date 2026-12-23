<?php

declare(strict_types=1);

namespace Workbench\App\Listeners;

use Laravel\Cashier\Events\WebhookReceived;
use Workbench\App\Support\PaymentRecorder;

/**
 * The usual way to add your own logic to Laravel Cashier.
 */
final class HandleCashierWebhook
{
    public function handle(WebhookReceived $event): void
    {
        if ($event->payload['type'] === 'invoice.paid') {
            $invoice = $event->payload['data']['object'];
            PaymentRecorder::paid($invoice['id'], $invoice['amount_paid']);
        }
    }
}
