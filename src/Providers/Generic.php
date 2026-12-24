<?php

declare(strict_types=1);

namespace WebhookProof\Providers;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Events of any other sender. The user describes the payload and the signature.
 */
final readonly class Generic implements Provider
{
    /**
     * @param  array<string, mixed>  $example
     * @param  (Closure(string): array<string, string>)|null  $sign  receives the body, returns headers
     * @param  string|null  $idKey  where the event id is, for example "id" or "meta.event_id"
     */
    public function __construct(
        private array $example,
        private ?Closure $sign = null,
        private ?string $idKey = null,
        private string $typeKey = 'type',
    ) {}

    public function name(): string
    {
        return 'webhook';
    }

    public function event(string $type, array $values, int $createdAt): WebhookEvent
    {
        $payload = array_replace_recursive($this->example, $values);
        Arr::set($payload, $this->typeKey, $type);

        if ($this->idKey !== null) {
            Arr::set($payload, $this->idKey, 'evt_proof_'.Str::random(16));
        }

        /** @var array<string, mixed> $payload */
        return new WebhookEvent($type, $payload);
    }

    public function hasEventIds(): bool
    {
        return $this->idKey !== null;
    }

    public function headers(string $body): array
    {
        return $this->sign === null ? [] : ($this->sign)($body);
    }

    public function secret(): null
    {
        return null;
    }
}
