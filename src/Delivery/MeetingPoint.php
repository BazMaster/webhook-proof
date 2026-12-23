<?php

declare(strict_types=1);

namespace WebhookProof\Delivery;

/**
 * Makes a race between worker processes happen every time.
 *
 * A race is easy to miss: one process may finish before another one starts.
 * There are two ways to bring them together, and each finds other errors:
 *
 * - together: before every write all processes wait for each other. All of them
 *   have asked "is this event new?" before any of them writes.
 * - one by one: every process stops before another query, and then they finish
 *   in turn. A later one has old answers to its first queries and fresh answers
 *   to the others, as if the other processes had run exactly in between.
 *
 * If a handler is safe because of a lock, the others never arrive, so the
 * waiting ends after a time limit. Processes see each other through small
 * files in a shared folder.
 */
final class MeetingPoint
{
    private int $place = 0;

    /** Once a process has waited in vain, it holds a lock and must not keep it any longer: the lock may expire. */
    private bool $hasGivenUp = false;

    /**
     * @param  int|null  $turn  0 for the first process in "one by one", null for "together"
     * @param  int  $stopBeforeQuery  where this process stops in "one by one"
     */
    public function __construct(
        private readonly string $folder,
        private readonly int $workers,
        private readonly int $waitMilliseconds,
        private readonly ?int $turn = null,
        private readonly int $stopBeforeQuery = 1,
    ) {}

    /**
     * @param  int  $number  1 for the first query of the handler
     */
    public function beforeQuery(int $number, bool $isWrite): void
    {
        if ($this->turn === null) {
            if ($isWrite) {
                $this->waitForEverybody();
            }

            return;
        }

        if ($number === $this->stopBeforeQuery && $this->waitForEverybody()) {
            $this->waitUntil(fn (): bool => $this->count('finished') >= $this->turn);
        }
    }

    /**
     * Nobody has to wait for a process that has finished.
     */
    public function finish(): void
    {
        $this->leaveMark('finished');
    }

    private function waitForEverybody(): bool
    {
        $this->place++;
        $this->leaveMark("place-{$this->place}");

        return $this->waitUntil(
            fn (): bool => $this->count("place-{$this->place}") + $this->count('finished') >= $this->workers,
        );
    }

    /**
     * When one process gives up waiting at a place, the others do not wait there either.
     *
     * @param  \Closure(): bool  $condition
     */
    private function waitUntil(\Closure $condition): bool
    {
        $start = microtime(true);

        while (! $condition()) {
            if ($this->hasGivenUp || $this->count("abandoned-{$this->place}") > 0) {
                return false;
            }

            if (microtime(true) - $start >= $this->waitMilliseconds / 1000) {
                $this->leaveMark("abandoned-{$this->place}");
                $this->hasGivenUp = true;

                return false;
            }

            usleep(1000);
        }

        return true;
    }

    private function count(string $mark): int
    {
        return count(glob("{$this->folder}/{$mark}.*") ?: []);
    }

    private function leaveMark(string $name): void
    {
        if (! is_dir($this->folder)) {
            @mkdir($this->folder, 0700, true);
        }

        touch("{$this->folder}/{$name}.".getmypid());
    }
}
