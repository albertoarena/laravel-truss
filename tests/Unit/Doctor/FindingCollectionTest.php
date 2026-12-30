<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\FindingCollection;
use AlbertoArena\Truss\Doctor\Severity;

function fcFinding(Severity $severity, string $table, string $code): Finding
{
    return new Finding($code, $severity, 'mysql', $table, null, 'a message', 'a hint');
}

it('is empty when it has no findings', function () {
    expect((new FindingCollection)->isEmpty())->toBeTrue();
    expect(new FindingCollection(fcFinding(Severity::Info, 'a', 'TRUSS-X')))->not->toBeEmpty();
});

it('is countable', function () {
    expect(new FindingCollection(
        fcFinding(Severity::Info, 'a', 'TRUSS-X'),
        fcFinding(Severity::Error, 'b', 'TRUSS-Y'),
    ))->toHaveCount(2);
});

it('sorts by severity, then table, then code', function () {
    $collection = new FindingCollection(
        fcFinding(Severity::Info, 'zebra', 'TRUSS-A'),
        fcFinding(Severity::Error, 'posts', 'TRUSS-IDX-002'),
        fcFinding(Severity::Error, 'posts', 'TRUSS-IDX-001'),
        fcFinding(Severity::Warning, 'apples', 'TRUSS-B'),
    );

    $order = array_map(
        fn (Finding $f): string => "{$f->severity->value}:{$f->table}:{$f->code}",
        $collection->sorted()->all(),
    );

    expect($order)->toBe([
        'error:posts:TRUSS-IDX-001',
        'error:posts:TRUSS-IDX-002',
        'warning:apples:TRUSS-B',
        'info:zebra:TRUSS-A',
    ]);
});

it('is iterable', function () {
    $collection = new FindingCollection(fcFinding(Severity::Error, 'b', 'TRUSS-Y'));
    $tables = [];
    foreach ($collection as $finding) {
        $tables[] = $finding->table;
    }
    expect($tables)->toBe(['b']);
});

it('carries no suppression data by default', function () {
    $collection = new FindingCollection;

    expect($collection->suppressed())->toBeNull()
        ->and($collection->ignoredCount())->toBe(0);
});

it('carries the suppressed findings and the ignored count through sorting', function () {
    $suppressed = new FindingCollection(new Finding('TRUSS-INT-001', Severity::Error, 'c', 'logs', null, 'm', 'h'));

    $collection = (new FindingCollection(
        new Finding('TRUSS-IDX-001', Severity::Warning, 'c', 'b', null, 'm', 'h'),
        new Finding('TRUSS-IDX-001', Severity::Error, 'c', 'a', null, 'm', 'h'),
    ))->withSuppression($suppressed, 3)->sorted();

    expect($collection->suppressed())->toBe($suppressed)
        ->and($collection->ignoredCount())->toBe(3)
        ->and($collection->all()[0]->table)->toBe('a');
});
