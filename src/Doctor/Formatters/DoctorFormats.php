<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Formatters;

use AlbertoArena\Truss\Doctor\Contracts\Formatter;
use AlbertoArena\Truss\Doctor\Contracts\Rule;
use AlbertoArena\Truss\Doctor\Severity;
use InvalidArgumentException;

/**
 * The one list of `--format` values both doctor commands accept, and the one
 * place that builds a formatter for them. The artisan command and the binary
 * both call this, so a format cannot exist on one surface only.
 *
 * Some formats need more than the findings: JUnit reports every active rule,
 * including the ones that found nothing, and splits findings on the fail
 * level. That context is passed here and handed to the formatters that use it.
 */
final class DoctorFormats
{
    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return ['console', 'json', 'github', 'junit'];
    }

    public static function isValid(string $format): bool
    {
        return in_array($format, self::names(), true);
    }

    /**
     * @param  list<Rule>  $rules  the active rules for the run
     * @param  Severity|null  $failOn  null when the run never fails
     */
    public static function make(string $format, array $rules, ?Severity $failOn, string $connection): Formatter
    {
        return match ($format) {
            'console' => new ConsoleFormatter,
            'json' => new JsonFormatter,
            'github' => new GithubFormatter(self::stepSummaryPath()),
            'junit' => new JunitFormatter($rules, $failOn, $connection),
            default => throw new InvalidArgumentException("Unknown doctor format [{$format}]."),
        };
    }

    /**
     * GitHub Actions sets this for every step. Read only for the github format,
     * so no other format ever writes a file the user did not ask for.
     */
    private static function stepSummaryPath(): ?string
    {
        $path = getenv('GITHUB_STEP_SUMMARY');

        return is_string($path) && $path !== '' ? $path : null;
    }
}
