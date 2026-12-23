<?php

declare(strict_types=1);

namespace WebhookProof;

use Closure;

/**
 * Named checks for the console command.
 */
final class Definitions
{
    /** @var array<string, Closure(): Proof> */
    private array $checks = [];

    /**
     * @param  Closure(): Proof  $check
     */
    public function add(string $name, Closure $check): void
    {
        $this->checks[$name] = $check;
    }

    public function get(string $name): ?Proof
    {
        return isset($this->checks[$name]) ? ($this->checks[$name])() : null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->checks);
    }
}
