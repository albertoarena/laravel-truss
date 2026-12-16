<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\DoctorReport;
use AlbertoArena\Truss\Doctor\Suppression\Suppression;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionSet;
use AlbertoArena\Truss\Tests\Support\SchemaBuilder;
use Illuminate\Support\Facades\DB;

it('runs the configured rules over a snapshot and returns findings', function () {
    $snapshot = SchemaBuilder::make('testing')
        ->table('ledger', fn ($t) => $t->string('note')) // no primary key -> INT-001
        ->build();

    expect((new DoctorReport)->for('testing', $snapshot))
        ->toHaveFinding('TRUSS-INT-001', table: 'ledger');
});

it('runs the recommended preset by default and adds heuristics under strict', function () {
    $snapshot = SchemaBuilder::make('testing')
        ->table('flags', fn ($t) => $t->id()->string('is_active')) // is_* varchar -> TYP-002 (heuristic)
        ->build();

    // recommended (default) keeps heuristic rules quiet.
    expect((new DoctorReport)->for('testing', $snapshot))
        ->not->toHaveFinding('TRUSS-TYP-002', table: 'flags');

    // strict switches them on.
    expect((new DoctorReport)->for('testing', $snapshot, preset: 'strict'))
        ->toHaveFinding('TRUSS-TYP-002', table: 'flags');
});

it('drops excluded tables before running rules', function () {
    config()->set('truss.doctor.exclude', ['ledger']);

    $snapshot = SchemaBuilder::make('testing')
        ->table('ledger', fn ($t) => $t->string('note')) // would be INT-001
        ->build();

    expect((new DoctorReport)->for('testing', $snapshot))->toBeClean();
});

it('serializes a report to a payload with a summary and per-finding confidence and category', function () {
    $snapshot = SchemaBuilder::make('testing')
        ->table('ledger', fn ($t) => $t->string('note'))
        ->build();

    $report = new DoctorReport;
    $payload = $report->toArray($report->for('testing', $snapshot));

    expect($payload['summary'])->toMatchArray(['total' => 1, 'error' => 1, 'warning' => 0, 'info' => 0]);

    expect($payload['findings'][0])
        ->toHaveKeys(['code', 'severity', 'table', 'column', 'message', 'hint', 'confidence', 'category'])
        ->and($payload['findings'][0]['code'])->toBe('TRUSS-INT-001')
        ->and($payload['findings'][0]['severity'])->toBe('error')
        ->and($payload['findings'][0]['confidence'])->toBe('high')
        ->and($payload['findings'][0]['category'])->toBe('integrity');
});

it('marks a heuristic finding with heuristic confidence in the payload', function () {
    $snapshot = SchemaBuilder::make('testing')
        ->table('flags', fn ($t) => $t->id()->string('is_active'))
        ->build();

    $report = new DoctorReport;
    $payload = $report->toArray($report->for('testing', $snapshot, preset: 'strict'));

    $typ = collect($payload['findings'])->firstWhere('code', 'TRUSS-TYP-002');

    expect($typ['confidence'])->toBe('heuristic');
});

it('lists the active rules for a preset, config overrides and category filters', function () {
    config()->set('truss.doctor.rules', ['TRUSS-TYP-002' => true, 'TRUSS-INT-001' => false]);

    $codes = fn (array $rules): array => array_map(fn ($rule) => $rule->code(), $rules);
    $report = new DoctorReport;

    expect($codes($report->activeRules('recommended')))
        ->toContain('TRUSS-TYP-002')
        ->not->toContain('TRUSS-INT-001')
        ->not->toContain('TRUSS-TYP-009')
        ->and($codes($report->activeRules('strict', only: ['type'])))
        ->each->toStartWith('TRUSS-TYP-');
});

it('adds the suppression counts to the payload summary only with a file', function () {
    $snapshot = SchemaBuilder::make('testing')
        ->table('ledger', fn ($t) => $t->string('note'))
        ->table('notes', fn ($t) => $t->string('body'))
        ->build();

    $report = new DoctorReport;
    $driver = DB::connection('testing')->getDriverName();

    $without = $report->toArray($report->for('testing', $snapshot));
    $with = $report->toArray($report->for('testing', $snapshot, suppressions: new SuppressionSet(
        new Suppression('TRUSS-INT-001', 'ledger', null, $driver),
    )));

    expect(array_keys($without['summary']))->toBe(['total', 'error', 'warning', 'info'])
        ->and($with['summary'])->toMatchArray(['total' => 1, 'suppressed' => 1, 'ignored' => 0]);
});

it('loads the configured suppression file, or nothing when it is missing or disabled', function () {
    $path = sys_get_temp_dir().'/truss-doctor-ignore-'.uniqid().'.json';
    file_put_contents($path, '{"suppressions": [{"code": "TRUSS-INT-001", "table": "ledger"}]}');

    try {
        config()->set('truss.doctor.suppressions', $path);
        expect((new DoctorReport)->loadSuppressions()?->entries())->toHaveCount(1);

        config()->set('truss.doctor.suppressions', $path.'.missing');
        expect((new DoctorReport)->loadSuppressions())->toBeNull();

        config()->set('truss.doctor.suppressions', null);
        expect((new DoctorReport)->loadSuppressions())->toBeNull();

        expect((new DoctorReport)->loadSuppressions($path)?->entries())->toHaveCount(1);
    } finally {
        @unlink($path);
    }
});

it('falls back to the default file when a config published before suppressions has no key for it', function () {
    // mergeConfigFrom merges only the top level, so a published `doctor` array
    // from an older release replaces the packaged one, key and all.
    config()->set('truss.doctor', ['preset' => 'recommended']);

    expect((new DoctorReport)->suppressionPath())->toBe(base_path('truss-doctor-ignore.json'));
});

it('reads no file when the key is present and null', function () {
    config()->set('truss.doctor', ['preset' => 'recommended', 'suppressions' => null]);

    expect((new DoctorReport)->suppressionPath())->toBeNull();
});
