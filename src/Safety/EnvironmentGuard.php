<?php

declare(strict_types=1);

namespace WebhookProof\Safety;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\ConfigurationUrlParser;
use WebhookProof\Exceptions\UnsafeEnvironment;

/**
 * Refuses to run anywhere that might hold real data.
 *
 * The rule is "refuse when in doubt": a host must be known to be local,
 * and nothing in the setup may look like production.
 */
final readonly class EnvironmentGuard
{
    private const array ALLOWED_ENVIRONMENTS = ['testing', 'local'];

    /** Local addresses and the usual service names in Docker Compose and Laravel Sail. */
    private const array LOCAL_HOSTS = [
        'localhost', '127.0.0.1', '::1', 'host.docker.internal',
        'mysql', 'mariadb', 'pgsql', 'postgres', 'postgresql', 'db', 'database',
    ];

    private const array LOCAL_SOCKET_FOLDERS = ['/tmp/', '/var/run/', '/run/', '/var/lib/mysql/', '/var/mysql/'];

    private const string PRODUCTION_WORD = '(prod|production|prd|live|staging)';

    public function __construct(
        private Application $app,
        private Repository $config,
    ) {}

    public function checkEnvironment(): void
    {
        $environment = $this->app->environment();

        if (! in_array($environment, self::ALLOWED_ENVIRONMENTS, true)) {
            throw new UnsafeEnvironment(
                "Webhook Proof changes the database, so it runs only in the \"testing\" and \"local\" environments. This is \"{$environment}\"."
            );
        }

        $liveKey = $this->findLiveStripeKey($this->config->all());

        if ($liveKey !== null) {
            throw new UnsafeEnvironment(
                "The setting \"{$liveKey}\" holds a live Stripe key. Webhook Proof runs only with test keys."
            );
        }
    }

    public function checkDatabase(Connection $connection): void
    {
        $name = (string) $connection->getName();
        $config = $connection->getConfig();
        $this->checkSettings(
            [...(is_array($config) ? $config : []), 'database' => $connection->getDatabaseName(), 'driver' => $connection->getDriverName()],
            $name,
        );

        // The connection object does not know everything: separate read and write servers
        // are only in the configuration, and so are new settings after DB::reconnect().
        $current = $this->currentSettings($name);

        if ($current !== []) {
            $this->checkSettings($current, $name);
        }
    }

    /**
     * Changes whenever a connection may lead to another server.
     */
    public function fingerprint(Connection $connection): string
    {
        $link = $connection->getRawPdo();

        return (is_object($link) ? spl_object_id($link) : 'none').serialize($this->currentSettings((string) $connection->getName()));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function currentSettings(string $name): array
    {
        $settings = $this->config->get("database.connections.{$name}");

        if (! is_array($settings)) {
            return [];
        }

        $settings = (new ConfigurationUrlParser)->parseConfiguration($settings);
        $keys = ['driver', 'database', 'host', 'unix_socket', 'read', 'write'];

        return array_intersect_key($settings, array_flip($keys));
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function checkSettings(array $config, string $name): void
    {
        foreach ($this->values($config, 'database') as $database) {
            if ($this->looksLikeProduction($database)) {
                throw new UnsafeEnvironment("The database \"{$database}\" (connection \"{$name}\") looks like a production or staging one.");
            }
        }

        if (($config['driver'] ?? null) === 'sqlite') {
            return;
        }

        $hosts = $this->values($config, 'host');
        $sockets = $this->values($config, 'unix_socket');

        if ($hosts === [] && $sockets === []) {
            throw new UnsafeEnvironment("The connection \"{$name}\" has no host, so Webhook Proof cannot tell where its data is.");
        }

        foreach ($hosts as $host) {
            $this->checkHost($host, $name);
        }

        foreach ($sockets as $socket) {
            $this->checkSocket($socket, $name);
        }
    }

    private function checkHost(string $host, string $connection): void
    {
        $host = strtolower(trim($host, '[] '));

        if ($this->looksLikeProduction($host)) {
            throw new UnsafeEnvironment("The database host \"{$host}\" (connection \"{$connection}\") looks like a production or staging one.");
        }

        /** @var list<string> $allowed */
        $allowed = (array) $this->config->get('webhook-proof.allowed_hosts', []);
        $isLocal = in_array($host, self::LOCAL_HOSTS, true)
            || str_ends_with($host, '.localhost')
            || in_array($host, array_map(strtolower(...), $allowed), true);

        if (! $isLocal) {
            throw new UnsafeEnvironment(
                "The database host \"{$host}\" (connection \"{$connection}\") is not known to be local. "
                .'If it holds only test data, add it to "allowed_hosts" in config/webhook-proof.php.'
            );
        }
    }

    private function checkSocket(string $socket, string $connection): void
    {
        foreach (self::LOCAL_SOCKET_FOLDERS as $folder) {
            if (str_starts_with($socket, $folder) && ! str_contains($socket, '..')) {
                return;
            }
        }

        throw new UnsafeEnvironment("The database socket \"{$socket}\" (connection \"{$connection}\") is not known to be local.");
    }

    /**
     * All values of a setting, including those of separate read and write servers.
     *
     * @param  array<array-key, mixed>  $config
     * @return list<string>
     */
    private function values(array $config, string $key): array
    {
        $found = [];

        array_walk_recursive($config, function (mixed $value, int|string $path) use (&$found, $key): void {
            if ($path === $key && is_string($value) && $value !== '') {
                $found[] = $value;
            }
        });

        // A host can also be a list: 'host' => ['10.0.0.1', '10.0.0.2'].
        foreach ([$config, $config['read'] ?? null, $config['write'] ?? null] as $part) {
            if (is_array($part) && is_array($part[$key] ?? null)) {
                $found = [...$found, ...array_values(array_filter($part[$key], is_string(...)))];
            }
        }

        return array_values(array_unique($found));
    }

    private function looksLikeProduction(string $name): bool
    {
        $word = self::PRODUCTION_WORD;

        // "shop_prod", "live-shop", "shopprod" and "production2", but not "products".
        return preg_match("/(^|[^a-z]){$word}([^a-z]|$)|prod(uction)?\d*$/i", $name) === 1;
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function findLiveStripeKey(array $config, string $path = ''): ?string
    {
        foreach ($config as $key => $value) {
            if (is_string($value) && preg_match('/^(sk|rk|pk)_live_/', $value) === 1) {
                return $path.$key;
            }

            $found = is_array($value) ? $this->findLiveStripeKey($value, $path.$key.'.') : null;

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
