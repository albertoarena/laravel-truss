<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Suppression;

/**
 * The entries of a suppression file, sorted by state.
 */
final readonly class SuppressionReviewResult
{
    /**
     * @param  list<Suppression>  $live  a finding still matches
     * @param  list<array{0: Suppression, 1: string}>  $inactive  the config hides the finding, with the reason
     * @param  list<Suppression>  $stale  nothing produces it any more
     * @param  list<Suppression>  $notCompared  for another driver or connection
     */
    public function __construct(
        public array $live,
        public array $inactive,
        public array $stale,
        public array $notCompared,
    ) {}

    public function hasStale(): bool
    {
        return $this->stale !== [];
    }
}
