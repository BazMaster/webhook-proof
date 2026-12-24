<?php

declare(strict_types=1);

namespace WebhookProof\Report;

/**
 * The results of all scenarios for one handler.
 */
final readonly class Report
{
    private const string FIX_PAGE = 'https://github.com/BazMaster/webhook-proof/blob/main/docs/fixes.md#';

    /**
     * @param  array<string, Result>  $results  scenario name => result
     * @param  list<string>  $notCompared  columns with random values, as "table.column"
     * @param  array<string, float>  $seconds  scenario name => how long it took; skipped ones are missing
     */
    public function __construct(
        public string $title,
        public array $results,
        public array $notCompared = [],
        public array $seconds = [],
    ) {}

    public function has(Status $status): bool
    {
        foreach ($this->results as $result) {
            if ($result->status === $status) {
                return true;
            }
        }

        return false;
    }

    /**
     * Unclear results stop a strict check only.
     */
    public function isSafe(bool $strict = false): bool
    {
        return ! $this->has(Status::Fail)
            && ! $this->has(Status::NotChecked)
            && ! ($strict && $this->has(Status::Check));
    }

    /**
     * The page that explains a failure, or null when there is nothing to fix.
     */
    public function fixUrl(string $scenario): ?string
    {
        return in_array($this->results[$scenario]->status, [Status::Fail, Status::Check], true)
            ? self::FIX_PAGE.str_replace([',', ' '], ['', '-'], $scenario)
            : null;
    }

    public function notComparedText(): string
    {
        return 'Not compared, because the value is new every time: '.implode(', ', $this->notCompared);
    }

    public function toText(): string
    {
        $lines = [$this->title];

        foreach ($this->results as $scenario => $result) {
            foreach ($result->messages as $i => $message) {
                $lines[] = $i === 0
                    ? sprintf('%s %-28s %s', $result->status->symbol(), $scenario, $message)
                    : str_repeat(' ', 31).$message;
            }

            if ($this->fixUrl($scenario) !== null) {
                $lines[] = str_repeat(' ', 31).'How to fix: '.$this->fixUrl($scenario);
            }
        }

        if ($this->notCompared !== []) {
            $lines[] = $this->notComparedText();
        }

        return implode("\n", $lines);
    }
}
