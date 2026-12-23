<?php

declare(strict_types=1);

namespace WebhookProof\Exceptions;

use RuntimeException;

/**
 * Webhook Proof refused to run, because it might change real data.
 */
final class UnsafeEnvironment extends RuntimeException {}
