<?php

declare(strict_types=1);

namespace WebhookProof\Providers;

use InvalidArgumentException;

/**
 * Short invented examples of the objects inside Stripe events.
 *
 * They hold the fields that handlers usually read, not every field that
 * Stripe sends. Anything can be replaced with `with()` or `given()`.
 */
final class StripeExamples
{
    /** Event type => fields that differ from the basic object. */
    private const array EVENTS = [
        'checkout.session.completed' => ['status' => 'complete', 'payment_status' => 'paid'],
        'checkout.session.expired' => ['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null],
        'charge.succeeded' => ['status' => 'succeeded', 'paid' => true],
        'charge.failed' => ['status' => 'failed', 'paid' => false],
        'charge.refunded' => ['status' => 'succeeded', 'paid' => true, 'refunded' => true, 'amount_refunded' => 2000],
        'customer.subscription.created' => ['status' => 'active'],
        'customer.subscription.updated' => ['status' => 'active'],
        'customer.subscription.deleted' => ['status' => 'canceled'],
        'invoice.created' => ['status' => 'draft', 'amount_paid' => 0, 'amount_remaining' => 2000, 'paid' => false],
        'invoice.finalized' => ['status' => 'open', 'amount_paid' => 0, 'amount_remaining' => 2000, 'paid' => false],
        'invoice.paid' => ['status' => 'paid'],
        'invoice.payment_succeeded' => ['status' => 'paid'],
        'invoice.payment_failed' => ['status' => 'open', 'amount_paid' => 0, 'amount_remaining' => 2000, 'paid' => false],
        'invoice.voided' => ['status' => 'void', 'amount_paid' => 0, 'amount_remaining' => 2000, 'paid' => false],
        'payment_intent.created' => ['status' => 'requires_payment_method', 'amount_received' => 0],
        'payment_intent.succeeded' => ['status' => 'succeeded'],
        'payment_intent.payment_failed' => ['status' => 'requires_payment_method', 'amount_received' => 0],
    ];

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function object(string $type, array $values, int $createdAt): array
    {
        $kind = self::kind($type);
        $basic = self::basicObject($kind, $createdAt);

        if ($basic === null) {
            if ($values === []) {
                throw new InvalidArgumentException(
                    "There is no built-in example for \"{$type}\". Give its data object with ->with([...])."
                );
            }

            $basic = ['id' => 'obj_proof', 'object' => $kind, 'livemode' => false, 'metadata' => []];
        }

        return array_replace_recursive($basic, self::EVENTS[$type] ?? [], $values);
    }

    /**
     * "customer.subscription.updated" describes a "subscription".
     */
    public static function kind(string $type): string
    {
        $kind = substr($type, 0, (int) strrpos($type, '.'));

        return $kind === 'customer.subscription' ? 'subscription' : $kind;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function basicObject(string $kind, int $createdAt): ?array
    {
        $common = [
            'livemode' => false,
            'created' => $createdAt,
            'currency' => 'usd',
            'customer' => 'cus_proof',
            'metadata' => [],
        ];
        $period = ['start' => $createdAt, 'end' => $createdAt + 30 * 86400];
        $price = [
            'id' => 'price_proof',
            'object' => 'price',
            'currency' => 'usd',
            'product' => 'prod_proof',
            'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed', 'meter' => null],
            'unit_amount' => 2000,
        ];

        return match ($kind) {
            'invoice' => [
                'id' => 'in_proof',
                'object' => 'invoice',
                ...$common,
                'amount_due' => 2000,
                'amount_paid' => 2000,
                'amount_remaining' => 0,
                'billing_reason' => 'subscription_cycle',
                'customer_email' => 'customer@example.com',
                'lines' => ['object' => 'list', 'data' => [[
                    'id' => 'il_proof',
                    'object' => 'line_item',
                    'amount' => 2000,
                    'currency' => 'usd',
                    'period' => $period,
                    'price' => $price,
                    'quantity' => 1,
                    'subscription' => 'sub_proof',
                ]], 'has_more' => false],
                'number' => 'PROOF-0001',
                'paid' => true,
                'parent' => [
                    'type' => 'subscription_details',
                    'subscription_details' => ['subscription' => 'sub_proof', 'metadata' => []],
                ],
                'payment_intent' => 'pi_proof',
                'period_start' => $period['start'],
                'period_end' => $period['end'],
                'status' => 'paid',
                'subscription' => 'sub_proof',
                'subtotal' => 2000,
                'total' => 2000,
            ],
            'checkout.session' => [
                'id' => 'cs_test_proof',
                'object' => 'checkout.session',
                ...$common,
                'amount_subtotal' => 2000,
                'amount_total' => 2000,
                'client_reference_id' => null,
                'customer_details' => ['email' => 'customer@example.com', 'name' => 'Test Customer'],
                'invoice' => null,
                'mode' => 'payment',
                'payment_intent' => 'pi_proof',
                'payment_status' => 'paid',
                'status' => 'complete',
                'subscription' => null,
            ],
            'subscription' => [
                'id' => 'sub_proof',
                'object' => 'subscription',
                ...$common,
                'cancel_at' => null,
                'cancel_at_period_end' => false,
                'canceled_at' => null,
                'current_period_start' => $period['start'],
                'current_period_end' => $period['end'],
                'ended_at' => null,
                'items' => ['object' => 'list', 'data' => [[
                    'id' => 'si_proof',
                    'object' => 'subscription_item',
                    'current_period_start' => $period['start'],
                    'current_period_end' => $period['end'],
                    'price' => $price,
                    'quantity' => 1,
                    'subscription' => 'sub_proof',
                ]], 'has_more' => false],
                'latest_invoice' => 'in_proof',
                'start_date' => $period['start'],
                'status' => 'active',
                'trial_end' => null,
            ],
            'charge' => [
                'id' => 'ch_proof',
                'object' => 'charge',
                ...$common,
                'amount' => 2000,
                'amount_captured' => 2000,
                'amount_refunded' => 0,
                'invoice' => null,
                'paid' => true,
                'payment_intent' => 'pi_proof',
                'refunded' => false,
                'status' => 'succeeded',
            ],
            'payment_intent' => [
                'id' => 'pi_proof',
                'object' => 'payment_intent',
                ...$common,
                'amount' => 2000,
                'amount_received' => 2000,
                'latest_charge' => 'ch_proof',
                'status' => 'succeeded',
            ],
            default => null,
        };
    }
}
