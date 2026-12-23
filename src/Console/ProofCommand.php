<?php

declare(strict_types=1);

namespace WebhookProof\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;
use WebhookProof\Definitions;
use WebhookProof\Exceptions\CannotProve;
use WebhookProof\Exceptions\UnsafeEnvironment;
use WebhookProof\Proof;
use WebhookProof\Report\Report;
use WebhookProof\Report\Status;
use WebhookProof\Safety\EnvironmentGuard;
use WebhookProof\WebhookProof;

final class ProofCommand extends Command
{
    /** The check itself could not be done. This is different from a failed check (1). */
    private const int NOT_PROVEN = 2;

    protected $signature = 'webhook:proof
        {name=stripe : A check from your definitions file, or "stripe" for the default one}
        {--event= : The Stripe event type for the default check}
        {--url= : The path of the webhook route}
        {--without-concurrency : Skip the scenario that needs MySQL or PostgreSQL}
        {--strict : Treat "check this" as a failure}';

    protected $description = 'Find out if a webhook handler charges or credits a customer twice';

    public function handle(Definitions $definitions, EnvironmentGuard $guard): int
    {
        // Ctrl+C ends PHP in the normal way, so that the database is restored.
        $this->trap(fn (): array => [SIGINT, SIGTERM], fn () => exit(self::NOT_PROVEN));

        try {
            $guard->checkEnvironment();
            $proof = $this->proof($definitions);
            $report = $proof->run(function (string $scenario): void {
                if ($this->output->isVerbose()) {
                    $this->line("<fg=gray>  running: {$scenario}</>");
                }
            });
        } catch (UnsafeEnvironment $exception) {
            $this->components->error('Refused to run. '.$exception->getMessage());

            return self::NOT_PROVEN;
        } catch (CannotProve|InvalidArgumentException $exception) {
            $this->components->error('Not proven. '.$exception->getMessage());

            return self::NOT_PROVEN;
        } catch (Throwable $exception) {
            // Most often an error in the given() callback.
            $this->components->error('Not proven. '.class_basename($exception).': '.$exception->getMessage()
                ." ({$exception->getFile()}:{$exception->getLine()})");

            return self::NOT_PROVEN;
        }

        $this->print($report);

        return match (true) {
            $report->isSafe($proof->isStrict()) => self::SUCCESS,
            $report->has(Status::Fail) => self::FAILURE,
            $report->has(Status::NotChecked) => self::NOT_PROVEN,
            default => self::FAILURE,
        };
    }

    private function proof(Definitions $definitions): Proof
    {
        $file = config('webhook-proof.definitions');

        if (is_string($file) && is_file($file)) {
            require $file;
        }

        /** @var string $name */
        $name = $this->argument('name');
        $event = $this->option('event');
        $proof = $event === null ? $definitions->get($name) : null;

        if ($proof === null && $name !== 'stripe') {
            $known = implode(', ', array_unique(['stripe', ...$definitions->names()]));

            throw new InvalidArgumentException("There is no check named \"{$name}\". Known checks: {$known}.");
        }

        $proof ??= WebhookProof::stripe(is_string($event) ? $event : 'invoice.paid');

        if (is_string($this->option('url'))) {
            $proof->at($this->option('url'));
        }

        if ($this->option('without-concurrency') === true) {
            $proof->withoutConcurrency();
        }

        return $this->option('strict') === true ? $proof->strict() : $proof;
    }

    private function print(Report $report): void
    {
        $this->newLine();
        $this->line("  <options=bold>{$report->title}</>");
        $this->newLine();

        foreach ($report->results as $scenario => $result) {
            $color = $result->status->color();

            foreach ($result->messages as $i => $message) {
                $label = $i === 0 ? "<fg={$color}>{$result->status->symbol()}</> ".str_pad($scenario, 26) : str_repeat(' ', 28);
                $prefix = $i === 0 && in_array($result->status, [Status::Check, Status::NotChecked], true)
                    ? ($result->status === Status::Check ? 'check this: ' : 'not checked: ')
                    : '';
                $this->line("  {$label} ".$prefix.OutputFormatter::escape($message));
            }

            if ($report->fixUrl($scenario) !== null) {
                $this->line('  '.str_repeat(' ', 28)." <fg=gray>How to fix: {$report->fixUrl($scenario)}</>");
            }
        }

        if ($report->notCompared !== []) {
            $this->newLine();
            $this->line('  <fg=gray>'.OutputFormatter::escape($report->notComparedText()).'</>');
        }

        $this->newLine();
        $this->line('  '.$this->summary($report));
        $this->newLine();
    }

    private function summary(Report $report): string
    {
        return match (true) {
            $report->has(Status::Fail) => '<fg=red>Not safe.</> Fix the failed scenarios and run the check again.',
            $report->has(Status::NotChecked) => '<fg=yellow>Not proven.</> One scenario could not run. Use --without-concurrency to accept that.',
            $report->has(Status::Check) => '<fg=yellow>No certain errors.</> Look at the lines marked with "?".',
            default => '<fg=green>No problems found.</> This does not prove that the handler is free of errors.',
        };
    }
}
