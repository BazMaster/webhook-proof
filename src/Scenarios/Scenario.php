<?php

declare(strict_types=1);

namespace WebhookProof\Scenarios;

use WebhookProof\Lab;
use WebhookProof\Report\Result;

interface Scenario
{
    /**
     * Shown in the report. It is also the heading of the page that explains the fix.
     */
    public function name(): string;

    public function run(Lab $lab): Result;
}
