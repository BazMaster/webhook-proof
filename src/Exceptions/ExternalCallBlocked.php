<?php

declare(strict_types=1);

namespace WebhookProof\Exceptions;

use RuntimeException;

/**
 * The handler tried to reach the internet during a check.
 */
final class ExternalCallBlocked extends RuntimeException
{
    public function report(): bool
    {
        return true;
    }
}
