<?php

declare(strict_types=1);

namespace Workbench\App\Http;

use Workbench\App\Models\Account;

/** WRONG: pays again for every delivery. The account is kept in a property, which is harmless under PHP-FPM. */
final class RememberingHandler
{
    private ?Account $account = null;

    public function __invoke(): void
    {
        $this->account ??= Account::firstOrFail();
        $this->account->balance += 2000;
        $this->account->save();
    }
}
