<?php

declare(strict_types=1);

namespace WebhookProof\Adapters;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpException;
use WebhookProof\Exceptions\CannotProve;

/**
 * Finds the webhook route and the adapter that understands it.
 */
final readonly class RouteFinder
{
    public function __construct(
        private Router $router,
        private Repository $config,
    ) {}

    /**
     * The only POST route that looks like a webhook of this sender.
     */
    public function guessPath(string $sender): string
    {
        $paths = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $description = strtolower($route->uri().' '.$route->getName().' '.$route->getActionName());

            if (in_array('POST', $route->methods(), true)
                && str_contains($description, 'hook')
                && str_contains($description, $sender)
                && ! str_contains($route->uri(), '{')) {
                $paths[] = '/'.ltrim($route->uri(), '/');
            }
        }

        $paths = array_values(array_unique($paths));

        return match (count($paths)) {
            1 => $paths[0],
            0 => throw new CannotProve("No POST route for {$sender} webhooks was found. Name it with ->at('/your/route') or --url=/your/route."),
            default => throw new CannotProve('Several webhook routes were found: '.implode(', ', $paths).'. Choose one with ->at() or --url.'),
        };
    }

    public function route(string $path): Route
    {
        try {
            return $this->router->getRoutes()->match(Request::create($path, 'POST'));
        } catch (HttpException) {
            throw new CannotProve("The application has no POST route for \"{$path}\".");
        }
    }

    public function adapterFor(Route $route): Adapter
    {
        foreach ([new Cashier, new SpatieWebhookClient($this->config)] as $adapter) {
            if ($adapter->handles($route)) {
                return $adapter;
            }
        }

        return new PlainRoute($this->config);
    }
}
