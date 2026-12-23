<?php

declare(strict_types=1);

namespace WebhookProof\Comparison;

final readonly class Difference
{
    /**
     * @param  bool  $certain  false when the difference may be normal, as in a log table
     * @param  bool  $tooMuch  more rows or a higher number than expected
     */
    public function __construct(
        public string $message,
        public bool $certain,
        public bool $tooMuch = false,
    ) {}
}
