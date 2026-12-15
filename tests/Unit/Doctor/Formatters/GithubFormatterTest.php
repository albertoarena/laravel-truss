<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\FindingCollection;
use AlbertoArena\Truss\Doctor\Formatters\GithubFormatter;
use AlbertoArena\Truss\Doctor\Severity;

function githubFinding(Severity $severity = Severity::Error, string $table = 'users', ?string $column = null, string $message = 'Table users has no primary key.', string $hint = 'Add a primary key.', ?string $suggestion = null): Finding
{
    return new Finding('TRUSS-INT-001', $severity, 'testing', $table, $column, $message, $hint, $suggestion);
}

it('writes one workflow command per finding, mapped by severity', function () {
    $output = (new GithubFormatter)->format(new FindingCollection(
        githubFinding(Severity::Error),
        githubFinding(Severity::Warning, 'posts', 'user_id', 'No index.', 'Add one.'),
        githubFinding(Severity::Info, 'tags', null, 'Info.', 'Hint.'),
    ));

    expect($output)->toBe(
        "::error title=TRUSS-INT-001 users::Table users has no primary key. Add a primary key.\n"
        ."::warning title=TRUSS-INT-001 posts.user_id::No index. Add one.\n"
        ."::notice title=TRUSS-INT-001 tags::Info. Hint.\n"
    );
});

it('writes nothing for a clean run', function () {
    expect((new GithubFormatter)->format(new FindingCollection))->toBe('');
});

it('leaves the migration suggestion out of the annotation', function () {
    $output = (new GithubFormatter)->format(new FindingCollection(
        githubFinding(suggestion: '$table->id();'),
    ));

    expect($output)->not->toContain('$table->id()');
});

it('escapes the message so a name cannot break or forge an annotation', function (string $raw, string $escaped) {
    $output = (new GithubFormatter)->format(new FindingCollection(
        githubFinding(message: "a{$raw}b", hint: 'h'),
    ));

    expect($output)->toBe("::error title=TRUSS-INT-001 users::a{$escaped}b h\n");
})->with([
    'percent' => ['%', '%25'],
    'carriage return' => ["\r", '%0D'],
    'line feed' => ["\n", '%0A'],
    'forged command' => ["\n::error::fake", '%0A::error::fake'],
]);

it('escapes the title property, which also reserves colons and commas', function (string $raw, string $escaped) {
    $output = (new GithubFormatter)->format(new FindingCollection(
        githubFinding(table: "t{$raw}x", message: 'm', hint: 'h'),
    ));

    expect($output)->toBe("::error title=TRUSS-INT-001 t{$escaped}x::m h\n");
})->with([
    'percent' => ['%', '%25'],
    'carriage return' => ["\r", '%0D'],
    'line feed' => ["\n", '%0A'],
    'colon' => [':', '%3A'],
    'comma' => [',', '%2C'],
]);

it('adds a plain count line when a severity passes the per-step cap', function () {
    $findings = array_map(fn (int $i) => githubFinding(Severity::Warning, "t{$i}"), range(1, 11));
    $findings[] = githubFinding(Severity::Error, 'e');

    $output = (new GithubFormatter)->format(new FindingCollection(...$findings));

    expect($output)->toEndWith(
        "Truss doctor: 1 error, 11 warning, 0 info. GitHub shows a limited number of annotations in each step; run with --format=console for the full list.\n"
    );
});

it('adds no count line when every severity is within the cap', function () {
    $findings = array_map(fn (int $i) => githubFinding(Severity::Error, "t{$i}"), range(1, 10));

    expect((new GithubFormatter)->format(new FindingCollection(...$findings)))
        ->not->toContain('Truss doctor:');
});

it('appends every finding to the step summary when a path is given', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'truss-summary-');
    file_put_contents($path, "earlier step\n");

    (new GithubFormatter($path))->format(new FindingCollection(
        githubFinding(Severity::Error, suggestion: '$table->id();'),
        githubFinding(Severity::Warning, 'posts', 'user_id', 'No | index.', 'Add one.'),
    ));

    $summary = (string) file_get_contents($path);
    @unlink($path);

    expect($summary)->toStartWith("earlier step\n")
        ->toContain('## Truss doctor')
        ->toContain('| error | TRUSS-INT-001 | users | Table users has no primary key. |')
        ->toContain('| warning | TRUSS-INT-001 | posts.user_id | No \| index. |')
        ->toContain('$table->id();');
});

it('points the count line at the step summary when one was written', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'truss-summary-');
    $findings = array_map(fn (int $i) => githubFinding(Severity::Error, "t{$i}"), range(1, 11));

    $output = (new GithubFormatter($path))->format(new FindingCollection(...$findings));
    @unlink($path);

    expect($output)->toContain('see the job summary for the full list');
});

it('truncates the step summary below the size GitHub accepts', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'truss-summary-');
    $long = str_repeat('x', 2000);
    $findings = array_map(fn (int $i) => githubFinding(Severity::Error, "t{$i}", null, $long), range(1, 800));

    (new GithubFormatter($path))->format(new FindingCollection(...$findings));

    $size = filesize($path);
    $summary = (string) file_get_contents($path);
    @unlink($path);

    expect($size)->toBeLessThan(1024 * 1024)
        ->and($summary)->toContain('Truncated: run with --format=console for the full list.');
});

it('writes no step summary for a clean run', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'truss-summary-');

    (new GithubFormatter($path))->format(new FindingCollection);

    expect((string) file_get_contents($path))->toBe('');
    @unlink($path);
});

it('keeps the annotations when the step summary cannot be written', function () {
    $output = (new GithubFormatter('/nonexistent-dir/summary.md'))->format(new FindingCollection(githubFinding()));

    expect($output)->toStartWith('::error title=TRUSS-INT-001 users::');
});

it('reports why the step summary could not be written', function () {
    $formatter = new GithubFormatter('/nonexistent-dir/summary.md');
    $formatter->format(new FindingCollection(githubFinding()));

    expect($formatter->summaryError())->toContain('/nonexistent-dir/summary.md');
});

it('ends with the suppression counts when a file was loaded', function () {
    $output = (new GithubFormatter)->format(
        (new FindingCollection(githubFinding()))->withSuppression(new FindingCollection(githubFinding(table: 'x')), 1),
    );

    expect($output)->toEndWith("Truss doctor: 1 accepted by the suppression file, 1 removed by ignore patterns.\n");
});

it('prints the suppression counts for a clean run when a file was loaded', function () {
    expect((new GithubFormatter)->format((new FindingCollection)->withSuppression(new FindingCollection, 0)))
        ->toBe("Truss doctor: 0 accepted by the suppression file, 0 removed by ignore patterns.\n");
});
