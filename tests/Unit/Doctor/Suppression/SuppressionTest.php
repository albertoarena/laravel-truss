<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\Severity;
use AlbertoArena\Truss\Doctor\Suppression\Suppression;

function suppressionFinding(string $code = 'TRUSS-INT-002', string $table = 'audit_log', ?string $column = 'actor_id', string $connection = 'mysql'): Finding
{
    return new Finding($code, Severity::Warning, $connection, $table, $column, 'm', 'h');
}

it('matches a finding on code, table and column', function () {
    $entry = new Suppression('TRUSS-INT-002', 'audit_log', 'actor_id');

    expect($entry->matches(suppressionFinding(), 'mysql', 'mysql'))->toBeTrue()
        ->and($entry->matches(suppressionFinding(code: 'TRUSS-INT-003'), 'mysql', 'mysql'))->toBeFalse()
        ->and($entry->matches(suppressionFinding(table: 'other'), 'mysql', 'mysql'))->toBeFalse()
        ->and($entry->matches(suppressionFinding(column: 'other'), 'mysql', 'mysql'))->toBeFalse()
        ->and($entry->matches(suppressionFinding(column: null), 'mysql', 'mysql'))->toBeFalse();
});

it('matches a table-level finding only with a null column', function () {
    $entry = new Suppression('TRUSS-INT-001', 'logs', null);

    expect($entry->matches(suppressionFinding('TRUSS-INT-001', 'logs', null), 'mysql', 'mysql'))->toBeTrue()
        ->and($entry->matches(suppressionFinding('TRUSS-INT-001', 'logs', 'id'), 'mysql', 'mysql'))->toBeFalse();
});

it('ignores the connection name when the entry has no connection', function () {
    // Connection names do not travel: mysql locally, testing in CI.
    $entry = new Suppression('TRUSS-INT-002', 'audit_log', 'actor_id', driver: 'mysql');

    expect($entry->matches(suppressionFinding(connection: 'testing'), 'mysql', 'testing'))->toBeTrue();
});

it('applies only on the driver it was generated on', function () {
    $entry = new Suppression('TRUSS-INT-002', 'audit_log', 'actor_id', driver: 'mysql');

    expect($entry->appliesTo('mysql', 'mysql'))->toBeTrue()
        ->and($entry->appliesTo('sqlite', 'mysql'))->toBeFalse()
        ->and($entry->matches(suppressionFinding(), 'sqlite', 'mysql'))->toBeFalse();
});

it('applies on any driver when it names none', function () {
    expect((new Suppression('TRUSS-INT-002', 'audit_log', 'actor_id'))->appliesTo('pgsql', 'x'))->toBeTrue();
});

it('filters on the connection when it names one', function () {
    $entry = new Suppression('TRUSS-IDX-003', 'orders', null, connection: 'reporting');

    expect($entry->appliesTo('mysql', 'reporting'))->toBeTrue()
        ->and($entry->appliesTo('mysql', 'mysql'))->toBeFalse();
});

it('ignores the connection filter when the caller has no application connection', function () {
    // The binary always calls its connection `truss`, so it passes null.
    $entry = new Suppression('TRUSS-IDX-003', 'orders', null, connection: 'reporting');

    expect($entry->appliesTo('mysql', null))->toBeTrue();
});
