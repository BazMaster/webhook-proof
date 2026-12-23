<?php

declare(strict_types=1);

namespace WebhookProof\Snapshot;

final readonly class Table
{
    /**
     * @param  string  $name  without the connection's table prefix
     * @param  list<string>  $primaryKey
     * @param  list<string>  $generatedColumns  computed by the database, so they cannot be written
     * @param  list<string>  $byteaColumns  binary columns of PostgreSQL
     */
    public function __construct(
        public string $name,
        public array $primaryKey,
        public array $generatedColumns,
        public array $byteaColumns,
    ) {}
}
