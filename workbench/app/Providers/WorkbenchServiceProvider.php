<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Cashier\Events\WebhookReceived;
use Spatie\WebhookClient\Models\WebhookCall;
use Spatie\WebhookClient\WebhookProfile\ProcessEverythingWebhookProfile;
use Spatie\WebhookClient\WebhookResponse\DefaultRespondsTo;
use Workbench\App\Jobs\ProcessSpatieWebhook;
use Workbench\App\Listeners\HandleCashierWebhook;
use Workbench\App\Support\StripeSignatureValidator;

final class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config([
            'services.stripe.webhook_secret' => 'whsec_invented_secret_of_the_application',
            'cashier.webhook.secret' => 'whsec_invented_secret_of_the_application',
            'webhook-client.configs' => [[
                'name' => 'stripe',
                'signing_secret' => 'whsec_invented_secret_of_the_application',
                'signature_header_name' => 'Stripe-Signature',
                'signature_validator' => StripeSignatureValidator::class,
                'webhook_profile' => ProcessEverythingWebhookProfile::class,
                'webhook_response' => DefaultRespondsTo::class,
                'webhook_model' => WebhookCall::class,
                'store_headers' => [],
                'process_webhook_job' => ProcessSpatieWebhook::class,
            ]],
            'webhook-proof.definitions' => dirname(__DIR__, 2).'/webhook-proofs.php',
            'webhook-proof.artisan' => dirname(__DIR__, 3).'/vendor/bin/testbench',
        ]);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../routes/webhooks.php');
        Event::listen(WebhookReceived::class, HandleCashierWebhook::class);
    }
}
