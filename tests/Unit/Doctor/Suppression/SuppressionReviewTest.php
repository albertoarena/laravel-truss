<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\FindingCollection;
use AlbertoArena\Truss\Doctor\Severity;
use AlbertoArena\Truss\Doctor\Suppression\Suppression;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionReview;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionSet;

function reviewFinding(string $table, string $code = 'TRUSS-IDX-001'): Finding
{
    return new Finding($code, Severity::Warning, 'mysql', $table, null, 'm', 'h');
}

it('sorts every entry into one of four states', function () {
    $set = new SuppressionSet(
        $live = new Suppression('TRUSS-IDX-001', 'posts', null, 'mysql'),
        $inactive = new Suppression('TRUSS-IDX-001', 'audit_log', null, 'mysql'),
        $stale = new Suppression('TRUSS-IDX-001', 'gone', null, 'mysql'),
        $otherDriver = new Suppression('TRUSS-IDX-001', 'posts', null, 'sqlite'),
        $otherConnection = new Suppression('TRUSS-IDX-001', 'posts', null, 'mysql', 'reporting'),
    );

    $result = (new SuppressionReview)->review(
        $set,
        new FindingCollection(reviewFinding('posts'), reviewFinding('audit_log')),
        inactive: fn (Finding $finding): ?string => $finding->table === 'audit_log' ? 'covered by an ignore pattern' : null,
        driver: 'mysql',
        connection: 'main',
    );

    expect($result->live)->toEqual([$live])
        ->and($result->inactive)->toEqual([[$inactive, 'covered by an ignore pattern']])
        ->and($result->stale)->toEqual([$stale])
        ->and($result->notCompared)->toEqual([$otherDriver, $otherConnection])
        ->and($result->hasStale())->toBeTrue();
});

it('has nothing stale when every entry still matches', function () {
    $result = (new SuppressionReview)->review(
        new SuppressionSet(new Suppression('TRUSS-IDX-001', 'posts', null)),
        new FindingCollection(reviewFinding('posts')),
        fn (): ?string => null,
        'mysql',
        null,
    );

    expect($result->hasStale())->toBeFalse()->and($result->live)->toHaveCount(1);
});
