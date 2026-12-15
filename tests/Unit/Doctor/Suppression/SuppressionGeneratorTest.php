<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\FindingCollection;
use AlbertoArena\Truss\Doctor\Severity;
use AlbertoArena\Truss\Doctor\Suppression\Suppression;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionGenerator;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionSet;

function generatorFinding(string $table, ?string $column = null, Severity $severity = Severity::Warning, string $code = 'TRUSS-IDX-001'): Finding
{
    return new Finding($code, $severity, 'mysql', $table, $column, 'm', 'h');
}

it('accepts every current finding, recording the driver and no connection', function () {
    $result = (new SuppressionGenerator)->generate(
        new FindingCollection(generatorFinding('posts', 'user_id', Severity::Error), generatorFinding('tags')),
        existing: null,
        driver: 'mysql',
        connection: null,
    );

    expect($result->set->entries())->toEqual([
        new Suppression('TRUSS-IDX-001', 'posts', 'user_id', 'mysql'),
        new Suppression('TRUSS-IDX-001', 'tags', null, 'mysql'),
    ])
        ->and($result->counts)->toBe(['error' => 1, 'warning' => 1, 'info' => 0])
        ->and($result->removed)->toBe(0);
});

it('records the connection when the application manages more than one', function () {
    $result = (new SuppressionGenerator)->generate(new FindingCollection(generatorFinding('posts')), null, 'mysql', 'reporting');

    expect($result->set->entries())->toEqual([new Suppression('TRUSS-IDX-001', 'posts', null, 'mysql', 'reporting')]);
});

it('replaces the entries in its scope and counts the ones no longer produced', function () {
    $existing = new SuppressionSet(
        new Suppression('TRUSS-IDX-001', 'posts', null, 'mysql'),   // still produced
        new Suppression('TRUSS-IDX-001', 'gone', null, 'mysql'),    // no longer produced
        new Suppression('TRUSS-IDX-001', 'legacy', null),           // any driver, so in scope
    );

    $result = (new SuppressionGenerator)->generate(new FindingCollection(generatorFinding('posts')), $existing, 'mysql', null);

    expect($result->set->entries())->toEqual([new Suppression('TRUSS-IDX-001', 'posts', null, 'mysql')])
        ->and($result->removed)->toBe(2);
});

it('keeps the entries for another driver or another connection', function () {
    $existing = new SuppressionSet(
        new Suppression('TRUSS-IDX-001', 'posts', null, 'sqlite'),
        new Suppression('TRUSS-IDX-001', 'orders', null, 'mysql', 'reporting'),
    );

    $result = (new SuppressionGenerator)->generate(new FindingCollection(generatorFinding('tags')), $existing, 'mysql', 'main');

    expect($result->set->entries())->toEqual([
        new Suppression('TRUSS-IDX-001', 'posts', null, 'sqlite'),
        new Suppression('TRUSS-IDX-001', 'orders', null, 'mysql', 'reporting'),
        new Suppression('TRUSS-IDX-001', 'tags', null, 'mysql', 'main'),
    ])->and($result->removed)->toBe(0);
});

it('writes one entry for a finding reported twice', function () {
    $result = (new SuppressionGenerator)->generate(
        new FindingCollection(generatorFinding('posts'), generatorFinding('posts')),
        null,
        'mysql',
        null,
    );

    expect($result->set->entries())->toHaveCount(1);
});

it('keeps the entries the caller marks as inactive, and does not count them as removed', function () {
    $existing = new SuppressionSet(
        $inactive = new Suppression('TRUSS-TYP-009', 'users', 'uuid', 'mysql'),
        new Suppression('TRUSS-IDX-001', 'gone', null, 'mysql'),
    );

    $result = (new SuppressionGenerator)->generate(
        new FindingCollection(generatorFinding('posts')),
        $existing,
        'mysql',
        null,
        keep: [$inactive],
    );

    expect($result->set->entries())->toEqual([
        $inactive,
        new Suppression('TRUSS-IDX-001', 'posts', null, 'mysql'),
    ])->and($result->removed)->toBe(1);
});

it('scopes its replacement by the run connection, not by the connection it records', function () {
    // A single-connection app records no connection on new entries, but an
    // entry written for another connection is out of this run's scope.
    $other = new Suppression('TRUSS-IDX-001', 'gone', null, 'mysql', 'reporting');

    $result = (new SuppressionGenerator)->generate(
        new FindingCollection(generatorFinding('posts')),
        new SuppressionSet($other),
        'mysql',
        null,
        scope: 'main',
    );

    expect($result->set->entries())->toContain($other)->and($result->removed)->toBe(0);
});
