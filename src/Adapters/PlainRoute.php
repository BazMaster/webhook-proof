<?php

declare(strict_types=1);

namespace WebhookProof\Adapters;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\Route;

/**
 * Any other route. The signing secret is looked for in the usual config keys.
 */
final readonly class PlainRoute implements Adapter
{
    public function __construct(private Repository $config) {}

    public function handles(Route $route): bool
    {
        return true;
    }

    public function secretKeys(Route $route): array
    {
        /** @var list<string> $keys */
        $keys = (array) $this->config->get('webhook-proof.secret_config_keys', []);

        return $keys;
    }

    public function logTables(): array
    {
        return [];
    }
}
