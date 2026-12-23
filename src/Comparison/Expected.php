<?php

declare(strict_types=1);

namespace WebhookProof\Comparison;

use WebhookProof\Snapshot\Snapshot;

/**
 * The result of normal deliveries: every event once and in order.
 */
final readonly class Expected
{
    /**
     * @param  list<string>  $stripeWrites
     * @param  list<string>  $foreignWrites
     */
    public function __construct(
        public Snapshot $start,
        public Snapshot $end,
        public Noise $noise,
        public array $stripeWrites,
        public array $foreignWrites,
        public int $writeCount,
    ) {}
}
