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
        return $this->countDifferentRows($other) === 0;
    }

    /**
     * Rows that were added, deleted or changed.
     */
    public function countDifferentRows(self $other): int
    {
        $count = 0;

        foreach (array_keys($this->tables + $other->tables) as $table) {
            [$rows, $otherRows] = [$this->rows($table), $other->rows($table)];
            $count += count(array_diff_key($otherRows, $rows));

            foreach ($rows as $key => $row) {
                $count += ($otherRows[$key] ?? null) === $row ? 0 : 1;
            }
        }

        return $count;
    }
}
