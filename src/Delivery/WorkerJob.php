<?php

declare(strict_types=1);

namespace WebhookProof\Delivery;

use WebhookProof\Sandbox\SandboxSettings;

/**
 * Everything a worker process needs to know. It is sent through standard
 * input, so database passwords are never written to a file or to the process list.
 */
final readonly class WorkerJob
{
    /**
     * @param  array<array-key, mixed>  $connectionConfig
     */
    public function __construct(
        public Request $request,
        public SandboxSettings $settings,
        public string $cacheName,
        public string $connection,
        public array $connectionConfig,
        public string $meetingFolder,
        public int $workers,
        public int $waitMilliseconds,
        public ?string $frozenTime = null,
        public ?int $turn = null,
        public int $stopBeforeQuery = 1,
    ) {}

    /**
     * The same job for a process that stops before one of its queries and finishes in its turn.
     */
    public function withTurn(int $turn, int $stopBeforeQuery): self
    {
        return new self(
            $this->request, $this->settings, $this->cacheName, $this->connection, $this->connectionConfig,
            $this->meetingFolder, $this->workers, $this->waitMilliseconds, $this->frozenTime, $turn, $stopBeforeQuery,
        );
    }

    public function encode(): string
    {
        return base64_encode(serialize($this));
    }

    public static function decode(string $line): self
    {
        $job = @unserialize(
            (string) base64_decode(trim($line), true),
            ['allowed_classes' => [self::class, Request::class, SandboxSettings::class]],
        );

        return $job instanceof self ? $job : throw new \InvalidArgumentException('This command is used only by webhook:proof.');
    }
}
