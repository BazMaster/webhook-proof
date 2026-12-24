<?php

declare(strict_types=1);

namespace WebhookProof\Scenarios;

use WebhookProof\Comparison\Difference;
use WebhookProof\Lab;
use WebhookProof\Report\Result;

/**
 * Two events with different ids describe the same thing.
 *
 * Stripe says that this can happen: https://docs.stripe.com/webhooks#handle-duplicate-events
 * It is rare, and for some events a second effect is right, so the worst answer is "check this".
 */
final readonly class SameObjectNewEvent implements Scenario
{
    public function name(): string
    {
        return 'same object, new event id';
    }

    public function run(Lab $lab): Result
    {
        if (! $lab->eventsHaveIds()) {
            return Result::notNeeded('the example event has no id');
        }

        $lab->reset();
        $lab->deliver($lab->mainEvent());
        $lab->deliver($lab->mainEvent());

        // One more row in a table of received events is expected here.
        $differences = array_values(array_filter(
            $lab->differences($lab->expectedOfMainEvent()),
            fn (Difference $difference): bool => $difference->certain,
        ));

        return $differences === []
            ? Result::pass('no extra changes')
            : Result::fromDifferences(array_map(
                fn (Difference $difference): Difference => new Difference($difference->message, certain: false),
                $differences,
            ), '');
    }
}
