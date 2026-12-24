<?php

declare(strict_types=1);

namespace WebhookProof\Providers;

use InvalidArgumentException;

/**
 * One event as the payment service would send it.
 */
final readonly class WebhookEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $type,
        public array $payload,
    ) {}

    public function body(): string
    {
        $body = json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return $body !== false ? $body : throw new InvalidArgumentException("The payload of \"{$this->type}\" cannot be written as JSON.");
    }
}
