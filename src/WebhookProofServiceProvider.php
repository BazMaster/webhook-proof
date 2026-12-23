<?php

declare(strict_types=1);

namespace WebhookProof;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\ServiceProvider;
use WebhookProof\Console\ProofCommand;
use WebhookProof\Console\WorkerCommand;
use WebhookProof\Delivery\QueryWatcher;

final class WebhookProofServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/webhook-proof.php', 'webhook-proof');
        $this->app->singleton(Definitions::class);
        $this->app->singleton(QueryWatcher::class);
        $this->app->singleton(Sandbox\Sandbox::class);
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([ProofCommand::class, WorkerCommand::class]);

        // A handler may open another connection during a check.
        $events = $this->app->make(Dispatcher::class);
        $events->listen(function (ConnectionEstablished $event): void {
            $watcher = $this->app->make(QueryWatcher::class);

            if ($watcher->isChecking()) {
                $watcher->watch($event->connection);
            }
        });

        // A request that is sent but gets no answer was blocked. A fake may answer with a failed connection.
        $events->listen(function (RequestSending $event): void {
            $this->app->make(Sandbox\Sandbox::class)->httpRequestStarted($event->request->method().' '.$event->request->url());
        });
        $events->listen(function (ResponseReceived|ConnectionFailed $event): void {
            $this->app->make(Sandbox\Sandbox::class)->httpRequestFinished($event->request->method().' '.$event->request->url());
        });

        $this->publishes([
            __DIR__.'/../config/webhook-proof.php' => $this->app->configPath('webhook-proof.php'),
            __DIR__.'/../stubs/webhook-proofs.php' => $this->app->basePath('tests/webhook-proofs.php'),
        ], 'webhook-proof');
    }
}
