<?php

declare(strict_types=1);

namespace WebhookProof\Adapters;

use Illuminate\Routing\Route;

/**
 * Knows how one kind of webhook route is configured.
 */
interface Adapter
{
    public function handles(Route $route): bool;

    /**
     * Config keys that hold the signing secret of this route.
     *
     * @return list<string>
     */
    public function secretKeys(Route $route): array;

    /**
     * Tables where a new row for every delivery is normal.
     *
     * @return list<string>
     */
    public function logTables(): array;
}
