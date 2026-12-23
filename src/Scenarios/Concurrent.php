<?php

declare(strict_types=1);

namespace WebhookProof\Scenarios;

use WebhookProof\Delivery\Outcome;
use WebhookProof\Lab;
use WebhookProof\Report\Result;

/**
 * The same event arrives several times at the same moment.
 */
final readonly class Concurrent implements Scenario
{
    public function __construct(private int $workers) {}

    public function name(): string
    {
        return 'concurrent duplicates';
    }

    public function run(Lab $lab): Result
    {
        $obstacle = $lab->whyNoConcurrency();

        if ($obstacle !== null) {
            return Result::notChecked($obstacle);
        }

        $lab->reset();
        $event = $lab->mainEvent();
        $outcomes = $lab->deliverTogether($event, $this->workers);
        $accepted = array_filter($outcomes, fn (Outcome $outcome): bool => $outcome->accepted());

        if ($accepted === []) {
            return Result::notChecked("all {$this->workers} worker processes were rejected: {$outcomes[0]->describe()}");
        }

        // A handler may reject copies that arrive too early. The sender delivers them again.
        if (count($accepted) < count($outcomes)) {
            $lab->deliverUntilAccepted($event);
        }

        return Result::fromDifferences(
            $lab->differences($lab->expectedOfMainEvent()),
            "no extra changes from {$this->workers} processes",
        );
    }
}
