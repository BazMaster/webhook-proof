<?php

declare(strict_types=1);

namespace WebhookProof\Comparison;

use WebhookProof\Snapshot\Snapshot;

/**
 * Explains how the database differs from the expected result.
 */
final readonly class Comparator
{
    private const int LONGEST_VALUE = 40;

    public function __construct(private TableRules $rules) {}

    /**
     * @param  list<string>  $stripeWrites
     * @return list<Difference>
     */
    public function compare(Expected $expected, Snapshot $actual, array $stripeWrites): array
    {
        $differences = [];

        foreach (array_keys($expected->end->tables) as $table) {
            if ($this->rules->ignoresTable($table)) {
                continue;
            }

            $certain = ! $this->rules->isProbablyLog($table);
            $messages = [
                ...$this->compareNewRows($table, $expected, $actual),
                ...$this->compareOldRows($table, $expected, $actual),
            ];

            foreach ($messages as $message => $tooMuch) {
                $differences[] = new Difference($message, $certain, $tooMuch);
            }
        }

        return [...$differences, ...$this->compareStripeWrites($expected->stripeWrites, $stripeWrites)];
    }

    public function noiseBetween(Snapshot $start, Snapshot $first, Snapshot $second): Noise
    {
        return Noise::between($start, $first, $second, $this->rules);
    }

    /**
     * Did this delivery change anything that is compared?
     */
    public function hasChanges(Snapshot $before, Snapshot $after): bool
    {
        foreach ($before->tables as $table => $rows) {
            if ($this->rules->ignoresTable($table)) {
                continue;
            }

            if ($after->newRows($table, $before) !== [] || $before->newRows($table, $after) !== []) {
                return true;
            }

            foreach ($rows as $key => $row) {
                foreach ($row as $column => $value) {
                    if ($after->rows($table)[$key][$column] !== $value && ! $this->rules->ignoresColumn($table, $column)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Columns that matter but are different after every delivery.
     *
     * @return array{numbers: list<string>, others: list<string>} as "table.column"
     */
    public function uncomparable(Noise $noise): array
    {
        $found = ['numbers' => [], 'others' => []];

        foreach ($noise->uncomparable() as $table => $columns) {
            foreach ($columns as $column) {
                $isId = $column === 'id' || str_ends_with($column, '_id');

                if (! $isId && ! $this->rules->ignoresTable($table) && ! $this->rules->ignoresColumn($table, $column)) {
                    $found[$noise->isSuspicious($table, $column) ? 'numbers' : 'others'][] = "{$table}.{$column}";
                }
            }
        }

        return $found;
    }

    /**
     * @return array<string, bool> message => was the work done too often?
     */
    private function compareNewRows(string $table, Expected $expected, Snapshot $actual): array
    {
        $wanted = $this->sortForPairing($table, $expected->end->newRows($table, $expected->start), $expected->noise);
        $found = $this->sortForPairing($table, $actual->newRows($table, $expected->start), $expected->noise);

        if (count($wanted) !== count($found)) {
            return ["{$table}: ".count($wanted).' expected, '.count($found).' created' => count($found) > count($wanted)];
        }

        $messages = [];

        foreach ($wanted as $i => $row) {
            $messages = [...$messages, ...$this->compareRow($table, [], $row, $found[$i], $expected->noise)];
        }

        return $messages;
    }

    /**
     * Rows that existed before the event.
     *
     * @return array<string, bool>
     */
    private function compareOldRows(string $table, Expected $expected, Snapshot $actual): array
    {
        $messages = [];

        foreach ($expected->start->rows($table) as $key => $before) {
            $wanted = $expected->end->rows($table)[$key] ?? null;
            $found = $actual->rows($table)[$key] ?? null;

            if ($wanted !== null && $found !== null) {
                $messages = [...$messages, ...$this->compareRow($table, $before, $wanted, $found, $expected->noise)];
            } elseif ($wanted !== $found) {
                $messages["{$table}: a row ".($wanted === null ? 'should have been deleted' : 'was deleted')] = false;
            }
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $before  the row before the event, empty for a new row
     * @param  array<string, mixed>  $wanted
     * @param  array<string, mixed>  $found
     * @return array<string, bool>
     */
    private function compareRow(string $table, array $before, array $wanted, array $found, Noise $noise): array
    {
        $messages = [];

        foreach ($wanted as $column => $value) {
            if (! $this->rules->ignoresColumn($table, $column) && ! $noise->sameValue($table, $column, $value, $found[$column] ?? null)) {
                $actual = $found[$column] ?? null;
                $messages["{$table}.{$column}: {$this->show($value)} expected, got {$this->show($actual)}"]
                    = $this->wentTooFar($before[$column] ?? 0, $value, $actual);
            }
        }

        return $messages;
    }

    /**
     * A balance that should go from 100 to 80 and is now 60 was charged twice.
     * At 100 or 90, work is missing.
     */
    private function wentTooFar(mixed $before, mixed $wanted, mixed $actual): bool
    {
        if (! is_numeric($before) || ! is_numeric($wanted) || ! is_numeric($actual)) {
            return false;
        }

        return $wanted > $before ? $actual > $wanted : ($wanted < $before && $actual < $wanted);
    }

    /**
     * New rows have new ids, so they are paired by the columns that can be compared.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortForPairing(string $table, array $rows, Noise $noise): array
    {
        $key = fn (array $row): string => serialize($noise->stableColumns($table, $row));

        // Equal keys keep the order in which the rows were created.
        usort($rows, fn (array $a, array $b): int => $key($a) <=> $key($b));

        return $rows;
    }

    /**
     * @param  list<string>  $expected
     * @param  list<string>  $actual
     * @return list<Difference>
     */
    private function compareStripeWrites(array $expected, array $actual): array
    {
        $expected = $this->countEffects($expected);
        $actual = $this->countEffects($actual);
        $differences = [];

        foreach (array_keys($expected + $actual) as $call) {
            [$wanted, $found] = [$expected[$call] ?? 0, $actual[$call] ?? 0];

            if ($wanted !== $found) {
                $differences[] = new Difference("Stripe API {$call}: {$wanted} expected, {$found} sent", certain: true, tooMuch: $found > $wanted);
            }
        }

        return $differences;
    }

    /**
     * Stripe does nothing for a repeated call with the same idempotency key.
     *
     * @param  list<string>  $calls
     * @return array<string, int>
     */
    private function countEffects(array $calls): array
    {
        $effects = [];
        $seen = [];

        foreach ($calls as $call) {
            $hasKey = str_contains($call, ' #');

            if ($hasKey && isset($seen[$call])) {
                continue;
            }

            $seen[$call] = true;
            $name = explode(' #', $call)[0];
            $effects[$name] = ($effects[$name] ?? 0) + 1;
        }

        return $effects;
    }

    private function show(mixed $value): string
    {
        $text = match (true) {
            $value === null => 'null',
            is_string($value) => mb_check_encoding($value, 'UTF-8') ? "\"{$value}\"" : '(binary)',
            default => (string) json_encode($value),
        };

        return mb_strlen($text) > self::LONGEST_VALUE ? mb_substr($text, 0, self::LONGEST_VALUE).'…' : $text;
    }
}
