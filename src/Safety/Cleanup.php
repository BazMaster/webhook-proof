<?php

declare(strict_types=1);

namespace WebhookProof\Safety;

use Closure;
use Throwable;

/**
 * Restores the database even if the check is stopped in the middle.
 *
 * After exit() or a fatal error no "finally" block runs, but shutdown
 * functions and destructors do. The destructor is for PHPUnit: its own shutdown
 * function ends PHP before the next one can run. Ctrl+C and a normal "kill" are turned into exit() here.
 * Laravel's own trap() is not used, because it is off in the "testing"
 * environment.
 */
final class Cleanup
{
    private const int NOT_PROVEN = 2;

    /** @var (Closure(): void)|null */
    private ?Closure $work;

    /** @var array<int, mixed> signal => earlier handler */
    private array $oldSignalHandlers = [];

    private bool $oldAsyncSignals = false;

    /**
     * @param  Closure(): void  $work
     */
    public function __construct(Closure $work)
    {
        $this->work = $work;
        register_shutdown_function($this->afterUnexpectedEnd(...));

        // Windows has no signals in PHP.
        if (extension_loaded('pcntl')) {
            $this->oldAsyncSignals = pcntl_async_signals(true);

            foreach ([SIGINT, SIGTERM] as $signal) {
                $this->oldSignalHandlers[$signal] = pcntl_signal_get_handler($signal);
                pcntl_signal($signal, $this->stop(...));
            }
        }
    }

    public function run(): void
    {
        if ($this->work === null) {
            return;
        }

        // A second Ctrl+C must not stop the restore.
        foreach (array_keys($this->oldSignalHandlers) as $signal) {
            pcntl_signal($signal, SIG_IGN);
        }

        try {
            ($this->work)();
        } finally {
            // Not reached after exit(), so the shutdown function would try once more.
            $this->work = null;

            foreach ($this->oldSignalHandlers as $signal => $handler) {
                pcntl_signal($signal, is_callable($handler) || is_int($handler) ? $handler : SIG_DFL);
            }

            if ($this->oldSignalHandlers !== []) {
                pcntl_async_signals($this->oldAsyncSignals);
            }
        }
    }

    public function __destruct()
    {
        $this->restoreAfterStop();
    }

    private function afterUnexpectedEnd(): void
    {
        if ($this->work !== null) {
            $this->stop();
        }
    }

    private function stop(): never
    {
        $this->restoreAfterStop();

        exit(self::NOT_PROVEN);
    }

    private function restoreAfterStop(): void
    {
        if ($this->work === null) {
            return;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        fwrite(STDERR, "\nNot proven. The check was stopped in the middle, by you or by exit() in the handler.\n"
            ."A handler should return a response instead. The database is being restored.\n");

        try {
            $this->run();
        } catch (Throwable $exception) {
            fwrite(STDERR, $exception->getMessage()."\n");
        }
    }
}
