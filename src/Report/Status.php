<?php

declare(strict_types=1);

namespace WebhookProof\Report;

enum Status: string
{
    case Pass = 'pass';

    /** The handler gives a wrong result. */
    case Fail = 'fail';

    /** Something is unusual, and only a person can say if it is wrong. */
    case Check = 'check';

    /** The scenario has no meaning for this handler. */
    case NotNeeded = 'not needed';

    /** The user chose not to run the scenario. */
    case Skipped = 'skipped';

    /** The scenario should have run, but could not. */
    case NotChecked = 'not checked';

    public function symbol(): string
    {
        return match ($this) {
            self::Pass => '✓',
            self::Fail => '✗',
            self::Check => '?',
            self::NotNeeded, self::Skipped, self::NotChecked => '-',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pass => 'green',
            self::Fail => 'red',
            self::Check, self::NotChecked => 'yellow',
            self::NotNeeded, self::Skipped => 'gray',
        };
    }
}
