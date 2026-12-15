<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Suppression\GeneratedSuppressions;
use AlbertoArena\Truss\Doctor\Suppression\Suppression;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionReviewResult;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionSet;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionText;

it('says what generate accepted, by severity, and what it removed', function () {
    $text = SuppressionText::generated(
        new GeneratedSuppressions(new SuppressionSet, ['error' => 3, 'warning' => 41, 'info' => 2], 1),
        'truss-doctor-ignore.json',
    );

    expect($text)->toBe(
        "Wrote truss-doctor-ignore.json: accepted 3 error, 41 warning, 2 info.\n"
        ."Removed 1 entry that the schema no longer produces.\n"
    );
});

it('leaves out the removal line when nothing was removed', function () {
    $text = SuppressionText::generated(new GeneratedSuppressions(new SuppressionSet, ['error' => 0, 'warning' => 1, 'info' => 0], 0), 'f.json');

    expect($text)->toBe("Wrote f.json: accepted 0 error, 1 warning, 0 info.\n");
});

it('summarises a review and lists every entry that needs attention', function () {
    $text = SuppressionText::review(new SuppressionReviewResult(
        live: [new Suppression('TRUSS-IDX-001', 'posts', 'user_id')],
        inactive: [[new Suppression('TRUSS-INT-002', 'audit_log', 'actor_id'), 'an ignore pattern covers it']],
        stale: [new Suppression('TRUSS-INT-001', 'gone', null)],
        notCompared: [new Suppression('TRUSS-IDX-001', 'posts', null, 'mysql'), new Suppression('TRUSS-IDX-001', 'tags', null, 'mysql')],
    ), 'sqlite');

    expect($text)->toBe(
        "Truss doctor suppressions: 1 live, 1 inactive, 1 stale, 2 not compared.\n"
        ."Stale (nothing produces it, remove it): TRUSS-INT-001 gone\n"
        ."Inactive (an ignore pattern covers it): TRUSS-INT-002 audit_log.actor_id\n"
        ."Not compared: 2 entries were written for another driver or connection. This run is sqlite.\n"
    );
});

it('reports a clean review in one line', function () {
    expect(SuppressionText::review(new SuppressionReviewResult([new Suppression('TRUSS-IDX-001', 'posts', null)], [], [], []), 'mysql'))
        ->toBe("Truss doctor suppressions: 1 live, 0 inactive, 0 stale, 0 not compared.\n");
});

it('refuses --preset with generate, since the preset decides what gets written', function () {
    expect(SuppressionText::refusal(true, false, 'console', filtered: false, presetGiven: true))
        ->toContain('--preset')
        ->and(SuppressionText::refusal(false, true, 'console', filtered: false, presetGiven: true))->toBeNull();
});

it('mentions a path option only where one exists', function () {
    expect(SuppressionText::turnedOff(acceptsPath: false))->not->toContain('pass a path')
        ->and(SuppressionText::turnedOff(acceptsPath: true))->toContain('--suppressions');
});
