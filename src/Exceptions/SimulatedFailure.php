<?php

declare(strict_types=1);

namespace WebhookProof\Exceptions;

use RuntimeException;

/**
 * Thrown inside the handler to imitate a server that stops halfway.
 */
final class SimulatedFailure extends RuntimeException
{
    /**
     * Laravel calls this instead of writing to the log or an error tracker.
     */
    public function report(): bool
    {
        return true;
    }
}
