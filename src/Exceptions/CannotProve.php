<?php

declare(strict_types=1);

namespace WebhookProof\Exceptions;

use RuntimeException;

/**
 * The check could not reach an answer. This is never reported as a pass.
 */
final class CannotProve extends RuntimeException {}
