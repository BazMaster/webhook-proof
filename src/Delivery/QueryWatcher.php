<?php

declare(strict_types=1);

namespace WebhookProof\Delivery;

use Illuminate\Database\Connection;
use WeakMap;
use WebhookProof\Exceptions\SimulatedFailure;

/**
 * Sees every query of the handler before it runs.
 *
 * It lists the writes, and can stop the handler before a chosen write or make
 * it wait there for other processes.
 */
final class QueryWatcher
{
    private const string WRITE = '/^\s*(?:with\b.*?\)\s*)?(insert|replace|update|delete|merge|truncate)\b(?:\s+(?:ignore|into|from|table|only))*\s+([`"\[\]\w.]+)/is';

    /** @var WeakMap<Connection, bool> */
    private WeakMap $watched;

    private bool $active = false;

    private string $mainConnection = '';

    private ?int $failBeforeWrite = null;

    private ?MeetingPoint $meetingPoint = null;

    /** @var list<string> */
    private array $writes = [];

    /** @var list<string> */
    private array $foreignWrites = [];

    private bool $failureInjected = false;

    public function __construct()
    {
        $this->watched = new WeakMap;
    }

    public function watch(Connection $connection): void
    {
        if (isset($this->watched[$connection])) {
            return;
        }

        $this->watched[$connection] = true;
        $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection): void {
            if ($this->active) {
                $this->beforeQuery($query, (string) $connection->getName());
            }
        });
    }

    /**
     * @param  int|null  $failBeforeWrite  1 stops the handler before its first write
     */
    public function start(string $mainConnection, ?int $failBeforeWrite, ?MeetingPoint $meetingPoint): void
    {
        $this->active = true;
        $this->mainConnection = $mainConnection;
        $this->failBeforeWrite = $failBeforeWrite;
        $this->meetingPoint = $meetingPoint;
        $this->writes = [];
        $this->foreignWrites = [];
        $this->failureInjected = false;
    }

    public function stop(): void
    {
        $this->active = false;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * @return list<string>
     */
    public function writes(): array
    {
        return $this->writes;
    }

    /**
     * @return list<string>
     */
    public function foreignWrites(): array
    {
        return $this->foreignWrites;
    }

    public function failureInjected(): bool
    {
        return $this->failureInjected;
    }

    private function beforeQuery(string $query, string $connection): void
    {
        if (preg_match(self::WRITE, $query, $match) !== 1) {
            return;
        }

        $write = strtolower($match[1]).' '.str_replace(['`', '"', '[', ']'], '', $match[2]);

        if ($connection !== $this->mainConnection) {
            $this->foreignWrites[] = "{$write} ({$connection})";

            return;
        }

        $this->writes[] = $write;

        if (count($this->writes) === $this->failBeforeWrite) {
            $this->failureInjected = true;

            throw new SimulatedFailure("Webhook Proof stopped the handler before \"{$write}\".");
        }

        $this->meetingPoint?->arrive();
    }
}
