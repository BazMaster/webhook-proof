<?php

declare(strict_types=1);

namespace Workbench\App\Support;

use Illuminate\Http\Request;
use Stripe\Event;
use Stripe\Webhook;

/**
 * Checks the signature the way the Stripe documentation shows it.
 */
final class SignedEvent
{
    public static function from(Request $request): Event
    {
        return Webhook::constructEvent(
            $request->getContent(),
            (string) $request->header('Stripe-Signature'),
            config('services.stripe.webhook_secret'),
        );
    }
}
