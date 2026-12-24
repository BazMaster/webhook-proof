<?php

declare(strict_types=1);

namespace WebhookProof\Console;

use WebhookProof\Report\Report;
use WebhookProof\Report\Status;

/**
 * The output of --json. Other programs read it, so a key is never renamed or
 * removed without a new version number. All keys are always there.
 */
final class JsonOutput
{
    private const int VERSION = 1;

    public static function encode(string $check, string $outcome, bool $strict, ?Report $report, ?string $error): string
    {
        return json_encode([
            'version' => self::VERSION,
            'check' => $check,
            'title' => $report?->title,
            'outcome' => $outcome,
            'strict' => $strict,
            'error' => $error,
            'results' => $report === null ? [] : self::results($report),
            'not_compared' => $report === null ? [] : $report->notCompared,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @return list<array{name: string, status: string, messages: list<string>, how_to_fix: string|null, seconds: float|null}>
     */
    private static function results(Report $report): array
    {
        $results = [];

        foreach ($report->results as $name => $result) {
            $results[] = [
                'name' => $name,
                'status' => match ($result->status) {
                    Status::Pass => 'pass',
                    Status::Fail => 'fail',
                    Status::Check => 'check',
                    Status::NotNeeded => 'not_needed',
                    Status::Skipped => 'skipped',
                    Status::NotChecked => 'not_checked',
                },
                'messages' => $result->messages,
                'how_to_fix' => $report->fixUrl($name),
                'seconds' => isset($report->seconds[$name]) ? round($report->seconds[$name], 3) : null,
            ];
        }

        return $results;
    }
}
