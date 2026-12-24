<?php

declare(strict_types=1);

namespace WebhookProof\Providers;

/**
 * Builds and signs events in the format of one webhook sender.
 */
interface Provider
{
    public function name(): string;

    /**
     * Builds an event with a new event id.
     *
     * @param  array<string, mixed>  $values  replace parts of the example event
     */
    public function event(string $type, array $values, int $createdAt): WebhookEvent;

    /**
     * Can the sender describe the same thing in two events with different ids?
     */
    public function hasEventIds(): bool;

    /**
     * Headers for one delivery. Called again for every retry, as a real sender does.
     *
     * @return array<string, string>
     */
    public function headers(string $body): array;

    /**
     * The secret that the application must use during the check, if there is one.
     */
    public function secret(): ?string;
}
