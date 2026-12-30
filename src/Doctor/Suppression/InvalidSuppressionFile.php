<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Suppression;

use RuntimeException;

/**
 * The suppression file exists but cannot be read as one. It is never treated as
 * empty: that would fail a build with findings the team had accepted, and the
 * cause would be invisible.
 */
final class InvalidSuppressionFile extends RuntimeException
{
    public static function at(string $path, string $reason): self
    {
        return new self("The doctor suppression file [{$path}] is not valid: {$reason}");
    }
}
