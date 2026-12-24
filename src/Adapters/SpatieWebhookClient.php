<?php

declare(strict_types=1);

namespace WebhookProof\Adapters;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;

/**
 * Routes made with Route::webhooks() from spatie/laravel-webhook-client.
 */
final readonly class SpatieWebhookClient implements Adapter
{
    private const string ROUTE_PREFIX = 'webhook-client-';

    public function __construct(private Repository $config) {}

    public function handles(Route $route): bool
    {
        return str_starts_with((string) $route->getName(), self::ROUTE_PREFIX);
    }

    public function secretKeys(Route $route): array
    {
        $name = Str::after((string) $route->getName(), self::ROUTE_PREFIX);
        $keys = [];

        foreach ((array) $this->config->get('webhook-client.configs', []) as $index => $config) {
            if (is_array($config) && ($config['name'] ?? null) === $name) {
                $keys[] = "webhook-client.configs.{$index}.signing_secret";
            }
        }

        return $keys;
    }

    public function logTables(): array
    {
        return ['webhook_calls'];
    }
}
