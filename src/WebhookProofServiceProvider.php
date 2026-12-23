<?php

declare(strict_types=1);

namespace WebhookProof;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\ServiceProvider;
use WebhookProof\Console\ProofCommand;
use WebhookProof\Console\WorkerCommand;
use WebhookProof\Delivery\QueryWatcher;
use WebhookProof\Safety\EnvironmentGuard;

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
        $this->app->make(Dispatcher::class)->listen(function (ConnectionEstablished $event): void {
            $watcher = $this->app->make(QueryWatcher::class);

            if ($watcher->isActive()) {
                $this->app->make(EnvironmentGuard::class)->checkDatabase($event->connection);
                $watcher->watch($event->connection);
            }
        });

        $this->publishes([
            __DIR__.'/../config/webhook-proof.php' => $this->app->configPath('webhook-proof.php'),
            __DIR__.'/../stubs/webhook-proofs.php' => $this->app->basePath('tests/webhook-proofs.php'),
        ], 'webhook-proof');
    }
}
