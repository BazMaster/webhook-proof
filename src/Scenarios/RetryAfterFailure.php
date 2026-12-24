<?php

declare(strict_types=1);

namespace WebhookProof\Scenarios;

use WebhookProof\Comparison\Difference;
use WebhookProof\Lab;
use WebhookProof\Report\Result;
use WebhookProof\Report\Status;

/**
 * The handler stops halfway, and the sender delivers the event again.
 *
 * The handler is stopped before each of its writes in turn, because every
 * place can leave the data half done in its own way.
 */
final readonly class RetryAfterFailure implements Scenario
{
    public function __construct(private int $maxPlaces) {}

    public function name(): string
    {
        return 'retry after failure';
    }

    public function run(Lab $lab): Result
    {
        $expected = $lab->expectedOfMainEvent();
        $places = $expected->writeCount;

        if ($places === 0) {
            return Result::notChecked('no writes were seen, so there was no place to stop the handler');
        }

        $unclear = null;

        for ($place = 1; $place <= min($places, $this->maxPlaces); $place++) {
            $lab->reset();
            $event = $lab->mainEvent();
            $outcome = $lab->deliver($event, failBeforeWrite: $place);

            if (! $outcome->failureInjected) {
                break;
            }

            $write = $outcome->writes[$place - 1];
            $swallowed = $outcome->accepted();

            // After a 2xx response the sender thinks that all is well and never retries.
            if (! $swallowed) {
                $lab->deliverUntilAccepted($event);
            }

            $differences = $lab->differences($expected);

            // A real queue may try the job again and do the rest of the work. That is not
            // imitated here, but nothing can make up for work that was done twice.
            if ($outcome->failureInQueuedJob) {
                $differences = array_map(
                    fn (Difference $difference): Difference => new Difference(
                        $difference->message,
                        certain: $difference->certain && $difference->tooMuch,
                    ),
                    $differences,
                );
            }

            $result = Result::fromDifferences(
                $differences,
                '',
                "stopped before \"{$write}\""
                    .($outcome->failureInQueuedJob ? ' in a queued job; missing work is wrong unless your queue tries the job again' : '')
                    .($swallowed ? ', but answered 2xx, so there is no retry' : ''),
            );

            if ($result->status === Status::Fail) {
                return $result;
            }

            if ($result->status === Status::Check) {
                $unclear ??= $result;
            }
        }

        if ($unclear !== null) {
            return $unclear;
        }

        return $places > $this->maxPlaces
            ? Result::check("the first {$this->maxPlaces} of {$places} places are safe; raise \"max_failure_places\" to test the rest")
            : Result::pass("recovers from a stop before each of its {$places} ".($places === 1 ? 'write' : 'writes'));
    }
}
