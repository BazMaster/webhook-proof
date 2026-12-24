<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Unit;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use WebhookProof\Exceptions\UnsafeEnvironment;
use WebhookProof\Safety\EnvironmentGuard;

final class EnvironmentGuardTest extends TestCase
{
    use WithWorkbench;

    #[DataProvider('allowedEnvironments')]
    public function test_it_runs_in_testing_and_local(string $environment): void
    {
        $this->app['env'] = $environment;

        $this->app->make(EnvironmentGuard::class)->checkEnvironment();

        $this->addToAssertionCount(1);
    }

    /** @return iterable<array{string}> */
    public static function allowedEnvironments(): iterable
    {
        yield ['testing'];
        yield ['local'];
    }

    #[DataProvider('otherEnvironments')]
    public function test_it_refuses_every_other_environment(string $environment): void
    {
        $this->app['env'] = $environment;

        $this->expectException(UnsafeEnvironment::class);
        $this->app->make(EnvironmentGuard::class)->checkEnvironment();
    }

    /** @return iterable<array{string}> */
    public static function otherEnvironments(): iterable
    {
        yield ['production'];
        yield ['staging'];
        yield ['Local'];
        yield [''];
    }

    public function test_it_refuses_a_live_stripe_key_anywhere_in_the_configuration(): void
    {
        config(['services.billing.accounts' => [['secret' => 'sk_live_invented']]]);

        $this->expectExceptionObject(new UnsafeEnvironment(
            'The setting "services.billing.accounts.0.secret" holds a live Stripe key. Webhook Proof runs only with test keys.'
        ));
        $this->app->make(EnvironmentGuard::class)->checkEnvironment();
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('localDatabases')]
    public function test_it_accepts_local_databases(string $database, array $config): void
    {
        $this->guardDatabase($database, $config);

        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function localDatabases(): iterable
    {
        yield 'loopback' => ['shop', ['host' => '127.0.0.1']];
        yield 'IPv6 loopback' => ['shop', ['host' => '::1']];
        yield 'Docker service' => ['shop_test', ['host' => 'mysql']];
        yield 'the word products is fine' => ['products', ['host' => 'localhost']];
        yield 'local socket' => ['shop', ['unix_socket' => '/var/run/mysqld/mysqld.sock']];
        yield 'allowed by the user' => ['shop', ['host' => 'Test-Server.example']];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('doubtfulDatabases')]
    public function test_it_refuses_doubtful_databases(string $database, array $config): void
    {
        $this->expectException(UnsafeEnvironment::class);
        $this->guardDatabase($database, $config);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function doubtfulDatabases(): iterable
    {
        yield 'remote name' => ['shop', ['host' => 'db.example.com']];
        yield 'remote address' => ['shop', ['host' => '203.0.113.7']];
        yield 'private network' => ['shop', ['host' => '10.0.0.5']];
        yield 'cloud socket' => ['shop', ['unix_socket' => '/cloudsql/project:region:shop']];
        yield 'socket path that leaves the folder' => ['shop', ['unix_socket' => '/tmp/../cloudsql/shop']];
        yield 'nothing known' => ['shop', []];
        yield 'one of the hosts is remote' => ['shop', ['host' => ['127.0.0.1', 'db.example.com']]];
        yield 'write server is remote' => ['shop', ['host' => 'localhost', 'write' => ['host' => ['db.example.com']]]];
        yield 'read server is remote' => ['shop', ['host' => 'localhost', 'read' => ['host' => 'db.example.com']]];
        yield 'name with prod' => ['shop_prod', ['host' => 'localhost']];
        yield 'name with production' => ['production', ['host' => 'localhost']];
        yield 'name that ends with prod' => ['shopprod', ['host' => 'localhost']];
        yield 'name with live' => ['live-shop', ['host' => 'localhost']];
        yield 'name with staging' => ['shop_staging', ['host' => 'localhost']];
        yield 'allowed host that looks like production' => ['shop', ['host' => 'prod-db.example']];
    }

    public function test_a_file_database_is_checked_by_name(): void
    {
        $guard = $this->app->make(EnvironmentGuard::class);
        $guard->checkDatabase(new SQLiteConnection(fn () => null, '/app/database/database.sqlite', '', ['name' => 'sqlite', 'driver' => 'sqlite']));

        $this->expectException(UnsafeEnvironment::class);
        $guard->checkDatabase(new SQLiteConnection(fn () => null, '/data/production.sqlite', '', ['name' => 'sqlite', 'driver' => 'sqlite']));
    }

    /** @param array<string, mixed> $config */
    private function guardDatabase(string $database, array $config): void
    {
        config(['webhook-proof.allowed_hosts' => ['test-server.example', 'prod-db.example']]);

        $connection = new MySqlConnection(fn () => null, $database, '', ['name' => 'mysql', 'driver' => 'mysql', ...$config]);

        $this->app->make(EnvironmentGuard::class)->checkDatabase($connection);
    }
}
