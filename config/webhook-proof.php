<?php

declare(strict_types=1);

return [

    /*
     * The file with your named checks for "php artisan webhook:proof {name}".
     */
    'definitions' => base_path('tests/webhook-proofs.php'),

    /*
     * Where your application keeps its webhook signing secret. During a check
     * these keys get an invented test secret, so your own one is never used.
     * Routes of Laravel Cashier and spatie/laravel-webhook-client are known.
     */
    'secret_config_keys' => [
        'services.stripe.webhook_secret',
        'services.stripe.webhook.secret',
        'stripe.webhook_secret',
        'cashier.webhook.secret',
    ],

    /*
     * Changes here are never reported. "*" matches any text. Tables of Laravel
     * itself, such as jobs, sessions and cache, are always ignored.
     */
    'ignore' => [
        'tables' => [],
        'columns' => ['created_at', 'updated_at'],
    ],

    /*
     * The check changes the database, so it accepts only database hosts that
     * are known to be local. Add the name of your own test server here.
     */
    'allowed_hosts' => [],

    /*
     * The whole database is copied to memory to restore it later.
     */
    'max_rows_per_table' => 10_000,

    /*
     * Concurrent duplicates: how many PHP processes send the event, how long
     * they wait for each other before a write (so that a race is not missed),
     * and after how many seconds a process is stopped.
     */
    'workers' => 4,
    'race_wait_milliseconds' => 2000,
    'worker_timeout' => 60,

    /*
     * Retry after failure: the handler is stopped before each of its writes,
     * up to this number.
     */
    'max_failure_places' => 25,

    /*
     * The script that starts worker processes. Null means "artisan".
     */
    'artisan' => null,

];
