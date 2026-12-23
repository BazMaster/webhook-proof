<?php

declare(strict_types=1);

namespace Workbench\App\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Workbench\App\Models\Account;
use Workbench\App\Models\Credit;
use Workbench\App\Models\Order;
use Workbench\App\Models\ProcessedEvent;
use Workbench\App\Support\SignedEvent;

/**
 * WRONG ON PURPOSE. It looks careful, because it remembers events, but:
 *
 * - two processes can both see that the event is new;
 * - the event is remembered before the work, so a failure loses the payment;
 * - a late "paid" event replaces the status "refunded".
 */
final class BrokenHandler
{
    public function __invoke(Request $request): Response
    {
        $event = SignedEvent::from($request);

        if (ProcessedEvent::where('stripe_id', $event->id)->exists()) {
            return response()->noContent();
        }

        ProcessedEvent::create(['stripe_id' => $event->id]);

        if ($event->type === 'invoice.paid') {
            $this->paid($event->data->object->id, $event->data->object->amount_paid);
        }

        if ($event->type === 'charge.refunded') {
            Order::where('stripe_payment_intent', $event->data->object->payment_intent)->update(['status' => 'refunded']);
        }

        return response()->noContent();
    }

    private function paid(string $invoice, int $amount): void
    {
        $order = Order::where('stripe_invoice', $invoice)->firstOrFail();

        $order->update(['status' => 'paid', 'paid_at' => now()]);
        Credit::create(['account_id' => $order->account_id, 'order_id' => $order->id, 'amount' => $amount]);
        Account::whereKey($order->account_id)->increment('balance', $amount);
    }
}
