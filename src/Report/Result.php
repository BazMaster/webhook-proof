<?php

declare(strict_types=1);

namespace WebhookProof\Report;

use WebhookProof\Comparison\Difference;

/**
 * The answer of one scenario.
 */
final readonly class Result
{
    /**
     * @param  list<string>  $messages
     */
    private function __construct(
        public Status $status,
        public array $messages,
    ) {}

    public static function pass(string $message): self
    {
        return new self(Status::Pass, [$message]);
    }

    public static function check(string $message): self
    {
        return new self(Status::Check, [$message]);
    }

    public static function notNeeded(string $message): self
    {
        return new self(Status::NotNeeded, [$message]);
    }

    public static function skipped(): self
    {
        return new self(Status::Skipped, ['skipped at your request']);
    }

    public static function notChecked(string $message): self
    {
        return new self(Status::NotChecked, [$message]);
    }

    /**
     * @param  list<Difference>  $differences
     * @param  string  $context  what was done to get these differences
     */
    public static function fromDifferences(array $differences, string $whenSame, string $context = ''): self
    {
        if ($differences === []) {
            return self::pass($whenSame);
        }

        $certain = array_filter($differences, fn (Difference $difference): bool => $difference->certain);

        return new self(
            $certain === [] ? Status::Check : Status::Fail,
            [
                ...($context === '' ? [] : ["{$context}:"]),
                ...array_map(fn (Difference $difference): string => $difference->message, $differences),
            ],
        );
    }
}
