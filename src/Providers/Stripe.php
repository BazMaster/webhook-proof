<?php

declare(strict_types=1);

namespace WebhookProof\Providers;

use Illuminate\Support\Str;

final readonly class Stripe implements Provider
{
    /**
     * An invented secret. During a check the application is told to use it too,
     * so your own signing secret is never read.
     */
    public const string TEST_SECRET = 'whsec_webhook_proof_test_only';

    public function name(): string
    {
        return 'stripe';
    }

    public function event(string $type, array $values, int $createdAt): WebhookEvent
    {
        return new WebhookEvent($type, [
            'id' => 'evt_proof_'.Str::random(16),
            'object' => 'event',
            'api_version' => '2025-09-30.clover',
            'created' => $createdAt,
            'data' => ['object' => StripeExamples::object($type, $values, $createdAt)],
            'livemode' => false,
            'pending_webhooks' => 1,
            'request' => ['id' => null, 'idempotency_key' => null],
            'type' => $type,
        ]);
    }

    public function hasEventIds(): bool
    {
        return true;
    }

    /**
     * The scheme is described at https://docs.stripe.com/webhooks#verify-manually
     */
    public function headers(string $body): array
    {
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", self::TEST_SECRET);

        return ['Stripe-Signature' => "t={$timestamp},v1={$signature}"];
    }

    public function secret(): string
    {
        return self::TEST_SECRET;
    }
}
