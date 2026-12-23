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
    /** Each round takes a few seconds. */
    private const int MOST_ROUNDS = 3;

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

        foreach ($this->stopsForEachRound($lab->expectedOfMainEvent()->queryCount) as $stops) {
            if ($worst->status === Status::Fail || $worst->status === Status::NotChecked) {
                break;
            }

            $result = $this->round($lab, $stops);
            $worst = $result->status === Status::Pass ? $worst : $result;
        }

        return $worst;
    }

    /**
     * The first process of a round stops before its first query, so it does
     * all of its work while the others are held in the middle of theirs.
     * The process that was held latest has the oldest answers and finishes next.
     * If it were last, its old balance would overwrite the wrong total of the others.
     *
     * Together the rounds try every place, or evenly spread ones if there are many.
     *
     * @return list<list<int>>
     */
    private function stopsForEachRound(int $queries): array
    {
        $places = $queries > 1 ? range(2, $queries) : [];
        $heldWorkers = max(1, $this->workers - 1);
        $most = self::MOST_ROUNDS * $heldWorkers;

        if (count($places) > $most) {
            $step = (count($places) - 1) / ($most - 1);
            $places = array_map(fn (int $i): int => $places[(int) round($i * $step)], range(0, $most - 1));
        }

        return array_map(fn (array $stops): array => [1, ...array_reverse($stops)], array_chunk($places, $heldWorkers));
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
