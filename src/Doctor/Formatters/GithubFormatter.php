<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Formatters;

use AlbertoArena\Truss\Doctor\Contracts\Formatter;
use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\FindingCollection;
use AlbertoArena\Truss\Doctor\Severity;
use Throwable;

/**
 * GitHub Actions workflow commands: one annotation per finding, so the findings
 * show on the workflow run and in the pull request checks.
 *
 * An annotation names no file or line, because a schema finding has neither,
 * and inventing a migration path would be a guess. GitHub shows only the first
 * few annotations of each kind in a step, so a run that passes the cap ends
 * with one plain line giving the real counts.
 *
 * When a step summary path is given (GitHub sets GITHUB_STEP_SUMMARY), every
 * finding is also appended there as a markdown table, which has no such cap.
 * The summary never changes stdout, and a failure to write it never changes
 * the exit code: the command reads summaryError() and prints a notice.
 */
final class GithubFormatter implements Formatter
{
    /**
     * GitHub documents 10 error and 10 warning annotations per step. Notices
     * are treated the same, to be safe, so the count line can only appear too
     * often, never too rarely.
     */
    private const PER_STEP_CAP = 10;

    /** GitHub refuses a step summary of 1 MiB or more; stay well below it. */
    private const SUMMARY_LIMIT = 1_000_000;

    private const TRUNCATED = "\nTruncated: run with --format=console for the full list.\n";

    private ?string $summaryError = null;

    public function __construct(private readonly ?string $stepSummaryPath = null) {}

    public function format(FindingCollection $findings): string
    {
        $this->summaryError = null;

        $suppression = $this->suppressionLine($findings);

        if ($findings->isEmpty()) {
            return $suppression === null ? '' : $suppression."\n";
        }

        $summaryWritten = $this->writeStepSummary($findings);

        $lines = array_map($this->annotation(...), $findings->all());

        $counts = $this->counts($findings);

        if (max($counts) > self::PER_STEP_CAP) {
            $where = $summaryWritten
                ? 'see the job summary for the full list'
                : 'run with --format=console for the full list';

            $lines[] = "Truss doctor: {$counts['error']} error, {$counts['warning']} warning, {$counts['info']} info. "
                ."GitHub shows a limited number of annotations in each step; {$where}.";
        }

        if ($suppression !== null) {
            $lines[] = $suppression;
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * A plain line with what the suppression file and the ignore patterns
     * removed, or null when no file was loaded.
     */
    private function suppressionLine(FindingCollection $findings): ?string
    {
        $suppressed = $findings->suppressed();

        if ($suppressed === null) {
            return null;
        }

        return 'Truss doctor: '.count($suppressed).' accepted by the suppression file, '
            .$findings->ignoredCount().' removed by ignore patterns.';
    }

    /**
     * Why the step summary could not be written, or null.
     */
    public function summaryError(): ?string
    {
        return $this->summaryError;
    }

    private function annotation(Finding $finding): string
    {
        $command = match ($finding->severity) {
            Severity::Error => 'error',
            Severity::Warning => 'warning',
            Severity::Info => 'notice',
        };

        $title = $this->escapeProperty("{$finding->code} {$this->location($finding)}");
        $message = $this->escapeData("{$finding->message} {$finding->hint}");

        return "::{$command} title={$title}::{$message}";
    }

    private function location(Finding $finding): string
    {
        return $finding->column === null ? $finding->table : "{$finding->table}.{$finding->column}";
    }

    /**
     * GitHub's escaping for the message part of a workflow command.
     */
    private function escapeData(string $value): string
    {
        return strtr($value, ['%' => '%25', "\r" => '%0D', "\n" => '%0A']);
    }

    /**
     * GitHub's escaping for a property, which also reserves `:` and `,`.
     */
    private function escapeProperty(string $value): string
    {
        return strtr($value, ['%' => '%25', "\r" => '%0D', "\n" => '%0A', ':' => '%3A', ',' => '%2C']);
    }

    /**
     * @return array{error: int, warning: int, info: int}
     */
    private function counts(FindingCollection $findings): array
    {
        $counts = ['error' => 0, 'warning' => 0, 'info' => 0];

        foreach ($findings as $finding) {
            $counts[$finding->severity->value]++;
        }

        return $counts;
    }

    private function writeStepSummary(FindingCollection $findings): bool
    {
        if ($this->stepSummaryPath === null || $this->stepSummaryPath === '') {
            return false;
        }

        $markdown = $this->summaryMarkdown($findings);

        try {
            $written = @file_put_contents($this->stepSummaryPath, $markdown, FILE_APPEND);
        } catch (Throwable $e) {
            $written = false;
        }

        if ($written === false) {
            $this->summaryError = "Could not write the GitHub step summary to [{$this->stepSummaryPath}].";

            return false;
        }

        return true;
    }

    private function summaryMarkdown(FindingCollection $findings): string
    {
        $markdown = "## Truss doctor\n\n| Severity | Code | Location | Finding |\n|---|---|---|---|\n";
        $suggestions = '';

        foreach ($findings as $finding) {
            $row = '| '.implode(' | ', array_map($this->cell(...), [
                $finding->severity->value,
                $finding->code,
                $this->location($finding),
                $finding->message,
            ]))." |\n";

            if (strlen($markdown) + strlen($row) + strlen(self::TRUNCATED) > self::SUMMARY_LIMIT) {
                return $markdown.self::TRUNCATED;
            }

            $markdown .= $row;

            if ($finding->suggestion !== null) {
                $suggestions .= "\n**{$finding->code} {$this->cell($this->location($finding))}**\n\n```php\n{$finding->suggestion}\n```\n";
            }
        }

        if ($suggestions !== '' && strlen($markdown) + strlen($suggestions) + 30 < self::SUMMARY_LIMIT) {
            $markdown .= "\n### Suggestions\n".$suggestions;
        }

        return $markdown."\n";
    }

    /**
     * A markdown table cell: one line, with the column separator escaped.
     */
    private function cell(string $value): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $value);
    }
}
