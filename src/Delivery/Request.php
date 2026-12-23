<?php

declare(strict_types=1);

namespace WebhookProof\Delivery;

/**
 * One HTTP request with a webhook event.
 */
final readonly class Request
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $path,
        public string $body,
        public array $headers,
    ) {}
}
