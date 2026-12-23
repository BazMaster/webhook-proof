<?php

declare(strict_types=1);

namespace WebhookProof\Adapters;

use Illuminate\Routing\Route;

/**
 * Laravel Cashier, including your own controller that extends Cashier's.
 */
final readonly class Cashier implements Adapter
{
    public function handles(Route $route): bool
    {
        $controller = $route->getControllerClass();

        return $route->getName() === 'cashier.webhook'
            || ($controller !== null && is_a($controller, 'Laravel\Cashier\Http\Controllers\WebhookController', true));
    }

    public function secretKeys(Route $route): array
    {
        return ['cashier.webhook.secret'];
    }

    public function logTables(): array
    {
        return [];
    }
}
