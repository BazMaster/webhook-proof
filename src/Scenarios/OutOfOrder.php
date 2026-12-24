<?php

declare(strict_types=1);

namespace WebhookProof\Scenarios;

use WebhookProof\Lab;
use WebhookProof\Providers\WebhookEvent;
use WebhookProof\Report\Result;

/**
 * Several events arrive in a different order than they happened.
 */
final readonly class OutOfOrder implements Scenario
{
    public function name(): string
    {
        return 'out of order';
    }

    public function run(Lab $lab): Result
    {
        $count = count($lab->allEvents());

        if ($count < 2) {
            return Result::notNeeded('only one event given; add others with ->precededBy() or ->followedBy()');
        }

        if ($lab->eventsThatChangeData() < 2) {
            return Result::notNeeded('only one of these events changes the database');
        }

        $expected = $lab->expectedOfAllEvents();

        foreach ($this->orders($count) as $order) {
            $lab->reset();
            $events = $lab->allEvents();
            $arrivals = array_map(fn (int $i): WebhookEvent => $events[$i], $order);
            $rejected = [];

            foreach ($arrivals as $event) {
                if (! $lab->deliver($event)->accepted()) {
                    $rejected[] = $event;
                }
            }

            // The sender tries rejected events again later. That is a correct way to wait for an earlier event.
            foreach ($rejected as $event) {
                $lab->deliverUntilAccepted($event);
            }

            $differences = $lab->differences($expected);

            if ($differences !== []) {
                $names = implode(' → ', array_map(fn (WebhookEvent $event): string => $event->type, $arrivals));

                return Result::fromDifferences($differences, '', $names);
            }
        }

        return Result::pass('final state matches');
    }

    /**
     * All events backwards, each pair of neighbours swapped, and an old event repeated at the end.
     *
     * @return list<list<int>>
     */
    private function orders(int $count): array
    {
        $normal = range(0, $count - 1);
        $orders = [array_reverse($normal)];

        for ($i = 0; $i < $count - 1; $i++) {
            $order = $normal;
            [$order[$i], $order[$i + 1]] = [$order[$i + 1], $order[$i]];
            $orders[] = array_values($order);
        }

        for ($i = 0; $i < $count - 1; $i++) {
            $orders[] = [...$normal, $i];
        }

        return array_values(array_unique($orders, SORT_REGULAR));
    }
}
