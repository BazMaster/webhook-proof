<?php

declare(strict_types=1);

namespace WebhookProof\Delivery;

/**
 * Makes worker processes wait for each other before every write.
 *
 * A race is easy to miss: one process may finish before another one starts.
 * Here all of them do their checks first ("is this event new?"), and only then
 * may any of them write. If a handler is safe because of a lock, the others
 * never arrive, so the waiting ends after a time limit.
 *
 * Processes see each other through small files in a shared folder.
 */
final class MeetingPoint
{
    private int $place = 0;

    private bool $gaveUp = false;

    public function __construct(
        private readonly string $folder,
        private readonly int $workers,
        private readonly int $waitMilliseconds,
    ) {}

    public function arrive(): void
    {
        $this->place++;
        $this->leaveMark("place-{$this->place}");

        $deadline = microtime(true) + $this->waitMilliseconds / 1000;

        while (! $this->gaveUp && $this->countArrived() < $this->workers) {
            $this->gaveUp = microtime(true) >= $deadline;
            usleep(1000);
        }
    }

    /**
     * Nobody has to wait for a process that has finished.
     */
    public function finish(): void
    {
        $this->leaveMark('finished');
    }

    private function countArrived(): int
    {
        return count(glob("{$this->folder}/place-{$this->place}.*") ?: [])
            + count(glob("{$this->folder}/finished.*") ?: []);
    }

    private function leaveMark(string $name): void
    {
        if (! is_dir($this->folder)) {
            @mkdir($this->folder, 0700, true);
        }

        touch("{$this->folder}/{$name}.".getmypid());
    }
}
