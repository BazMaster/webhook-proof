<?php

declare(strict_types=1);

namespace WebhookProof;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use WebhookProof\Providers\Generic;
use WebhookProof\Providers\Stripe;

/**
 * The entry point for tests and for the file with named checks.
 */
final class WebhookProof
{
    /**
     * Checks how a Stripe event is handled.
     */
    public static function stripe(string $type): Proof
    {
        return new Proof(self::app(), new Stripe, $type);
    }

    /**
     * Checks how an event of any other sender is handled.
     *
     * @param  array<string, mixed>  $example  a payload as the sender would send it
     * @param  (Closure(string): array<string, string>)|null  $sign  receives the request body, returns the signature headers
     * @param  string|null  $idKey  where the event id is in the payload, for example "id"
     * @param  string  $typeKey  where the event type is in the payload
     */
    public static function route(
        string $path,
        string $type,
        array $example = [],
        ?Closure $sign = null,
        ?string $idKey = null,
        string $typeKey = 'type',
    ): Proof {
        return (new Proof(self::app(), new Generic($example, $sign, $idKey, $typeKey), $type))->at($path);
    }

    /**
     * Gives a check a name for `php artisan webhook:proof {name}`.
     *
     * @param  Closure(): Proof  $check
     */
    public static function define(string $name, Closure $check): void
    {
        self::app()->make(Definitions::class)->add($name, $check);
    }

    private static function app(): Application
    {
        /** @var Application $app */
        $app = Container::getInstance();

        return $app;
    }
}
