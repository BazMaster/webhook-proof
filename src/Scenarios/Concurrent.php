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
    /** Each place needs new processes, which takes about a second. */
    private const int MOST_PLACES = 9;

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
        $worst = $this->round($lab, []);

        foreach ($this->places($lab->expectedOfMainEvent()->queryCount) as $place) {
            if ($worst->status === Status::Fail || $worst->status === Status::NotChecked) {
                break;
            }

            $result = $this->round($lab, [1, $place]);
            $worst = $result->status === Status::Pass ? $worst : $result;
        }

        return $worst;
    }

    /**
     * Before which queries a process is held: every query except the first, or
     * evenly spread ones if there are many.
     *
     * @return list<int>
     */
    private function places(int $queries): array
    {
        if ($queries < 2) {
            return [];
        }

        if ($queries - 1 <= self::MOST_PLACES) {
            return range(2, $queries);
        }

        $step = ($queries - 2) / (self::MOST_PLACES - 1);

        return array_map(fn (int $i): int => 2 + (int) round($i * $step), range(0, self::MOST_PLACES - 1));
    }

    /**
     * @param  list<int>  $stops
     */
    private function round(Lab $lab, array $stops): Result
    {
        $lab->reset();
        $event = $lab->mainEvent();
        $outcomes = $lab->deliverTogether($event, $this->workers, $stops);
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
