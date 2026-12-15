<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Suppression;

/**
 * What `--generate-suppressions` is about to write: the full set, how many
 * findings it accepted by severity, and how many old entries it removed.
 */
final readonly class GeneratedSuppressions
{
    /**
     * @param  array{error: int, warning: int, info: int}  $counts
     */
    public function __construct(
        public SuppressionSet $set,
        public array $counts,
        public int $removed,
    ) {}
}
