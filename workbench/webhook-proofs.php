<?php

declare(strict_types=1);

use WebhookProof\Proof;
use WebhookProof\WebhookProof;
use Workbench\App\Http\PlainHandler;
use Workbench\App\Models\Account;
use Workbench\App\Models\Order;

$order = function (): array {
    $account = Account::create(['stripe_id' => 'cus_proof']);
    Order::create(['account_id' => $account->id, 'stripe_invoice' => 'in_proof', 'stripe_payment_intent' => 'pi_proof']);

    return ['id' => 'in_proof', 'customer' => 'cus_proof'];
};

foreach (['naive', 'broken', 'correct'] as $handler) {
    WebhookProof::define($handler, fn (): Proof => WebhookProof::stripe('invoice.paid')
        ->at("/{$handler}/webhook")
        ->given($order)
        ->followedBy('charge.refunded', ['payment_intent' => 'pi_proof']));
}

WebhookProof::define('cashier', fn (): Proof => WebhookProof::stripe('invoice.paid')->at('/stripe/webhook')->given($order));

WebhookProof::define('spatie', fn (): Proof => WebhookProof::stripe('invoice.paid')->at('/spatie/webhook')->given($order));

WebhookProof::define('plain', fn (): Proof => WebhookProof::route(
    '/plain/webhook',
    'payment.done',
    example: ['id' => 'evt_1', 'invoice' => 'in_proof', 'amount' => 2000],
    sign: fn (string $body): array => ['X-Signature' => hash_hmac('sha256', $body, PlainHandler::TEST_KEY)],
    idKey: 'id',
)->given(function () use ($order): void {
    $order(); // The returned fields belong to Stripe, so they are not used here.
}));

WebhookProof::define('exit', fn (): Proof => WebhookProof::stripe('invoice.paid')->at('/collection/wrong-exit')->given($order));

WebhookProof::define('noisy', fn (): Proof => WebhookProof::stripe('invoice.paid')->at('/correct/webhook')->given(function () use ($order): array {
    echo 'echo in given()';
    dump('dump in given()');

    return $order();
}));

WebhookProof::define('exit-early', function (): never {
    echo 'echo before exit';
    exit;
});
