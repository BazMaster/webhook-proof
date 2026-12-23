<?php

declare(strict_types=1);

namespace WebhookProof\Snapshot;

/**
 * All rows of a database at one moment: table => row key => row.
 */
final readonly class Snapshot
{
    /**
     * @param  array<string, array<string, array<string, mixed>>>  $tables
     */
    public function __construct(public array $tables) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function rows(string $table): array
    {
        return $this->tables[$table] ?? [];
    }

    /**
     * Rows of a table that did not exist in an earlier snapshot.
     *
     * @return array<string, array<string, mixed>>
     */
    public function newRows(string $table, self $earlier): array
    {
        return array_diff_key($this->rows($table), $earlier->rows($table));
    }

    public function sameAs(self $other): bool
    {
        // Loose comparison of arrays ignores the order of rows. Every value is
        // a scalar from the same driver, so serialize() keeps the types strict.
        return $this->fingerprint() === $other->fingerprint();
    }

    private function fingerprint(): string
    {
        $tables = $this->tables;

        foreach ($tables as &$rows) {
            ksort($rows, SORT_STRING);
        }

        ksort($tables);

        return hash('sha256', serialize($tables));
    }
}
