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
 * - one by one: all processes wait before their first write, and then finish in
 *   turn. The later ones act on an old answer, but read a fresh balance.
 *
 * If a handler is safe because of a lock, the others never arrive, so the
 * waiting ends after a time limit. Processes see each other through small
 * files in a shared folder.
 */
final class MeetingPoint
{
    /** A handler with many writes under one lock must not wait at each of them. */
    private const int LONGEST_TOTAL_WAIT = 3;

    private int $place = 0;

    private float $secondsLeft;

    /**
     * @param  int|null  $turn  0 for the first process in "one by one", null for "together"
     */
    public function __construct(
        private readonly string $folder,
        private readonly int $workers,
        private readonly int $waitMilliseconds,
        private readonly ?int $turn = null,
    ) {
        $this->secondsLeft = self::LONGEST_TOTAL_WAIT * $waitMilliseconds / 1000;
    }

    public function arrive(): void
    {
        $this->place++;

        if ($this->turn !== null && $this->place > 1) {
            return;
        }

        $this->leaveMark("place-{$this->place}");
        $everybodyIsHere = $this->waitUntil(
            fn (): bool => $this->count("place-{$this->place}") + $this->count('finished') >= $this->workers,
        );

        if ($this->turn !== null && $everybodyIsHere) {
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

    /**
     * When one process gives up waiting at a place, the others do not wait there either.
     *
     * @param  \Closure(): bool  $condition
     */
    private function waitUntil(\Closure $condition): bool
    {
        $start = microtime(true);
        $limit = min($this->waitMilliseconds / 1000, $this->secondsLeft);

        while (! $condition()) {
            if ($this->count("abandoned-{$this->place}") > 0) {
                return false;
            }

            if (microtime(true) - $start >= $limit) {
                $this->leaveMark("abandoned-{$this->place}");
                $this->secondsLeft -= $limit;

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
