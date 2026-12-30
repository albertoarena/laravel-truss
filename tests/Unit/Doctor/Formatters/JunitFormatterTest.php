<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\FindingCollection;
use AlbertoArena\Truss\Doctor\Formatters\JunitFormatter;
use AlbertoArena\Truss\Doctor\RuleRegistry;
use AlbertoArena\Truss\Doctor\Rules\Index\ForeignKeyWithoutIndex;
use AlbertoArena\Truss\Doctor\Rules\Integrity\MissingPrimaryKey;
use AlbertoArena\Truss\Doctor\Rules\Type\MoneyAsFloat;
use AlbertoArena\Truss\Doctor\Severity;

function junitFinding(string $code = 'TRUSS-INT-001', Severity $severity = Severity::Error, string $table = 'users', ?string $column = null, string $message = 'Table users has no primary key.', string $hint = 'Add a primary key.'): Finding
{
    return new Finding($code, $severity, 'mysql', $table, $column, $message, $hint);
}

function junitRules(): array
{
    return [new MissingPrimaryKey, new ForeignKeyWithoutIndex, new MoneyAsFloat];
}

function junitIsValid(string $xml): bool
{
    $document = new DOMDocument;
    $document->loadXML($xml);

    return $document->schemaValidate(dirname(__DIR__, 3).'/Fixtures/junit/junit.xsd');
}

it('writes a suite with a failure per finding at the fail level and a pass per clean rule', function () {
    $xml = (new JunitFormatter(junitRules(), Severity::Error, 'mysql'))->format(new FindingCollection(
        junitFinding(),
        junitFinding('TRUSS-IDX-001', Severity::Error, 'posts', 'user_id', 'No index.', 'Add one.'),
    ));

    expect($xml)->toBe(<<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites name="truss-doctor" tests="3" failures="2" skipped="0">
  <testsuite name="mysql" tests="3" failures="2" skipped="0">
    <testcase classname="TRUSS-INT-001" name="users">
      <failure type="error" message="Table users has no primary key.">Table users has no primary key.

Add a primary key.</failure>
    </testcase>
    <testcase classname="TRUSS-IDX-001" name="posts.user_id">
      <failure type="error" message="No index.">No index.

Add one.</failure>
    </testcase>
    <testcase classname="TRUSS-TYP-001" name="(no findings)"/>
  </testsuite>
</testsuites>

XML)
        ->and(junitIsValid($xml))->toBeTrue();
});

it('repeats the finding in the failure body, because GitLab shows the body and not the message attribute', function () {
    $xml = (new JunitFormatter(junitRules(), Severity::Error, 'mysql'))->format(new FindingCollection(
        junitFinding('TRUSS-IDX-001', Severity::Error, 'posts', 'user_id', 'No index.', 'Add one.'),
    ));

    expect($xml)->toContain('<failure type="error" message="No index.">No index.'."\n\nAdd one.</failure>");
});

it('passes a finding below the fail level and keeps it in system-out', function () {
    $xml = (new JunitFormatter(junitRules(), Severity::Error, 'mysql'))->format(new FindingCollection(
        junitFinding('TRUSS-TYP-001', Severity::Warning, 'orders', 'total', 'Money as float.', 'Use decimal.'),
    ));

    expect($xml)->toContain('failures="0"')
        ->toContain("<testcase classname=\"TRUSS-TYP-001\" name=\"orders.total\">\n      <system-out>warning: Money as float. Use decimal.</system-out>\n    </testcase>")
        ->and(junitIsValid($xml))->toBeTrue();
});

it('fails nothing when the run never fails', function () {
    $xml = (new JunitFormatter(junitRules(), null, 'mysql'))->format(new FindingCollection(junitFinding()));

    expect($xml)->toContain('failures="0"')->not->toContain('<failure');
});

it('reports a clean run as one passing case per active rule', function () {
    $xml = (new JunitFormatter(junitRules(), Severity::Error, 'mysql'))->format(new FindingCollection);

    expect(substr_count($xml, 'name="(no findings)"'))->toBe(3)
        ->and($xml)->toContain('tests="3" failures="0"')
        ->and(junitIsValid($xml))->toBeTrue();
});

it('escapes markup and quotes in names and messages', function () {
    $xml = (new JunitFormatter(junitRules(), Severity::Error, 'my"conn'))->format(new FindingCollection(
        junitFinding(table: '<t>&"x\'', message: 'a < b & "c"', hint: '</failure><x>'),
    ));

    expect($xml)->toContain('name="&lt;t&gt;&amp;&quot;x&apos;"')
        ->toContain('name="my&quot;conn"')
        ->toContain('&lt;/failure&gt;&lt;x&gt;')
        ->and(junitIsValid($xml))->toBeTrue();
});

it('keeps text with invalid UTF-8 instead of dropping it', function () {
    $xml = (new JunitFormatter(junitRules(), Severity::Error, 'mysql'))->format(new FindingCollection(
        junitFinding(message: "bad \xC3\x28 byte"),
    ));

    expect($xml)->toContain('bad ')->toContain(' byte')
        ->and(junitIsValid($xml))->toBeTrue();
});

it('replaces control characters that XML forbids even when escaped', function () {
    $xml = (new JunitFormatter(junitRules(), Severity::Error, 'mysql'))->format(new FindingCollection(
        junitFinding(table: "t\x01x", message: "m\x0Bn\x1Fo", hint: "tab\tand\nline"),
    ));

    expect($xml)->not->toContain("\x01")->not->toContain("\x0B")->not->toContain("\x1F")
        ->toContain("tab\tand\nline")
        ->and(junitIsValid($xml))->toBeTrue();
});

it('is deterministic and carries no time attributes', function () {
    $formatter = new JunitFormatter(RuleRegistry::default()->all(), Severity::Error, 'mysql');
    $findings = new FindingCollection(junitFinding());

    expect($formatter->format($findings))->toBe($formatter->format($findings))
        ->not->toContain('timestamp')
        ->not->toContain('time=');
});

it('reports a suppressed finding as skipped, which neither fails nor hides it', function () {
    $xml = (new JunitFormatter(junitRules(), Severity::Error, 'mysql'))->format(
        (new FindingCollection)->withSuppression(new FindingCollection(junitFinding()), 0),
    );

    expect($xml)->toContain('tests="3" failures="0" skipped="1"')
        ->toContain("<testcase classname=\"TRUSS-INT-001\" name=\"users\">\n      <skipped message=\"accepted by the suppression file\"/>\n    </testcase>")
        ->not->toContain('classname="TRUSS-INT-001" name="(no findings)"')
        ->and(junitIsValid($xml))->toBeTrue();
});

it('replaces the two noncharacters XML 1.0 also forbids', function () {
    $xml = (new JunitFormatter(junitRules(), Severity::Error, 'mysql'))->format(new FindingCollection(
        junitFinding(message: "a\u{FFFE}b\u{FFFF}c"),
    ));

    expect($xml)->not->toContain("\u{FFFE}")->not->toContain("\u{FFFF}")
        ->and(junitIsValid($xml))->toBeTrue();
});
