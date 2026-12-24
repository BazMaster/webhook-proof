<?php

declare(strict_types=1);

namespace WebhookProof\Comparison;

use Illuminate\Support\Str;

/**
 * Decides which tables and columns matter.
 */
final readonly class TableRules
{
    /** Tables of Laravel itself. */
    private const array FRAMEWORK_TABLES = [
        'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'sessions',
        'pulse_*', 'telescope_*',
    ];

    /** By these names a table is probably a log, but only the user can know. */
    private const array PROBABLY_LOGS = ['*_log', '*_logs', 'logs', '*_events', 'events', '*_history', '*audit*', '*webhook*', 'activity*', 'notifications'];

    /**
     * @param  list<string>  $ignoredTables
     * @param  list<string>  $ignoredColumns
     */
    public function __construct(
        private array $ignoredTables,
        private array $ignoredColumns,
    ) {}

    public function ignoresTable(string $table): bool
    {
        return Str::is([...self::FRAMEWORK_TABLES, ...$this->ignoredTables], $table);
    }

    public function isProbablyLog(string $table): bool
    {
        return Str::is(self::PROBABLY_LOGS, $table);
    }

    public function ignoresColumn(string $table, string $column): bool
    {
        return Str::is($this->ignoredColumns, $column) || Str::is($this->ignoredColumns, "{$table}.{$column}");
    }
}
