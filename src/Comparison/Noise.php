<?php

declare(strict_types=1);

namespace WebhookProof\Comparison;

use WebhookProof\Exceptions\CannotProve;
use WebhookProof\Snapshot\Snapshot;

/**
 * Columns that differ between two normal deliveries of the same event.
 *
 * The second delivery gets a new event id and a clock that is one day ahead.
 * A column that moved by about a day holds a time: it is still compared, but
 * small differences are allowed. Any other column that changed (ids, random
 * tokens) cannot be compared at all.
 */
final readonly class Noise
{
    public const int CLOCK_SHIFT = 86_400;

    /** Adding a month to two neighbouring days can give results up to four days apart. */
    private const int LARGEST_SHIFT = 5 * 86_400;

    /** Wide enough for a check that passes midnight, far less than a billing period. */
    private const int TIME_TOLERANCE = 36 * 3600;

    /**
     * @param  array<string, array<string, bool>>  $columns  table => column => is it a time?
     */
    private function __construct(private array $columns) {}

    public static function between(Snapshot $start, Snapshot $first, Snapshot $second): self
    {
        $columns = [];

        foreach (array_keys($first->tables) as $table) {
            $new = $first->newRows($table, $start);
            $newAgain = $second->newRows($table, $start);

            if (count($new) !== count($newAgain)) {
                throw new CannotProve(
                    "The handler does not do the same thing every time: one delivery created {$table} rows: ".count($new)
                    .', another one: '.count($newAgain).'. Webhook Proof needs a handler with a repeatable result.'
                );
            }

            $pairs = [];

            foreach ($start->rows($table) as $key => $row) {
                $pairs[] = [$first->rows($table)[$key] ?? [], $second->rows($table)[$key] ?? []];
            }

            foreach (array_keys(reset($new) ?: []) as $column) {
                $values = array_column($new, $column);
                $valuesAgain = array_column($newAgain, $column);
                sort($values);
                sort($valuesAgain);

                foreach ($values as $i => $value) {
                    $pairs[] = [[$column => $value], [$column => $valuesAgain[$i]]];
                }
            }

            foreach ($pairs as [$row, $rowAgain]) {
                foreach ($row as $column => $value) {
                    $valueAgain = $rowAgain[$column] ?? null;

                    if ($value !== $valueAgain) {
                        $columns[$table][$column] = ($columns[$table][$column] ?? true) && self::isClock($value, $valueAgain);
                    }
                }
            }
        }

        return new self($columns);
    }

    public function sameValue(string $table, string $column, mixed $expected, mixed $actual): bool
    {
        if ($expected === $actual) {
            return true;
        }

        $isTime = $this->columns[$table][$column] ?? null;

        if ($isTime === null) {
            return false;
        }

        if ($isTime === false) {
            return true;
        }

        $expected = self::timestamp($expected);
        $actual = self::timestamp($actual);

        return $expected !== null && $actual !== null && abs($expected - $actual) <= self::TIME_TOLERANCE;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function stableColumns(string $table, array $row): array
    {
        return array_diff_key($row, $this->columns[$table] ?? []);
    }

    private static function isClock(mixed $value, mixed $valueAgain): bool
    {
        $first = self::timestamp($value);
        $second = self::timestamp($valueAgain);

        return $first !== null && $second !== null && abs($second - $first) <= self::LARGEST_SHIFT;
    }

    private static function timestamp(mixed $value): ?int
    {
        // Unix time between 2001 and 2096.
        if (is_numeric($value) && $value >= 1_000_000_000 && $value < 4_000_000_000) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1) {
            return strtotime($value) ?: null;
        }

        return null;
    }
}
