<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Suppression;

use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\FindingCollection;
use Closure;

/**
 * Sorts each suppression entry into one of four states, for
 * `--review-suppressions`.
 *
 * The findings it is given come from every rule, with no preset, no ignore
 * pattern and no filter, so an entry is stale only when nothing at all
 * produces it. An entry the config makes irrelevant (its rule is disabled, or
 * an ignore pattern covers it) is inactive, and an entry for another driver or
 * connection is not compared. Only a stale entry is a reason to fail.
 */
final class SuppressionReview
{
    /**
     * @param  FindingCollection  $all  the findings of every rule, unfiltered
     * @param  Closure(Finding): ?string  $inactive  why the config hides a finding, or null
     */
    public function review(SuppressionSet $set, FindingCollection $all, Closure $inactive, string $driver, ?string $connection): SuppressionReviewResult
    {
        $live = [];
        $inactiveEntries = [];
        $stale = [];
        $notCompared = [];

        foreach ($set->entries() as $entry) {
            if (! $entry->appliesTo($driver, $connection)) {
                $notCompared[] = $entry;

                continue;
            }

            $finding = $this->find($entry, $all);

            if ($finding === null) {
                $stale[] = $entry;

                continue;
            }

            $reason = $inactive($finding);

            if ($reason !== null) {
                $inactiveEntries[] = [$entry, $reason];
            } else {
                $live[] = $entry;
            }
        }

        return new SuppressionReviewResult($live, $inactiveEntries, $stale, $notCompared);
    }

    private function find(Suppression $entry, FindingCollection $all): ?Finding
    {
        foreach ($all as $finding) {
            if ($entry->identifies($finding)) {
                return $finding;
            }
        }

        return null;
    }
}
