<?php

declare(strict_types=1);

namespace Workbench\App\Support;

use Illuminate\Support\Facades\DB;
use Workbench\App\Models\Account;
use Workbench\App\Models\Credit;
use Workbench\App\Models\Order;

/**
 * The correct way. The row of the order is locked, the order itself says if
 * the work was done, and everything happens in one transaction.
 */
final class PaymentRecorder
{
    public static function paid(string $invoice, int $amount): void
    {
        DB::transaction(function () use ($invoice, $amount): void {
            $order = Order::where('stripe_invoice', $invoice)->lockForUpdate()->firstOrFail();

            if ($order->paid_at !== null) {
                return;
            }

            // A refund may have arrived first, and it must stay.
            $order->update([
                'status' => $order->status === 'refunded' ? 'refunded' : 'paid',
                'paid_at' => now(),
            ]);
            Credit::create(['account_id' => $order->account_id, 'order_id' => $order->id, 'amount' => $amount]);
            Account::whereKey($order->account_id)->increment('balance', $amount);
        });
    }

    public static function refunded(string $paymentIntent): void
    {
        Order::where('stripe_payment_intent', $paymentIntent)->update(['status' => 'refunded']);
    }
}
