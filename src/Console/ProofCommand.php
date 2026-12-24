<?php

declare(strict_types=1);

namespace WebhookProof\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\VarDumper\VarDumper;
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

    private bool $isPrepared = false;

    protected $signature = 'webhook:proof
        {name=stripe : A check from your definitions file, or "stripe" for the default one}
        {--event= : The Stripe event type for the default check}
        {--url= : The path of the webhook route}
        {--only= : Run one scenario, for example "out of order"}
        {--without-concurrency : Skip the scenario that needs MySQL or PostgreSQL}
        {--strict : Treat "check this" as a failure}
        {--json : Print the result as JSON}';

    protected $description = 'Find out if a webhook handler charges or credits a customer twice';

    public function handle(Definitions $definitions, EnvironmentGuard $guard): int
    {
        $json = $this->option('json') === true;
        $strict = $this->option('strict') === true;
        $report = null;
        $error = null;
        $bufferLevel = ob_get_level();

        $dumper = null;

        // Text from echo or dump() in the user's code would break the JSON. dump() does not use the buffer.
        if ($json) {
            ob_start(fn (): string => '');
            $dumper = VarDumper::setHandler(fn (): null => null);
        }

        try {
            $guard->checkEnvironment();
            $proof = $this->proof($definitions);
            $strict = $proof->isStrict();

            // Without a value the option is null, and running all scenarios would be a surprise.
            if ($this->input->hasParameterOption('--only', true)) {
                $proof->only((string) $this->option('only'));
            }

            $report = $proof->run(function (string $scenario) use ($json): void {
                if ($this->output->isVerbose() && ! $json) {
                    $this->line("<fg=gray>  running: {$scenario}</>");
                }
            });
        } catch (UnsafeEnvironment $exception) {
            $error = 'Refused to run. '.$exception->getMessage();
        } catch (CannotProve|InvalidArgumentException $exception) {
            $error = 'Not proven. '.$exception->getMessage();
        } catch (Throwable $exception) {
            // Most often an error in the given() callback.
            $error = 'Not proven. '.class_basename($exception).': '.$exception->getMessage()
                ." ({$exception->getFile()}:{$exception->getLine()})";
        } finally {
            if ($json) {
                VarDumper::setHandler($dumper);

                while (ob_get_level() > $bufferLevel) {
                    ob_end_clean();
                }
            }
        }

        $exitCode = $report === null ? self::NOT_PROVEN : $this->exitCode($report, $strict);

        if ($json) {
            $this->printJson($exitCode, $strict, $report, $error);
        } elseif ($report !== null) {
            $this->print($report);
        } else {
            $this->components->error((string) $error);
        }

        return $exitCode;
    }

    private function exitCode(Report $report, bool $strict): int
    {
        return match (true) {
            $report->isSafe($strict) => self::SUCCESS,
            $report->has(Status::Fail) => self::FAILURE,
            $report->has(Status::NotChecked) => self::NOT_PROVEN,
            default => self::FAILURE,
        };
    }

    private function printJson(int $exitCode, bool $strict, ?Report $report, ?string $error): void
    {
        /** @var string $name */
        $name = $this->argument('name');
        $outcome = match ($exitCode) {
            self::SUCCESS => 'passed',
            self::FAILURE => 'failed',
            default => 'not_proven',
        };

        // Raw, because a message may contain something that looks like a color tag.
        $this->output->writeln(JsonOutput::encode($name, $outcome, $strict, $report, $error), OutputInterface::OUTPUT_RAW);
    }

    private function proof(Definitions $definitions): Proof
    {
        $this->isPrepared = false;

        // exit() in the definitions file would end PHP with code 0, which looks like a pass.
        register_shutdown_function(function (): void {
            if (! $this->isPrepared) {
                fwrite(STDERR, "\nNot proven. PHP was stopped while the check was being prepared.\n");

                exit(self::NOT_PROVEN);
            }
        });

        try {
            return $this->describedProof($definitions);
        } finally {
            $this->isPrepared = true; // Not reached after exit().
        }
    }

    private function describedProof(Definitions $definitions): Proof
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
                $prefix = $i > 0 ? '' : match ($result->status) {
                    Status::Check => 'check this: ',
                    Status::NotNeeded, Status::Skipped => 'not needed: ',
                    Status::NotChecked => 'not checked: ',
                    default => '',
                };
                $this->line("  {$label} ".$prefix.OutputFormatter::escape($message));
            }

            if ($report->fixUrl($scenario) !== null) {
                $this->line('  '.str_repeat(' ', 28)." <fg=gray>How to fix: {$report->fixUrl($scenario)}</>");
            }

            if ($this->output->isVerbose() && isset($report->seconds[$scenario])) {
                $this->line('  '.str_repeat(' ', 28).sprintf(' <fg=gray>took %.2f s</>', $report->seconds[$scenario]));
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
            $report->has(Status::NotChecked) && $report->has(Status::Skipped) => '<fg=yellow>Not proven.</> The chosen scenario could not run.',
            $report->has(Status::NotChecked) => '<fg=yellow>Not proven.</> One scenario could not run. Use --without-concurrency to accept that.',
            $report->has(Status::Check) => '<fg=yellow>No certain errors.</> Look at the lines marked with "?".',
            default => '<fg=green>No problems found.</> This does not prove that the handler is free of errors.',
        };
    }
}
