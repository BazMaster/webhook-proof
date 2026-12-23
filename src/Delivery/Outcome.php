<?php

declare(strict_types=1);

namespace WebhookProof\Delivery;

/**
 * What the application did with one request.
 */
final readonly class Outcome
{
    /**
     * @param  int  $status  HTTP status, 0 when there was no response at all
     * @param  string|null  $error  the exception, if one was thrown
     * @param  list<string>  $writes  short descriptions such as "insert credits"
     * @param  list<string>  $foreignWrites  writes to other databases
     * @param  list<string>  $stripeWrites  calls that would change something at Stripe
     * @param  list<string>  $blockedCalls  requests to other services that were not allowed
     * @param  string|null  $refusal  why a database was refused
     */
    public function __construct(
        public int $status,
        public ?string $error = null,
        public array $writes = [],
        public array $foreignWrites = [],
        public array $stripeWrites = [],
        public array $blockedCalls = [],
        public bool $failureInjected = false,
        public bool $failureInQueuedJob = false,
        public ?string $refusal = null,
        public int $readsBeforeFirstWrite = 0,
    ) {}

    /**
     * The sender stops retrying after any 2xx response.
     */
    public function accepted(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function describe(): string
    {
        $status = $this->status === 0 ? 'no response' : "HTTP {$this->status}";

        return $this->error === null ? $status : "{$status}, {$this->error}";
    }
}
