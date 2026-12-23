<?php

declare(strict_types=1);

namespace WebhookProof\Scenarios;

use WebhookProof\Lab;
use WebhookProof\Report\Result;

/**
 * The same event arrives twice, one after the other.
 */
final readonly class Duplicate implements Scenario
{
    public function name(): string
    {
        return 'duplicate delivery';
    }

    public function run(Lab $lab): Result
    {
        $lab->reset();
        $event = $lab->mainEvent();
        $lab->deliver($event);
        $second = $lab->deliver($event);
        $differences = $lab->differences($lab->expectedOfMainEvent());

        if ($differences === [] && ! $second->accepted()) {
            return Result::check("the data is right, but the repeated event got {$second->describe()}, so the sender keeps retrying");
        }

        return Result::fromDifferences($differences, 'no extra changes');
    }
}
