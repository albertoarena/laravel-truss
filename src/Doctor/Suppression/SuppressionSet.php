<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Suppression;

use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\FindingCollection;

/**
 * The entries of one suppression file, and the one place that splits a run's
 * findings into the active ones and the accepted ones.
 */
final class SuppressionSet
{
    /** @var list<Suppression> */
    private array $entries;

    public function __construct(Suppression ...$entries)
    {
        $this->entries = array_values($entries);
    }

    /**
     * @return list<Suppression>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * The entries in file order: connection, driver, table, code, column, with
     * an absent value first. A regenerate of an unchanged schema then writes
     * the same bytes.
     */
    public function sorted(): self
    {
        $entries = $this->entries;

        usort($entries, fn (Suppression $a, Suppression $b): int => [$a->connection ?? '', $a->driver ?? '', $a->table, $a->code, $a->column ?? '']
            <=> [$b->connection ?? '', $b->driver ?? '', $b->table, $b->code, $b->column ?? '']);

        return new self(...$entries);
    }

    /**
     * Split findings into the active ones and the ones an entry accepts.
     *
     * @return array{0: FindingCollection, 1: FindingCollection} active, suppressed
     */
    public function partition(FindingCollection $findings, string $driver, ?string $connection): array
    {
        $active = [];
        $suppressed = [];

        foreach ($findings as $finding) {
            if ($this->accepts($finding, $driver, $connection)) {
                $suppressed[] = $finding;
            } else {
                $active[] = $finding;
            }
        }

        return [new FindingCollection(...$active), new FindingCollection(...$suppressed)];
    }

    private function accepts(Finding $finding, string $driver, ?string $connection): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry->matches($finding, $driver, $connection)) {
                return true;
            }
        }

        return false;
    }
}
