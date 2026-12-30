<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Suppression;

/**
 * The plain-text output of `--generate-suppressions` and
 * `--review-suppressions`, shared by the artisan command and the binary so the
 * two print the same bytes.
 */
final class SuppressionText
{
    /**
     * Why these options cannot run together, or null when they can.
     *
     * @param  bool  $filtered  --table, --only or --skip was given
     * @param  bool  $presetGiven  --preset was given
     */
    public static function refusal(bool $generate, bool $review, string $format, bool $filtered, bool $presetGiven = false): ?string
    {
        return match (true) {
            $generate && $review => 'Use --generate-suppressions or --review-suppressions, not both.',
            ($generate || $review) && $format !== 'console' => 'The suppression options print plain text; --format is not supported with them.',
            $generate && $filtered => 'Refusing to generate suppressions from a filtered run: remove --table, --only and --skip, or the file would be partial.',
            $generate && $presetGiven => 'Refusing to generate suppressions with --preset: the file must match what your normal runs report, so set the preset in config.',
            default => null,
        };
    }

    /**
     * @param  bool  $acceptsPath  the command has a --suppressions option
     */
    public static function turnedOff(bool $acceptsPath): string
    {
        return $acceptsPath
            ? 'Suppressions are turned off: set truss.doctor.suppressions, or pass --suppressions=<path>.'
            : 'Suppressions are turned off: set truss.doctor.suppressions to a file path.';
    }

    public static function nothingToReview(string $path): string
    {
        return "No suppression file at {$path}. Nothing to review.\n";
    }

    public static function generated(GeneratedSuppressions $result, string $path): string
    {
        $counts = $result->counts;

        $text = "Wrote {$path}: accepted {$counts['error']} error, {$counts['warning']} warning, {$counts['info']} info.\n";

        if ($result->removed > 0) {
            $noun = $result->removed === 1 ? 'entry' : 'entries';
            $text .= "Removed {$result->removed} {$noun} that the schema no longer produces.\n";
        }

        return $text;
    }

    public static function review(SuppressionReviewResult $result, string $driver): string
    {
        $text = 'Truss doctor suppressions: '.count($result->live).' live, '.count($result->inactive).' inactive, '
            .count($result->stale).' stale, '.count($result->notCompared)." not compared.\n";

        foreach ($result->stale as $entry) {
            $text .= 'Stale (nothing produces it, remove it): '.self::name($entry)."\n";
        }

        foreach ($result->inactive as [$entry, $reason]) {
            $text .= "Inactive ({$reason}): ".self::name($entry)."\n";
        }

        if ($result->notCompared !== []) {
            $count = count($result->notCompared);
            $subject = $count === 1 ? '1 entry was' : "{$count} entries were";
            $text .= "Not compared: {$subject} written for another driver or connection. This run is {$driver}.\n";
        }

        return $text;
    }

    private static function name(Suppression $entry): string
    {
        return $entry->code.' '.($entry->column === null ? $entry->table : "{$entry->table}.{$entry->column}");
    }
}
