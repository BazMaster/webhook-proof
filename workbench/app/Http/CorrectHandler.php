<?php

declare(strict_types=1);

namespace Workbench\App\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Workbench\App\Support\PaymentRecorder;
use Workbench\App\Support\SignedEvent;

/**
 * Safe against repeated, simultaneous, late and half-done events.
 */
final class CorrectHandler
{
    public function __invoke(Request $request): Response
    {
        $event = SignedEvent::from($request);
        $object = $event->data->object;

        match ($event->type) {
            'invoice.paid' => PaymentRecorder::paid($object->id, $object->amount_paid),
            'charge.refunded' => PaymentRecorder::refunded($object->payment_intent),
            default => null,
        };

        return response()->noContent();
    }
}
