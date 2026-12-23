<?php

declare(strict_types=1);

namespace WebhookProof\Safety;

use Closure;
use Throwable;

/**
 * Restores the database even if the handler ends the PHP process.
 *
 * After exit() or a fatal error no "finally" block runs, but shutdown
 * functions do. Without this the rows would stay, and the exit code would be 0.
 */
final class Cleanup
{
    private const int NOT_PROVEN = 2;

    /** @var (Closure(): void)|null */
    private ?Closure $work;

    /**
     * @param  Closure(): void  $work
     */
    public function __construct(Closure $work)
    {
        $this->work = $work;

        register_shutdown_function(function (): void {
            if ($this->work === null) {
                return;
            }

            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            fwrite(STDERR, "\nNot proven. The PHP process was ended during the check, for example by exit() in the handler.\n"
                ."Return a response instead. The database is being restored.\n");

            try {
                $this->run();
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception->getMessage()."\n");
            }

            exit(self::NOT_PROVEN);
        });
    }

    public function run(): void
    {
        [$work, $this->work] = [$this->work, null];

        if ($work !== null) {
            $work();
        }
    }
}
