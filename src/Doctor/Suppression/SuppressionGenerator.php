<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Suppression;

use AlbertoArena\Truss\Doctor\FindingCollection;

/**
 * Builds the suppression set `--generate-suppressions` writes.
 *
 * Every current finding becomes an entry. The existing entries in this run's
 * scope (its driver, and its connection when one is given) are replaced rather
 * than merged, so an entry the schema no longer produces is removed and
 * counted, instead of piling up. Entries for another driver or connection,
 * and entries the config only hides, are kept as they are.
 */
final class SuppressionGenerator
{
    /**
     * @param  string|null  $connection  recorded on each entry, for applications with more than one connection
     * @param  list<Suppression>  $keep  in-scope entries to keep as they are: the ones a review calls inactive, which
     *                                   the run cannot produce because the config hides them, not because they are fixed
     * @param  string|null  $scope  the connection this run covers, which decides the entries it replaces; null
     *                              when it covers every connection (the binary). Defaults to $connection.
     */
    public function generate(FindingCollection $findings, ?SuppressionSet $existing, string $driver, ?string $connection, array $keep = [], ?string $scope = null): GeneratedSuppressions
    {
        $counts = ['error' => 0, 'warning' => 0, 'info' => 0];
        $entries = [];

        foreach ($findings as $finding) {
            $entry = new Suppression($finding->code, $finding->table, $finding->column, $driver, $connection);
            $key = implode("\0", [$entry->code, $entry->table, $entry->column ?? '']);

            if (! isset($entries[$key])) {
                $entries[$key] = $entry;
                $counts[$finding->severity->value]++;
            }
        }

        $kept = [];
        $removed = 0;
        $scope ??= $connection;

        foreach ($existing?->entries() ?? [] as $old) {
            if (! $old->appliesTo($driver, $scope) || in_array($old, $keep, false)) {
                $kept[] = $old;

                continue;
            }

            if (! $this->producedAgain($old, $entries)) {
                $removed++;
            }
        }

        return new GeneratedSuppressions(new SuppressionSet(...$kept, ...array_values($entries)), $counts, $removed);
    }

    /**
     * @param  array<string, Suppression>  $entries
     */
    private function producedAgain(Suppression $old, array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($entry->code === $old->code && $entry->table === $old->table && $entry->column === $old->column) {
                return true;
            }
        }

        return false;
    }
}
