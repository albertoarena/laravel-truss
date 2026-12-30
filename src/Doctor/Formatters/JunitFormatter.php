<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Formatters;

use AlbertoArena\Truss\Doctor\Contracts\Formatter;
use AlbertoArena\Truss\Doctor\Contracts\Rule;
use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\FindingCollection;
use AlbertoArena\Truss\Doctor\Severity;

/**
 * JUnit XML, the test report format that CI systems read.
 *
 * One suite per connection. Every active rule is a check: a rule with no
 * findings is one passing test case, so a clean run reads as passing checks
 * rather than an empty report. Each finding is its own test case, and it is a
 * failure only at or above the fail level, so the CI test report and the exit
 * code always agree. A finding the suppression file accepted is a skipped
 * case: visible in the CI report, and never a failure.
 *
 * Built as text, with no XML extension: Debian and Ubuntu ship XMLWriter in a
 * separate package, Laravel does not need it, and a missing extension would be
 * a fatal error instead of a report. Every value is escaped, and characters
 * that XML 1.0 forbids even when escaped are replaced first, because a single
 * one makes a CI system reject the whole report.
 */
final class JunitFormatter implements Formatter
{
    private const REPLACEMENT = "\u{FFFD}";

    /**
     * @param  list<Rule>  $rules  the active rules, in report order
     * @param  Severity|null  $failOn  null when the run never fails
     */
    public function __construct(
        private readonly array $rules,
        private readonly ?Severity $failOn,
        private readonly string $connection,
    ) {}

    public function format(FindingCollection $findings): string
    {
        $cases = [];
        $failures = 0;
        $skipped = 0;

        foreach ($this->groups($findings) as $code => $group) {
            if ($group === []) {
                $cases[] = '    <testcase classname="'.$this->escape($code).'" name="(no findings)"/>';

                continue;
            }

            foreach ($group as [$finding, $accepted]) {
                if ($accepted) {
                    $skipped++;
                    $cases[] = $this->skippedCase($finding);

                    continue;
                }

                $failed = $this->fails($finding);
                $failures += $failed ? 1 : 0;
                $cases[] = $this->testcase($finding, $failed);
            }
        }

        $counts = 'tests="'.count($cases).'" failures="'.$failures.'" skipped="'.$skipped.'"';

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            ."<testsuites name=\"truss-doctor\" {$counts}>\n"
            .'  <testsuite name="'.$this->escape($this->connection)."\" {$counts}>\n"
            .($cases === [] ? '' : implode("\n", $cases)."\n")
            ."  </testsuite>\n"
            ."</testsuites>\n";
    }

    /**
     * Findings grouped by rule, in the active rules' order, each paired with
     * whether a suppression file accepted it. A rule with no findings maps to
     * an empty list. A finding from a rule outside the active list is kept,
     * after the active ones, rather than lost.
     *
     * @return array<string, list<array{0: Finding, 1: bool}>>
     */
    private function groups(FindingCollection $findings): array
    {
        $groups = [];

        foreach ($this->rules as $rule) {
            $groups[$rule->code()] = [];
        }

        foreach ($findings as $finding) {
            $groups[$finding->code][] = [$finding, false];
        }

        foreach ($findings->suppressed() ?? [] as $finding) {
            $groups[$finding->code][] = [$finding, true];
        }

        return $groups;
    }

    private function skippedCase(Finding $finding): string
    {
        $location = $finding->column === null ? $finding->table : "{$finding->table}.{$finding->column}";

        return '    <testcase classname="'.$this->escape($finding->code).'" name="'.$this->escape($location).'">'
            ."\n      <skipped message=\"accepted by the suppression file\"/>\n    </testcase>";
    }

    private function fails(Finding $finding): bool
    {
        return $this->failOn !== null && $finding->severity->meetsOrExceeds($this->failOn);
    }

    private function testcase(Finding $finding, bool $failed): string
    {
        $location = $finding->column === null ? $finding->table : "{$finding->table}.{$finding->column}";
        $open = '    <testcase classname="'.$this->escape($finding->code).'" name="'.$this->escape($location).'">';

        $body = $failed
            ? '      <failure type="'.$finding->severity->value.'" message="'.$this->escape($finding->message).'">'
                // The message goes in the body too: GitLab shows the body and never the attribute.
                .$this->escape("{$finding->message}\n\n{$this->detail($finding)}").'</failure>'
            : '      <system-out>'.$this->escape("{$finding->severity->value}: {$finding->message} {$this->detail($finding)}").'</system-out>';

        return $open."\n".$body."\n    </testcase>";
    }

    private function detail(Finding $finding): string
    {
        return $finding->suggestion === null ? $finding->hint : "{$finding->hint}\n\n{$finding->suggestion}";
    }

    /**
     * XML-safe text. Forbidden control characters go first (tab, line feed and
     * carriage return are allowed and kept); ENT_SUBSTITUTE then replaces
     * invalid UTF-8 instead of returning an empty string; the two forbidden
     * noncharacters go last.
     */
    private function escape(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', self::REPLACEMENT, $value);

        $escaped = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // U+FFFE and U+FFFF are valid UTF-8 but not valid XML. Replaced after
        // escaping, when the text is known to be valid UTF-8.
        return str_replace(["\u{FFFE}", "\u{FFFF}"], self::REPLACEMENT, $escaped);
    }
}
