<?php

declare(strict_types=1);

namespace WebhookProof\Delivery;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use WebhookProof\Exceptions\CannotProve;

/**
 * Sends the same request from several PHP processes at the same moment.
 *
 * Every worker starts Laravel, connects to the database and reports that it is
 * ready. When all of them are, they are told to go.
 */
final readonly class WorkerPool
{
    public const string READY = 'webhook-proof:ready';

    public const string GO = 'go';

    public const string RESULT = 'webhook-proof:result:';

    public function __construct(
        private Application $app,
        private Repository $config,
    ) {}

    /**
     * @param  list<WorkerJob>  $jobs  one for each process
     * @return list<Outcome>
     */
    public function send(array $jobs): array
    {
        $workers = [];

        try {
            foreach ($jobs as $job) {
                $input = new InputStream;
                $process = $this->process($input);
                $process->start();
                $input->write($job->encode()."\n");
                $workers[] = [$process, $input];
            }

            foreach ($workers as [$process]) {
                $this->waitUntilReady($process);
            }

            foreach ($workers as [, $input]) {
                $input->write(self::GO."\n");
                $input->close();
            }

            $processes = array_column($workers, 0);
            $this->waitForAll($processes);

            return array_map($this->result(...), $processes);
        } finally {
            foreach ($workers as [$process]) {
                $process->stop(0);
            }
        }
    }

    private function process(InputStream $input): Process
    {
        /** @var string $artisan */
        $artisan = $this->config->get('webhook-proof.artisan') ?? $this->app->basePath('artisan');
        /** @var int $timeout */
        $timeout = $this->config->get('webhook-proof.worker_timeout', 60);

        return new Process(
            command: [PHP_BINARY, $artisan, 'webhook:proof-worker', '--no-ansi'],
            cwd: getcwd() ?: null,
            env: ['APP_ENV' => (string) $this->app->environment()],
            input: $input,
            timeout: $timeout,
        );
    }

    private function waitUntilReady(Process $process): void
    {
        while (! str_contains($process->getOutput(), self::READY)) {
            if (! $process->isRunning()) {
                throw new CannotProve('A worker process stopped before it was ready: '.$this->lastWords($process));
            }

            $process->checkTimeout();
            usleep(2000);
        }
    }

    /**
     * Symfony writes to a process only while it is being asked for its state.
     * Waiting for one process after another would send "go" to the first one
     * alone, and the requests would not be simultaneous.
     *
     * @param  list<Process>  $processes
     */
    private function waitForAll(array $processes): void
    {
        do {
            $running = array_filter($processes, function (Process $process): bool {
                $process->checkTimeout();

                return $process->isRunning();
            });
            usleep(1000);
        } while ($running !== []);
    }

    private function result(Process $process): Outcome
    {
        foreach (array_reverse(explode("\n", $process->getOutput())) as $line) {
            if (str_starts_with($line, self::RESULT)) {
                $data = base64_decode(trim(substr($line, strlen(self::RESULT))), true);
                $outcome = unserialize((string) $data, ['allowed_classes' => [Outcome::class]]);

                if ($outcome instanceof Outcome) {
                    return $outcome;
                }
            }
        }

        throw new CannotProve('A worker process gave no result: '.$this->lastWords($process));
    }

    private function lastWords(Process $process): string
    {
        $text = trim($process->getErrorOutput()) ?: trim($process->getOutput());

        return $text === '' ? "exit code {$process->getExitCode()}" : mb_substr($text, 0, 1000);
    }
}
