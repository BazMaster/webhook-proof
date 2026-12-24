<?php

declare(strict_types=1);

namespace WebhookProof\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use WebhookProof\Delivery\Courier;
use WebhookProof\Delivery\MeetingPoint;
use WebhookProof\Delivery\QueryWatcher;
use WebhookProof\Delivery\WorkerJob;
use WebhookProof\Delivery\WorkerPool;
use WebhookProof\Safety\EnvironmentGuard;
use WebhookProof\Sandbox\Sandbox;

/**
 * One of the processes that send an event at the same moment. Started by WorkerPool.
 */
final class WorkerCommand extends Command
{
    protected $signature = 'webhook:proof-worker';

    protected $description = 'Internal: delivers one event for webhook:proof';

    protected $hidden = true;

    public function handle(
        EnvironmentGuard $guard,
        Repository $config,
        DatabaseManager $databases,
        Sandbox $sandbox,
        Courier $courier,
        QueryWatcher $watcher,
    ): int {
        $guard->checkEnvironment();
        $job = WorkerJob::decode((string) fgets(STDIN));

        // Use exactly the database of the main process, whatever this process would choose.
        $config->set("database.connections.{$job->connection}", $job->connectionConfig);
        $config->set('database.default', $job->connection);
        $databases->purge($job->connection);
        $connection = $databases->connection($job->connection);
        $guard->checkDatabase($connection);
        $connection->getPdo();
        $watcher->beginCheck($connection);

        if ($job->frozenTime !== null) {
            Carbon::setTestNow($job->frozenTime);
        }

        $sandbox->enter($job->settings);
        $sandbox->useCache($job->cacheName);

        fwrite(STDOUT, WorkerPool::READY."\n");

        if (trim((string) fgets(STDIN)) !== WorkerPool::GO) {
            return self::FAILURE;
        }

        $meetingPoint = new MeetingPoint($job->meetingFolder, $job->workers, $job->waitMilliseconds, $job->turn, $job->stopBeforeQuery);
        $outcome = $courier->deliver($job->request, $connection, meetingPoint: $meetingPoint);
        fwrite(STDOUT, "\n".WorkerPool::RESULT.base64_encode(serialize($outcome))."\n");

        return self::SUCCESS;
    }
}
