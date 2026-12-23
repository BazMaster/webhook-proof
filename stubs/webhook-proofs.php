<?php

declare(strict_types=1);

use WebhookProof\WebhookProof;

/*
 * Named checks for "php artisan webhook:proof {name}".
 *
 * Describe an event that your application handles, and create the rows that
 * the handler needs. All rows are removed after the check.
 */

WebhookProof::define('stripe', fn () => WebhookProof::stripe('invoice.paid')
    ->given(function (): array {
        // $user = App\Models\User::factory()->create(['stripe_id' => 'cus_proof']);

        return [
            // Fields of the Stripe object. These replace the built-in example.
            'customer' => 'cus_proof',
        ];
    })
    // ->at('/stripe/webhook')
    // ->followedBy('charge.refunded')
);
