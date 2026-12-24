<?php

declare(strict_types=1);

namespace Workbench\App\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Workbench\App\Models\Account;
use Workbench\App\Models\Credit;
use Workbench\App\Models\Order;
use Workbench\App\Support\SignedEvent;

/**
 * WRONG ON PURPOSE. It does not think about repeated events at all.
 */
final class NaiveHandler
{
    public function __invoke(Request $request): Response
    {
        $event = SignedEvent::from($request);

        if ($event->type !== 'invoice.paid') {
            return response()->noContent();
        }

        $invoice = $event->data->object;
        $order = Order::where('stripe_invoice', $invoice->id)->firstOrFail();

        Credit::create(['account_id' => $order->account_id, 'order_id' => $order->id, 'amount' => $invoice->amount_paid]);
        Account::whereKey($order->account_id)->increment('balance', $invoice->amount_paid);

        return response()->noContent();
    }
}
