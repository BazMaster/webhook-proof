<?php

declare(strict_types=1);

namespace WebhookProof;

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use WebhookProof\Comparison\Comparator;
use WebhookProof\Comparison\Difference;
use WebhookProof\Comparison\Expected;
use WebhookProof\Comparison\Noise;
use WebhookProof\Delivery\Courier;
use WebhookProof\Delivery\Outcome;
use WebhookProof\Delivery\Request;
use WebhookProof\Delivery\WorkerJob;
use WebhookProof\Delivery\WorkerPool;
use WebhookProof\Exceptions\CannotProve;
use WebhookProof\Exceptions\UnsafeEnvironment;
use WebhookProof\Providers\Provider;
use WebhookProof\Providers\WebhookEvent;
use WebhookProof\Sandbox\Sandbox;
use WebhookProof\Sandbox\SandboxSettings;
use WebhookProof\Snapshot\Database;
use WebhookProof\Snapshot\Snapshot;

/**
 * The place where scenarios run: it delivers events, resets the data and
 * compares the result with the expected one.
 */
final class Lab
{
    /** How many times a rejected event is delivered again. Stripe retries for days. */
    private const int RETRIES = 3;

    private readonly Snapshot $start;

    private readonly Expected $expectedOfMainEvent;

    private ?Expected $expectedOfAllEvents = null;

    /** @var list<string> */
    private array $stripeWrites = [];

    /** @var list<string> */
    private array $foreignWrites = [];

    /**
     * @param  list<array{type: string, values: array<string, mixed>}>  $events  in their normal order
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Database $database,
        private readonly Comparator $comparator,
        private readonly Courier $courier,
        private readonly WorkerPool $workers,
        private readonly Sandbox $sandbox,
        private readonly SandboxSettings $settings,
        private readonly Provider $provider,
        private readonly string $path,
        private readonly array $events,
        private readonly int $mainEvent,
        private readonly int $waitMilliseconds,
    ) {
        $this->start = $database->snapshot();

        // Learning delivers events and resets the data, so it must not happen in the middle of a scenario.
        $this->expectedOfMainEvent = $this->learn([$mainEvent]);
    }

    /**
     * Puts back the starting rows and gives the handler an empty cache.
     */
    public function reset(): void
    {
        $this->database->restore($this->start);
        $this->stripeWrites = [];
        $this->sandbox->useEmptyCache();
    }

    /**
     * The checked event, with a new event id on every call.
     */
    public function mainEvent(): WebhookEvent
    {
        return $this->allEvents()[$this->mainEvent];
    }

    /**
     * @return list<WebhookEvent>
     */
    public function allEvents(): array
    {
        $count = count($this->events);

        // The events happened one minute apart, and the last one happened now.
        return array_map(
            fn (array $event, int $i): WebhookEvent => $this->provider->event($event['type'], $event['values'], Carbon::now()->getTimestamp() - 60 * ($count - 1 - $i)),
            $this->events,
            array_keys($this->events),
        );
    }

    public function eventsHaveIds(): bool
    {
        return $this->provider->hasEventIds();
    }

    public function deliver(WebhookEvent $event, ?int $failBeforeWrite = null): Outcome
    {
        $outcome = $this->courier->deliver($this->request($event), $this->connection, $failBeforeWrite);
        $this->remember($outcome);

        if ($outcome->blockedCalls !== []) {
            throw new CannotProve($outcome->blockedCalls[0]);
        }

        return $outcome;
    }

    public function deliverUntilAccepted(WebhookEvent $event): void
    {
        for ($try = 0; $try < self::RETRIES; $try++) {
            if ($this->deliver($event)->accepted()) {
                return;
            }
        }
    }

    /**
     * @param  bool  $oneByOne  let the processes finish in turn after all of them have started
     * @return list<Outcome>
     */
    public function deliverTogether(WebhookEvent $event, int $workers, bool $oneByOne): array
    {
        $workers = max(2, $workers);
        $config = $this->connection->getConfig();
        $job = new WorkerJob(
            request: $this->request($event),
            settings: $this->settings,
            cacheName: $this->sandbox->cacheName(),
            connection: (string) $this->connection->getName(),
            connectionConfig: is_array($config) ? $config : [],
            meetingFolder: $this->sandbox->folder().'/meeting-point',
            workers: $workers,
            waitMilliseconds: $this->waitMilliseconds,
            frozenTime: Carbon::hasTestNow() ? Carbon::now()->toIso8601String() : null,
        );

        try {
            $outcomes = $this->workers->send(array_map(
                fn (int $i): WorkerJob => $oneByOne ? $job->withTurn($i, $this->stopBeforeQuery($i)) : $job,
                range(0, $workers - 1),
            ));
        } catch (ProcessTimedOutException) {
            throw new CannotProve('The worker processes did not finish in time. The handler may wait for a lock that is never released.');
        }

        foreach ($outcomes as $outcome) {
            $this->remember($outcome);
        }

        return $outcomes;
    }

    /**
     * The first two processes stop before their first write, when they have
     * read everything. The next ones stop one read earlier each, because the
     * dangerous moment can also be between two reads.
     */
    private function stopBeforeQuery(int $turn): int
    {
        $firstWrite = $this->expectedOfMainEvent->readsBeforeFirstWrite + 1;

        return max(1, $firstWrite - max(0, $turn - 1));
    }

    /**
     * Why simultaneous events cannot be tested here, or null when they can.
     */
    public function whyNoConcurrency(): ?string
    {
        if (! in_array($this->connection->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
            return 'needs MySQL or PostgreSQL, but the database is '.$this->connection->getDriverName();
        }

        if ($this->connection->transactionLevel() > 0) {
            return 'other processes cannot see rows of an open transaction; use DatabaseTruncation or DatabaseMigrations instead of RefreshDatabase';
        }

        return null;
    }

    public function expectedOfMainEvent(): Expected
    {
        return $this->expectedOfMainEvent;
    }

    /**
     * Ask for it before the first delivery of a scenario, because learning resets the data.
     */
    public function expectedOfAllEvents(): Expected
    {
        return $this->expectedOfAllEvents ??= $this->learn(array_keys($this->events));
    }

    public function eventsThatChangeData(): int
    {
        $this->reset();
        $before = $this->start;
        $count = 0;

        foreach ($this->allEvents() as $event) {
            $this->mustAccept($event);
            $after = $this->database->snapshot();
            $count += $this->comparator->hasChanges($before, $after) ? 1 : 0;
            $before = $after;
        }

        return $count;
    }

    /**
     * Writes to databases that are not compared, in all scenarios.
     *
     * @return list<string>
     */
    public function foreignWrites(): array
    {
        return array_values(array_unique($this->foreignWrites));
    }

    /**
     * @return array{numbers: list<string>, others: list<string>}
     */
    public function uncomparable(): array
    {
        return $this->comparator->uncomparable($this->expectedOfMainEvent()->noise);
    }

    /**
     * How the data differs from the expected result right now.
     *
     * @return list<Difference>
     */
    public function differences(Expected $expected): array
    {
        return $this->comparator->compare($expected, $this->database->snapshot(), $this->stripeWrites);
    }

    /**
     * Delivers events normally, twice from the same start, to learn what the
     * right result is and which columns are different every time.
     *
     * @param  list<int>  $indexes
     */
    private function learn(array $indexes): Expected
    {
        [$first, $stripeWrites, $writeCount, $readsBeforeFirstWrite] = $this->deliverNormally($indexes);

        if (! $this->comparator->hasChanges($this->start, $first) && $stripeWrites === []) {
            throw new CannotProve(
                'The handler accepted the event but changed nothing in the database, so there is nothing to compare. '
                .'It probably did not find the customer or order. Create the rows it needs with ->given().'
            );
        }

        // Times taken from PHP or from the database have one second precision.
        usleep(1_100_000);
        $second = $this->withClockShifted(fn (): Snapshot => $this->deliverNormally($indexes)[0]);

        return new Expected(
            $this->start,
            $first,
            Noise::between($this->start, $first, $second),
            $stripeWrites,
            $writeCount,
            $readsBeforeFirstWrite,
        );
    }

    /**
     * @param  list<int>  $indexes
     * @return array{Snapshot, list<string>, int, int} state, calls to Stripe, writes, reads before the first write
     */
    private function deliverNormally(array $indexes): array
    {
        $this->reset();
        $events = $this->allEvents();
        $writeCount = 0;
        $readsBeforeFirstWrite = 0;

        foreach ($indexes as $index) {
            $outcome = $this->mustAccept($events[$index]);
            $writeCount += count($outcome->writes);
            $readsBeforeFirstWrite = $outcome->readsBeforeFirstWrite;
        }

        return [$this->database->snapshot(), $this->stripeWrites, $writeCount, $readsBeforeFirstWrite];
    }

    private function mustAccept(WebhookEvent $event): Outcome
    {
        $outcome = $this->deliver($event);

        if ($outcome->accepted() && $outcome->error === null) {
            return $outcome;
        }

        $hint = match ($outcome->status) {
            400, 401, 403 => ' If the signature was refused, add the config key of your signing secret to "secret_config_keys" in config/webhook-proof.php.',
            419 => ' The route is protected against CSRF. Exclude it, or no payment service can reach it.',
            default => '',
        };

        throw new CannotProve("One normal \"{$event->type}\" event was not accepted: {$outcome->describe()}.{$hint}");
    }

    private function remember(Outcome $outcome): void
    {
        if ($outcome->refusal !== null) {
            throw new UnsafeEnvironment($outcome->refusal);
        }

        $this->stripeWrites = [...$this->stripeWrites, ...$outcome->stripeWrites];
        $this->foreignWrites = [...$this->foreignWrites, ...$outcome->foreignWrites];
    }

    private function request(WebhookEvent $event): Request
    {
        $body = $event->body();

        return new Request($this->path, $body, $this->provider->headers($body));
    }

    /**
     * @param  \Closure(): Snapshot  $callback
     */
    private function withClockShifted(\Closure $callback): Snapshot
    {
        $old = Carbon::getTestNow();
        $frozen = Carbon::hasTestNow() ? Carbon::now() : null;

        // Without a frozen time the clock keeps running, so waiting for a lock still ends.
        Carbon::setTestNow($frozen?->addSeconds(Noise::CLOCK_SHIFT)
            ?? fn (\DateTimeInterface $now): Carbon => Carbon::instance($now)->addSeconds(Noise::CLOCK_SHIFT));

        try {
            return $callback();
        } finally {
            Carbon::setTestNow($old);
        }
    }
}
