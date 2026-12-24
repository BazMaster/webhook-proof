<?php

declare(strict_types=1);

namespace WebhookProof;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Assert;
use WebhookProof\Adapters\RouteFinder;
use WebhookProof\Comparison\Comparator;
use WebhookProof\Comparison\TableRules;
use WebhookProof\Delivery\Courier;
use WebhookProof\Delivery\QueryWatcher;
use WebhookProof\Delivery\WorkerPool;
use WebhookProof\Exceptions\CannotProve;
use WebhookProof\Exceptions\UnsafeEnvironment;
use WebhookProof\Providers\Provider;
use WebhookProof\Providers\StripeExamples;
use WebhookProof\Report\Report;
use WebhookProof\Report\Result;
use WebhookProof\Report\Status;
use WebhookProof\Safety\Cleanup;
use WebhookProof\Safety\EnvironmentGuard;
use WebhookProof\Sandbox\Sandbox;
use WebhookProof\Sandbox\SandboxSettings;
use WebhookProof\Scenarios\Concurrent;
use WebhookProof\Scenarios\Duplicate;
use WebhookProof\Scenarios\OutOfOrder;
use WebhookProof\Scenarios\RetryAfterFailure;
use WebhookProof\Scenarios\SameObjectNewEvent;
use WebhookProof\Scenarios\Scenario;
use WebhookProof\Snapshot\Database;

/**
 * Describes one check: which event, which route, which starting rows.
 */
final class Proof
{
    /** @var array<string, mixed> */
    private array $values = [];

    /** @var list<array{type: string, values: array<string, mixed>}> */
    private array $before = [];

    /** @var list<array{type: string, values: array<string, mixed>}> */
    private array $after = [];

    /** @var (Closure(): mixed)|null */
    private ?Closure $given = null;

    private ?string $path = null;

    /** @var array<string, array<string, mixed>> */
    private array $stripeAnswers = [];

    /** @var list<string> */
    private array $ignoredTables = [];

    /** @var list<string> */
    private array $ignoredColumns = [];

    /** @var list<string> */
    private array $skipped = [];

    private ?string $only = null;

    private bool $strict = false;

    public function __construct(
        private readonly Application $app,
        private readonly Provider $provider,
        private readonly string $type,
    ) {}

    /**
     * The path of the webhook route. Without it the route is guessed.
     */
    public function at(string $path): self
    {
        $this->path = '/'.ltrim($path, '/');

        return $this;
    }

    /**
     * Replaces parts of the example event. For Stripe these are fields of `data.object`.
     *
     * @param  array<string, mixed>  $values
     */
    public function with(array $values): self
    {
        $this->values = array_replace_recursive($this->values, $values);

        return $this;
    }

    /**
     * Creates the rows that the handler needs. They are removed after the check.
     *
     * An array returned by the callback is used as in `with()`.
     *
     * @param  Closure(): mixed  $callback
     */
    public function given(Closure $callback): self
    {
        $this->given = $callback;

        return $this;
    }

    /**
     * An event that normally arrives before the checked one. Used by "out of order".
     *
     * @param  array<string, mixed>  $values
     */
    public function precededBy(string $type, array $values = []): self
    {
        $this->before[] = ['type' => $type, 'values' => $values];

        return $this;
    }

    /**
     * An event that normally arrives after the checked one. Used by "out of order".
     *
     * @param  array<string, mixed>  $values
     */
    public function followedBy(string $type, array $values = []): self
    {
        $this->after[] = ['type' => $type, 'values' => $values];

        return $this;
    }

    /**
     * Example answers for a handler that calls the Stripe API.
     *
     * @param  array<string, array<string, mixed>>  $answers  "GET /v1/subscriptions/sub_1" => response
     */
    public function stripeAnswers(array $answers): self
    {
        $this->stripeAnswers = [...$this->stripeAnswers, ...$answers];

        return $this;
    }

    /**
     * Tables where extra rows are normal, such as logs. "*" matches any text.
     */
    public function ignoreTables(string ...$tables): self
    {
        $this->ignoredTables = [...$this->ignoredTables, ...array_values($tables)];

        return $this;
    }

    /**
     * Columns that do not matter: "column" or "table.column".
     */
    public function ignoreColumns(string ...$columns): self
    {
        $this->ignoredColumns = [...$this->ignoredColumns, ...array_values($columns)];

        return $this;
    }

    /**
     * Skips the scenario that needs several processes and a real database.
     */
    public function withoutConcurrency(): self
    {
        $this->skipped[] = 'concurrent duplicates';

        return $this;
    }

    /**
     * Runs one scenario and skips the others. Useful while you fix one problem.
     */
    public function only(string $scenario): self
    {
        $names = array_map(fn (Scenario $known): string => $known->name(), $this->scenarios());

        if (! in_array($scenario, $names, true)) {
            throw new InvalidArgumentException("There is no scenario named \"{$scenario}\". Known scenarios: \"".implode('", "', $names).'".');
        }

        $this->only = $scenario;

        return $this;
    }

    /**
     * Treats "check this" as a failure.
     */
    public function strict(bool $strict = true): self
    {
        $this->strict = $strict;

        return $this;
    }

    public function isStrict(): bool
    {
        return $this->strict;
    }

    /**
     * Fails the current test when the handler is not safe.
     */
    public function assertSafe(): void
    {
        $report = $this->run();

        Assert::assertTrue($report->isSafe($this->strict), $this->explain($report));
    }

    /**
     * Passes when at least one scenario fails. Useful to show that a bug exists.
     */
    public function assertUnsafe(): void
    {
        $report = $this->run();

        Assert::assertTrue($report->has(Status::Fail), "No scenario failed.\n\n".$report->toText());
    }

    /**
     * @param  (Closure(string): void)|null  $onScenario  called with the name of each scenario before it runs
     */
    public function run(?Closure $onScenario = null): Report
    {
        $config = $this->app->make(Repository::class);
        $guard = $this->app->make(EnvironmentGuard::class);
        $guard->checkEnvironment();

        $databases = $this->app->make(DatabaseManager::class);
        $connection = $databases->connection();

        foreach ($databases->getConnections() as $open) {
            $guard->checkDatabase($open);
        }

        $finder = $this->app->make(RouteFinder::class);
        $path = $this->path ?? $finder->guessPath($this->provider->name());
        $route = $finder->route($path);
        $adapter = $finder->adapterFor($route);

        /** @var int $maxRows */
        $maxRows = $config->get('webhook-proof.max_rows_per_table', 10_000);
        $database = new Database($connection, $maxRows);
        $original = $database->snapshot();
        $watcher = $this->app->make(QueryWatcher::class);
        $openTransactions = $connection->transactionLevel();
        $sandbox = $this->app->make(Sandbox::class);
        $settings = new SandboxSettings($this->secrets($adapter->secretKeys($route)), $this->stripeAnswers);

        $cleanup = new Cleanup(function () use ($sandbox, $watcher, $connection, $openTransactions, $database, $original): void {
            $watcher->endCheck();

            try {
                $sandbox->leave();
            } finally {
                $this->closeTransactions($connection, $openTransactions);
                $database->restore($original);
            }
        });

        try {
            $watcher->beginCheck($connection);
            $sandbox->enter($settings);
            $sandbox->useEmptyCache();
            $given = $this->given === null ? null : ($this->given)();
            $foreignWrites = $watcher->takeForeignWrites();

            if ($watcher->refusal() !== null) {
                throw new UnsafeEnvironment($watcher->refusal());
            }

            /** @var array{tables?: list<string>, columns?: list<string>} $ignore */
            $ignore = (array) $config->get('webhook-proof.ignore', []);
            $lab = new Lab(
                $connection,
                $database,
                new Comparator(new TableRules(
                    [...($ignore['tables'] ?? []), ...$adapter->logTables(), ...$this->ignoredTables],
                    [...($ignore['columns'] ?? []), ...$this->ignoredColumns],
                )),
                $this->app->make(Courier::class),
                $this->app->make(WorkerPool::class),
                $sandbox,
                $settings,
                $this->provider,
                $path,
                $this->events(is_array($given) ? $given : []),
                count($this->before),
                $this->number('race_wait_milliseconds', 2000),
            );

            [$results, $seconds] = $this->runScenarios($lab, $onScenario);
            $foreignWrites = array_unique([...$foreignWrites, ...$lab->foreignWrites()]);
            $uncomparable = $lab->uncomparable();

            if ($foreignWrites !== []) {
                $results['other databases'] = Result::check('not compared and not restored: '.implode(', ', $foreignWrites));
            }

            if ($uncomparable['numbers'] !== []) {
                $results['changing numbers'] = Result::check(
                    'not compared, because the same event gave different values: '.implode(', ', $uncomparable['numbers']),
                );
            }

            return new Report("{$this->type} → {$path}", $results, $uncomparable['others'], $seconds);
        } finally {
            $cleanup->run();
        }
    }

    /**
     * A signal can arrive between "begin" in the database and the moment when
     * Laravel counts the transaction, so the database itself is asked too.
     */
    private function closeTransactions(Connection $connection, int $openBefore): void
    {
        if ($connection->transactionLevel() > $openBefore) {
            $connection->rollBack($openBefore);
        }

        $pdo = $connection->getRawPdo();

        if ($openBefore === 0 && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    /**
     * @param  (Closure(string): void)|null  $onScenario
     * @return array{array<string, Result>, array<string, float>} results and seconds, by scenario name
     */
    private function runScenarios(Lab $lab, ?Closure $onScenario): array
    {
        $results = [];
        $seconds = [];

        foreach ($this->scenarios() as $scenario) {
            $name = $scenario->name();

            if (in_array($name, $this->skipped, true) || ($this->only !== null && $name !== $this->only)) {
                $results[$name] = Result::skipped();

                continue;
            }

            if ($onScenario !== null) {
                $onScenario($name);
            }

            // Not the clock of Laravel, because it is moved during a check.
            $start = hrtime(true);
            $results[$name] = $scenario->run($lab);
            $seconds[$name] = (hrtime(true) - $start) / 1e9;
        }

        // The one chosen scenario may have nothing to do. That is not a pass.
        if ($this->only !== null && in_array($results[$this->only]->status, [Status::NotNeeded, Status::Skipped], true)) {
            throw new CannotProve("No scenario was checked. \"{$this->only}\": {$results[$this->only]->messages[0]}.");
        }

        return [$results, $seconds];
    }

    /**
     * @return list<Scenario>
     */
    private function scenarios(): array
    {
        return [
            new Duplicate,
            new SameObjectNewEvent,
            new Concurrent($this->number('workers', 4)),
            new OutOfOrder,
            new RetryAfterFailure($this->number('max_failure_places', 25)),
        ];
    }

    /**
     * All events in their normal order. Values from `with()` and `given()`
     * describe the checked object, so other kinds of objects get only the
     * customer and the metadata.
     *
     * @param  array<array-key, mixed>  $given
     * @return list<array{type: string, values: array<string, mixed>}>
     */
    private function events(array $given): array
    {
        /** @var array<string, mixed> $values */
        $values = array_replace_recursive($given, $this->values);
        $shared = array_intersect_key($values, ['customer' => true, 'metadata' => true]);
        $complete = fn (array $event): array => [
            'type' => $event['type'],
            'values' => array_replace_recursive(
                StripeExamples::kind($event['type']) === StripeExamples::kind($this->type) ? $values : $shared,
                $event['values'],
            ),
        ];

        return [
            ...array_map($complete, $this->before),
            ['type' => $this->type, 'values' => $values],
            ...array_map($complete, $this->after),
        ];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private function secrets(array $keys): array
    {
        $secret = $this->provider->secret();

        return $secret === null ? [] : array_fill_keys($keys, $secret);
    }

    private function number(string $setting, int $default): int
    {
        $value = $this->app->make(Repository::class)->get("webhook-proof.{$setting}", $default);

        return is_numeric($value) ? (int) $value : throw new CannotProve("The setting \"webhook-proof.{$setting}\" must be a number.");
    }

    private function explain(Report $report): string
    {
        $advice = $report->has(Status::NotChecked) && ! $report->has(Status::Skipped)
            ? "\n\nOne scenario could not run, so this is not a pass. If you accept that, add ->withoutConcurrency()."
            : '';

        return "The webhook handler is not proven safe.\n\n".$report->toText().$advice;
    }
}
