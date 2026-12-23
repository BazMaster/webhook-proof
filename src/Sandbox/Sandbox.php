<?php

declare(strict_types=1);

namespace WebhookProof\Sandbox;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Factory;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Facade;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;

/**
 * Keeps the side effects of a handler inside this machine.
 *
 * Laravel builds its cache, queue and mail services from the configuration.
 * The sandbox changes the configuration and makes Laravel build them again,
 * and puts the old services back at the end.
 */
final class Sandbox
{
    private const string STORE = 'webhook-proof';

    /** Services that are built again after a change of the configuration. */
    private const array SERVICES = [
        'queue', 'queue.connection', 'mail.manager', 'mailer',
        BroadcastManager::class, ChannelManager::class,
        ...self::CACHE_SERVICES,
    ];

    private const array CACHE_SERVICES = ['cache', 'cache.store', RateLimiter::class];

    /** @var array<string, mixed> */
    private array $oldConfig = [];

    /** @var array<string, mixed> */
    private array $oldServices = [];

    private string $cacheName = '';

    private bool $oldHttpSetting = false;

    private ?FakeStripeApi $stripe = null;

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly Filesystem $files,
    ) {}

    public function enter(SandboxSettings $settings): void
    {
        $this->oldConfig = $this->config->all();

        foreach (self::SERVICES as $service) {
            if ($this->app->resolved($service)) {
                $this->oldServices[$service] = $this->app->make($service);
            }
        }

        $this->config->set($settings->secrets);
        $this->runJobsAtOnce();
        $this->keepMessagesInMemory();
        $this->blockHttp($settings);
        $this->rebuild(self::SERVICES);
    }

    /**
     * Gives the handler an empty cache, so that one scenario cannot help the next.
     */
    public function useEmptyCache(): void
    {
        $this->removeFolder();
        $this->useCache('webhook-proof-'.bin2hex(random_bytes(8)));
    }

    /**
     * Joins the cache of another process of the same check.
     */
    public function useCache(string $name): void
    {
        $this->cacheName = $name;
        $this->config->set('cache.prefix', $name.':');

        foreach (array_keys((array) $this->config->get('cache.stores', [])) as $store) {
            $this->config->set("cache.stores.{$store}.prefix", $name.':');

            if ($this->config->get("cache.stores.{$store}.driver") === 'file') {
                $this->config->set("cache.stores.{$store}.path", $this->folder().'/cache');
                $this->config->set("cache.stores.{$store}.lock_path", $this->folder().'/cache');
            }
        }

        // An "array" cache lives in one process. Locks need one that all processes share.
        $default = $this->config->get('cache.default');
        $driver = is_string($default) ? $this->config->get("cache.stores.{$default}.driver") : null;

        if ($default === self::STORE || in_array($driver, [null, 'null', 'array'], true)) {
            $this->config->set('cache.stores.'.self::STORE, ['driver' => 'file', 'path' => $this->folder().'/cache']);
            $this->config->set('cache.default', self::STORE);
        }

        $this->rebuild(self::CACHE_SERVICES);
    }

    public function cacheName(): string
    {
        return $this->cacheName;
    }

    public function stripe(): ?FakeStripeApi
    {
        return $this->stripe;
    }

    public function leave(): void
    {
        $this->removeFolder();
        $this->config->set($this->oldConfig);
        $this->rebuild(self::SERVICES);

        foreach ($this->oldServices as $service => $instance) {
            $this->app->instance($service, $instance);
        }

        $this->app->make(Factory::class)->preventStrayRequests($this->oldHttpSetting);

        if ($this->stripe !== null) {
            ApiRequestor::setHttpClient(CurlClient::instance());
            $this->stripe = null;
        }
    }

    private function removeFolder(): void
    {
        if ($this->cacheName !== '') {
            $this->files->deleteDirectory($this->folder());
        }
    }

    private function runJobsAtOnce(): void
    {
        foreach (array_keys((array) $this->config->get('queue.connections', [])) as $connection) {
            $this->config->set("queue.connections.{$connection}.driver", 'sync');
        }
    }

    private function keepMessagesInMemory(): void
    {
        foreach (array_keys((array) $this->config->get('mail.mailers', [])) as $mailer) {
            $this->config->set("mail.mailers.{$mailer}", ['transport' => 'array']);
        }

        foreach (array_keys((array) $this->config->get('broadcasting.connections', [])) as $connection) {
            $this->config->set("broadcasting.connections.{$connection}", ['driver' => 'null']);
        }
    }

    private function blockHttp(SandboxSettings $settings): void
    {
        $http = $this->app->make(Factory::class);
        $this->oldHttpSetting = $http->preventingStrayRequests();
        $http->preventStrayRequests();

        if (class_exists(ApiRequestor::class)) {
            $this->stripe = new FakeStripeApi($settings->stripeAnswers);
            ApiRequestor::setHttpClient($this->stripe);
        }
    }

    /**
     * @param  array<int, string>  $services
     */
    private function rebuild(array $services): void
    {
        foreach ($services as $service) {
            $this->app->forgetInstance($service);
            Facade::clearResolvedInstance($service);
        }
    }

    /**
     * A folder for temporary files, shared by all processes of one scenario.
     */
    public function folder(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.$this->cacheName;
    }
}
