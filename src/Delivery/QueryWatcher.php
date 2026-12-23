<?php

declare(strict_types=1);

namespace WebhookProof\Delivery;

use Illuminate\Database\Connection;
use Illuminate\Queue\SyncQueue;
use WeakMap;
use WebhookProof\Exceptions\SimulatedFailure;
use WebhookProof\Exceptions\UnsafeEnvironment;
use WebhookProof\Safety\EnvironmentGuard;

/**
 * Sees every query before it runs.
 *
 * During the whole check it refuses queries to a database that is not known to
 * be local. During a delivery it also lists the writes, and can stop the
 * handler before a chosen write or make it wait there for other processes.
 */
final class QueryWatcher
{
    private const string WRITE = '/^\s*(?:with\b.*?\)\s*)?(insert|replace|update|delete|merge|truncate)\b(?:\s+(?:ignore|into|from|table|only))*\s+([`"\[\]\w.]+)/is';

    /** @var WeakMap<Connection, bool> */
    private WeakMap $watched;

    /** @var WeakMap<Connection, string> connections that were refused, with the reason */
    private WeakMap $refused;

    /** @var WeakMap<Connection, bool> */
    private WeakMap $accepted;

    private bool $checking = false;

    private bool $delivering = false;

    private ?Connection $main = null;

    private ?string $refusal = null;

    private ?int $failBeforeWrite = null;

    private ?MeetingPoint $meetingPoint = null;

    private bool $failureInjected = false;

    private bool $failureInQueuedJob = false;

    private int $queries = 0;

    private ?int $readsBeforeFirstWrite = null;

    /** @var list<string> */
    private array $writes = [];

    /** @var list<string> */
    private array $foreignWrites = [];

    public function __construct(private readonly EnvironmentGuard $guard)
    {
        $this->watched = new WeakMap;
        $this->refused = new WeakMap;
        $this->accepted = new WeakMap;
    }

    public function beginCheck(Connection $main): void
    {
        $this->checking = true;
        $this->main = $main;
        $this->refusal = null;
        $this->foreignWrites = [];
        $this->watch($main);
    }

    public function endCheck(): void
    {
        $this->checking = false;
        $this->delivering = false;
        $this->main = null;
    }

    public function isChecking(): bool
    {
        return $this->checking;
    }

    /**
     * Laravel has no way to remove such a callback, so it is added once and
     * does nothing outside a check.
     */
    public function watch(Connection $connection): void
    {
        if (isset($this->watched[$connection])) {
            return;
        }

        $this->watched[$connection] = true;
        $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection): void {
            if ($this->checking) {
                $this->refuseUnsafe($connection);
                $this->beforeQuery($query, $connection);
            }
        });
    }

    public function isWatched(Connection $connection): bool
    {
        return isset($this->watched[$connection]);
    }

    /**
     * @param  int|null  $failBeforeWrite  1 stops the handler before its first write
     */
    public function startDelivery(?int $failBeforeWrite, ?MeetingPoint $meetingPoint): void
    {
        $this->delivering = true;
        $this->failBeforeWrite = $failBeforeWrite;
        $this->meetingPoint = $meetingPoint;
        $this->writes = [];
        $this->queries = 0;
        $this->readsBeforeFirstWrite = null;
        $this->failureInjected = false;
        $this->failureInQueuedJob = false;
    }

    public function stopDelivery(): void
    {
        $this->delivering = false;
    }

    /**
     * @return list<string>
     */
    public function writes(): array
    {
        return $this->writes;
    }

    public function readsBeforeFirstWrite(): int
    {
        return $this->readsBeforeFirstWrite ?? 0;
    }

    /**
     * Writes to tables that are not compared and not restored.
     *
     * @return list<string>
     */
    public function takeForeignWrites(): array
    {
        [$writes, $this->foreignWrites] = [$this->foreignWrites, []];

        return $writes;
    }

    public function failureInjected(): bool
    {
        return $this->failureInjected;
    }

    public function failureInQueuedJob(): bool
    {
        return $this->failureInQueuedJob;
    }

    /**
     * Why a database was refused during this check. The handler may have caught
     * the exception, so the check must ask for it.
     */
    public function refusal(): ?string
    {
        return $this->refusal;
    }

    /**
     * Laravel keeps a refused connection and returns it again, so every query
     * is checked and not only the first use.
     */
    private function refuseUnsafe(Connection $connection): void
    {
        if (isset($this->accepted[$connection])) {
            return;
        }

        try {
            if (isset($this->refused[$connection])) {
                throw new UnsafeEnvironment($this->refused[$connection]);
            }

            $this->guard->checkDatabase($connection);
            $this->accepted[$connection] = true;
        } catch (UnsafeEnvironment $exception) {
            $this->refused[$connection] = $exception->getMessage();
            $this->refusal ??= $exception->getMessage();

            throw $exception;
        }
    }

    private function beforeQuery(string $query, Connection $connection): void
    {
        if (preg_match(self::WRITE, $query, $match) !== 1) {
            $this->countQuery($connection, isWrite: false);

            return;
        }

        $table = str_replace(['`', '"', '[', ']'], '', $match[2]);
        $write = strtolower($match[1]).' '.$table;

        if ($connection !== $this->main && $connection->getName() !== $this->main?->getName()) {
            $this->foreignWrites[] = "{$write} (connection {$connection->getName()})";

            return;
        }

        if (str_contains($table, '.') && ! $this->isMainSchema(explode('.', $table)[0], $connection)) {
            $this->foreignWrites[] = $write;

            return;
        }

        if (! $this->delivering) {
            return;
        }

        $this->readsBeforeFirstWrite ??= $this->queries;
        $this->writes[] = $write;

        if (count($this->writes) === $this->failBeforeWrite) {
            $this->failureInjected = true;
            $this->failureInQueuedJob = $this->isInsideQueuedJob();

            throw new SimulatedFailure("Webhook Proof stopped the handler before \"{$write}\".");
        }

        $this->countQuery($connection, isWrite: true);
    }

    private function countQuery(Connection $connection, bool $isWrite): void
    {
        if ($this->delivering && $connection->getName() === $this->main?->getName()) {
            $this->queries++;
            $this->meetingPoint?->beforeQuery($this->queries, $isWrite);
        }
    }

    private function isMainSchema(string $schema, Connection $connection): bool
    {
        return in_array($schema, $connection->getSchemaBuilder()->getCurrentSchemaListing() ?? [], true);
    }

    /**
     * A real queue may try such a job again. Jobs sent with dispatchSync() or
     * dispatchAfterResponse() also pass the sync queue, but have no second try.
     */
    private function isInsideQueuedJob(): bool
    {
        $inQueue = false;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ($frame['function'] === 'dispatchSync') {
                return false;
            }

            $inQueue = $inQueue || ($frame['class'] ?? '') === SyncQueue::class;
        }

        return $inQueue;
    }
}
