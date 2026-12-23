<?php

declare(strict_types=1);

namespace WebhookProof\Sandbox;

/**
 * What every process of one check must agree on.
 */
final readonly class SandboxSettings
{
    /**
     * @param  array<string, string>  $secrets  config key => test signing secret
     * @param  array<string, array<string, mixed>>  $stripeAnswers  "GET /v1/subscriptions/sub_1" => response
     */
    public function __construct(
        public array $secrets = [],
        public array $stripeAnswers = [],
    ) {}
}
