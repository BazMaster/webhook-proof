<?php

declare(strict_types=1);

namespace WebhookProof\Scenarios;

use WebhookProof\Delivery\Outcome;
use WebhookProof\Lab;
use WebhookProof\Report\Result;
use WebhookProof\Report\Status;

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

        // Two ways to bring the processes together. See MeetingPoint.
        $together = $this->round($lab, oneByOne: false);

        if ($together->status === Status::Fail || $together->status === Status::NotChecked) {
            return $together;
        }

        $oneByOne = $this->round($lab, oneByOne: true);

        return $oneByOne->status === Status::Pass ? $together : $oneByOne;
    }

    private function round(Lab $lab, bool $oneByOne): Result
    {
        $lab->reset();
        $event = $lab->mainEvent();
        $outcomes = $lab->deliverTogether($event, $this->workers, $oneByOne);
        $accepted = array_filter($outcomes, fn (Outcome $outcome): bool => $outcome->accepted());

        if ($accepted === []) {
            return Result::notChecked("all {$this->workers} worker processes were rejected: {$outcomes[0]->describe()}");
        }

        foreach ($outcomes as $outcome) {
            if ($outcome->blockedCalls !== []) {
                return Result::notChecked('in a worker process: '.$outcome->blockedCalls[0]);
            }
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
