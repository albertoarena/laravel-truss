<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Suppression;

use AlbertoArena\Truss\Doctor\Finding;

/**
 * One accepted finding in the suppression file.
 *
 * It names the finding by its code, table and column, the readable fields a
 * reviewer can check in a pull request, and never by Finding::fingerprint():
 * that hash includes the connection name, and connection names do not travel
 * (`mysql` on a laptop, `testing` in CI, and the binary always uses `truss`).
 *
 * The driver and the connection are filters. A driver filter exists because
 * findings differ by driver, so an entry accepted on MySQL says nothing about
 * SQLite. A connection filter exists for applications with more than one
 * connection, and it is applied only where an application connection exists.
 */
final readonly class Suppression
{
    public function __construct(
        public string $code,
        public string $table,
        public ?string $column,
        public ?string $driver = null,
        public ?string $connection = null,
    ) {}

    /**
     * True when this entry is in scope for a run on this driver and connection.
     * A null connection means the caller has no application connection (the
     * binary), so the connection filter does not apply.
     */
    public function appliesTo(string $driver, ?string $connection): bool
    {
        if ($this->driver !== null && $this->driver !== $driver) {
            return false;
        }

        return $this->connection === null || $connection === null || $this->connection === $connection;
    }

    public function matches(Finding $finding, string $driver, ?string $connection): bool
    {
        return $this->appliesTo($driver, $connection) && $this->identifies($finding);
    }

    /**
     * True when this entry names the finding, whatever the driver or connection.
     */
    public function identifies(Finding $finding): bool
    {
        return $this->code === $finding->code
            && $this->table === $finding->table
            && $this->column === $finding->column;
    }
}
