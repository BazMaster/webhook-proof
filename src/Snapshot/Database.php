<?php

declare(strict_types=1);

namespace WebhookProof\Snapshot;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use WebhookProof\Exceptions\CannotProve;

/**
 * Reads every row of the database and puts it back later.
 */
final class Database
{
    /** @var list<Table>|null */
    private ?array $tables = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly int $maxRowsPerTable = 10_000,
    ) {}

    public function snapshot(): Snapshot
    {
        $rows = [];

        foreach ($this->tables() as $table) {
            $rows[$table->name] = $this->read($table);
        }

        return new Snapshot($rows);
    }

    /**
     * Puts the database back to the given state and verifies the result.
     *
     * Foreign keys decide in which order rows can be written. Instead of
     * working out that order, each pass does what is possible, and passes are
     * repeated until nothing is left or no progress is made.
     */
    public function restore(Snapshot $target): void
    {
        $current = $this->snapshot();

        while (! $current->sameAs($target)) {
            $error = null;

            foreach ($this->tables() as $table) {
                $error = $this->restoreTable($table, $current, $target) ?? $error;
            }

            $previous = $current;
            $current = $this->snapshot();

            if ($current->sameAs($previous)) {
                throw new CannotProve(
                    'Webhook Proof could not restore the database, so it now contains rows from the check. '
                    .'Recreate it, for example with "php artisan migrate:fresh". '
                    .($error?->getMessage() ?? '')
                );
            }
        }
    }

    private function restoreTable(Table $table, Snapshot $current, Snapshot $target): ?QueryException
    {
        $now = $current->rows($table->name);
        $wanted = $target->rows($table->name);
        $error = null;

        if ($table->primaryKey === []) {
            return $now === $wanted ? null : $this->attempt(function () use ($table, $wanted): void {
                $this->query($table)->delete();

                foreach ($wanted as $row) {
                    $this->query($table)->insert($this->writable($table, $row));
                }
            });
        }

        foreach (array_reverse(array_diff_key($now, $wanted)) as $row) {
            $error = $this->attempt(fn () => $this->whereRow($table, $row)->delete()) ?? $error;
        }

        foreach ($wanted as $key => $row) {
            if (! isset($now[$key])) {
                $error = $this->attempt(fn () => $this->query($table)->insert($this->writable($table, $row))) ?? $error;
            } elseif ($now[$key] !== $row) {
                $error = $this->attempt(fn () => $this->whereRow($table, $row)->update($this->writable($table, $row))) ?? $error;
            }
        }

        return $error;
    }

    /**
     * Runs one write in its own (nested) transaction, so that a failed one
     * does not break an outer transaction in PostgreSQL.
     */
    private function attempt(\Closure $write): ?QueryException
    {
        try {
            $this->connection->transaction(function () use ($write): void {
                $write();
            });

            return null;
        } catch (QueryException $exception) {
            return $exception;
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function read(Table $table): array
    {
        $records = $this->query($table)->useWritePdo()->limit($this->maxRowsPerTable + 1)->get();

        if ($records->count() > $this->maxRowsPerTable) {
            throw new CannotProve(
                "The table \"{$table->name}\" has more than {$this->maxRowsPerTable} rows. Run the check on a small test database, "
                .'for example with "--env=testing", or raise "max_rows_per_table" in config/webhook-proof.php.'
            );
        }

        $rows = [];
        $copies = [];

        foreach ($records as $record) {
            $row = array_map($this->plainValue(...), (array) $record);
            $identity = $table->primaryKey === []
                ? $row
                : array_intersect_key($row, array_flip($table->primaryKey));
            $key = serialize(array_values($identity));

            // Without a primary key, equal rows are told apart by a counter.
            if ($table->primaryKey === []) {
                $copies[$key] = ($copies[$key] ?? 0) + 1;
                $key .= '#'.$copies[$key];
            }

            $rows[$key] = $row;
        }

        return $rows;
    }

    /**
     * PostgreSQL returns binary columns as streams.
     */
    private function plainValue(mixed $value): mixed
    {
        return is_resource($value) ? stream_get_contents($value) : $value;
    }

    /**
     * @return list<Table>
     */
    private function tables(): array
    {
        if ($this->tables !== null) {
            return $this->tables;
        }

        $schema = $this->connection->getSchemaBuilder();
        $prefix = $this->connection->getTablePrefix();
        $this->tables = [];

        foreach ($schema->getTables($schema->getCurrentSchemaListing()) as $found) {
            $fullName = $found['name'];

            // Tables without the prefix belong to another application.
            if ($prefix !== '' && ! str_starts_with($fullName, $prefix)) {
                continue;
            }

            $name = substr($fullName, strlen($prefix));
            $primary = array_values(array_filter($schema->getIndexes($name), fn (array $index): bool => $index['primary']));
            $columns = $schema->getColumns($name);
            $generated = array_filter($columns, fn (array $column): bool => $column['generation'] !== null);

            $this->tables[] = new Table(
                $name,
                $primary[0]['columns'] ?? [],
                array_column($generated, 'name'),
                array_column(array_filter($columns, fn (array $column): bool => $column['type_name'] === 'bytea'), 'name'),
            );
        }

        return $this->tables;
    }

    private function query(Table $table): Builder
    {
        return $this->connection->table($table->name);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function whereRow(Table $table, array $row): Builder
    {
        $query = $this->query($table);

        foreach ($table->primaryKey as $column) {
            $query->where($column, $row[$column]);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function writable(Table $table, array $row): array
    {
        // PostgreSQL cuts a binary string at the first zero byte, so it is written as hex.
        foreach ($table->byteaColumns as $column) {
            if (is_string($row[$column])) {
                $row[$column] = '\x'.bin2hex($row[$column]);
            }
        }

        return array_diff_key($row, array_flip($table->generatedColumns));
    }
}
