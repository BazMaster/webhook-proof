<?php

declare(strict_types=1);

// use App\Models\Order;
// use App\Models\User;
use WebhookProof\WebhookProof;

/*
 * Named checks for "php artisan webhook:proof {name}".
 *
 * Describe an event that your application handles, and create the rows that
 * the handler needs. All rows are removed after the check.
 */

WebhookProof::define('stripe', fn () => WebhookProof::stripe('invoice.paid')
    ->given(function (): array {
        // $user = User::factory()->create(['stripe_id' => 'cus_proof']);
        // Order::factory()->for($user)->create(['stripe_invoice' => 'in_proof', 'stripe_payment_intent' => 'pi_proof']);

        return [
            // Fields of the invoice in the event. These replace the built-in example.
            'id' => 'in_proof',
            'customer' => 'cus_proof',
        ];
    })
    // ->at('/stripe/webhook')
    // Every event must find its row, or there is nothing to compare.
    // ->followedBy('charge.refunded', ['payment_intent' => 'pi_proof'])
);
