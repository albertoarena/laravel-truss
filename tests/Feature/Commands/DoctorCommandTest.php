<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    // A clean table and one with a real, high-confidence problem: no primary key.
    Schema::create('members', function ($table) {
        $table->id();
        $table->string('email')->unique();
    });
    Schema::create('ledger', function ($table) {
        $table->string('entry');
    });
});

it('reports the finding and exits 1 when a problem is at the fail level', function () {
    $this->artisan('truss:doctor')
        ->expectsOutputToContain('TRUSS-INT-001')
        ->expectsOutputToContain('ledger')
        ->assertExitCode(1);
});

it('exits 0 and reports a clean run with the none preset', function () {
    $this->artisan('truss:doctor', ['--preset' => 'none'])
        ->expectsOutputToContain('no findings')
        ->assertExitCode(0);
});

it('never fails when --fail-on is never', function () {
    $this->artisan('truss:doctor', ['--fail-on' => 'never'])->assertExitCode(0);
});

it('outputs json with --format=json', function () {
    $this->artisan('truss:doctor', ['--format' => 'json', '--preset' => 'none'])
        ->expectsOutputToContain('"findings"')
        ->expectsOutputToContain('"summary"')
        ->assertExitCode(0);
});

it('rejects an unknown format with exit code 2', function () {
    $this->artisan('truss:doctor', ['--format' => 'nope'])->assertExitCode(2);
});

it('skips a category with --skip', function () {
    $this->artisan('truss:doctor', ['--skip' => 'integrity', '--fail-on' => 'never'])
        ->doesntExpectOutputToContain('TRUSS-INT-001')
        ->assertExitCode(0);
});

it('is also available as truss:check', function () {
    $this->artisan('truss:check', ['--preset' => 'none'])->assertExitCode(0);
});

it('writes GitHub annotations with --format=github', function () {
    $this->artisan('truss:doctor', ['--format' => 'github'])
        ->expectsOutputToContain('::error title=TRUSS-INT-001 ledger::')
        ->assertExitCode(1);
});

it('appends the findings to the GitHub step summary when the variable is set', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'truss-summary-');
    putenv("GITHUB_STEP_SUMMARY={$path}");

    try {
        $this->artisan('truss:doctor', ['--format' => 'github'])->assertExitCode(1);

        expect((string) file_get_contents($path))->toContain('| error | TRUSS-INT-001 | ledger |');
    } finally {
        putenv('GITHUB_STEP_SUMMARY');
        @unlink($path);
    }
});

it('keeps the exit code and warns when the step summary cannot be written', function () {
    putenv('GITHUB_STEP_SUMMARY=/nonexistent-dir/summary.md');

    try {
        $this->artisan('truss:doctor', ['--format' => 'github'])
            ->expectsOutputToContain('Could not write the GitHub step summary')
            ->assertExitCode(1);
    } finally {
        putenv('GITHUB_STEP_SUMMARY');
    }
});

it('never writes a step summary for another format', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'truss-summary-');
    putenv("GITHUB_STEP_SUMMARY={$path}");

    try {
        $this->artisan('truss:doctor', ['--format' => 'json'])->assertExitCode(1);

        expect((string) file_get_contents($path))->toBe('');
    } finally {
        putenv('GITHUB_STEP_SUMMARY');
        @unlink($path);
    }
});

it('writes a JUnit report with --format=junit', function () {
    $this->artisan('truss:doctor', ['--format' => 'junit'])
        ->expectsOutputToContain('<testsuite name="testing"')
        ->expectsOutputToContain('<testcase classname="TRUSS-INT-001" name="ledger">')
        ->assertExitCode(1);
});

function doctorSuppressionFile(array $entries): string
{
    $path = sys_get_temp_dir().'/truss-doctor-ignore-'.uniqid().'.json';
    file_put_contents($path, json_encode(['truss_version' => '1.17.0', 'suppressions' => $entries]));
    config()->set('truss.doctor.suppressions', $path);

    return $path;
}

it('accepts a finding listed in the suppression file and says so', function () {
    $driver = DB::connection('testing')->getDriverName();
    $path = doctorSuppressionFile([['code' => 'TRUSS-INT-001', 'table' => 'ledger', 'column' => null, 'driver' => $driver]]);

    try {
        $this->artisan('truss:doctor')
            ->expectsOutputToContain('Suppressed: 1 accepted by the suppression file')
            ->doesntExpectOutputToContain('TRUSS-INT-001')
            ->assertExitCode(0);
    } finally {
        @unlink($path);
    }
});

it('reports a malformed suppression file and exits 2', function () {
    $path = sys_get_temp_dir().'/truss-doctor-ignore-'.uniqid().'.json';
    file_put_contents($path, '{not json');
    config()->set('truss.doctor.suppressions', $path);

    try {
        $this->artisan('truss:doctor')
            ->expectsOutputToContain($path)
            ->assertExitCode(2);
    } finally {
        @unlink($path);
    }
});

it('reads no suppression file when the setting is null', function () {
    config()->set('truss.doctor.suppressions', null);

    $this->artisan('truss:doctor')
        ->doesntExpectOutputToContain('Suppressed:')
        ->assertExitCode(1);
});

it('resolves a relative suppression path against the application root', function () {
    $name = 'truss-doctor-ignore-'.uniqid().'.json';
    file_put_contents(base_path($name), '{"suppressions": []}');
    config()->set('truss.doctor.suppressions', $name);

    try {
        $this->artisan('truss:doctor')
            ->expectsOutputToContain('Suppressed: 0 accepted by the suppression file')
            ->assertExitCode(1);
    } finally {
        @unlink(base_path($name));
    }
});

function doctorIgnorePath(): string
{
    $path = sys_get_temp_dir().'/truss-doctor-ignore-'.uniqid().'.json';
    config()->set('truss.doctor.suppressions', $path);

    return $path;
}

it('writes every current finding with --generate-suppressions, then the next run passes', function () {
    $path = doctorIgnorePath();

    try {
        $this->artisan('truss:doctor', ['--generate-suppressions' => true])
            ->expectsOutputToContain("Wrote {$path}: accepted 1 error, 0 warning, 0 info.")
            ->assertExitCode(0);

        $file = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        expect($file['suppressions'])->toBe([[
            'code' => 'TRUSS-INT-001',
            'table' => 'ledger',
            'column' => null,
            'driver' => DB::connection('testing')->getDriverName(),
        ]]);

        $this->artisan('truss:doctor')->assertExitCode(0);
    } finally {
        @unlink($path);
    }
});

it('records the connection on each entry when the application manages more than one', function () {
    $path = doctorIgnorePath();
    config()->set('truss.connections', ['testing' => [], 'other' => []]);

    try {
        $this->artisan('truss:doctor', ['--generate-suppressions' => true])->assertExitCode(0);

        $file = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        expect($file['suppressions'][0]['connection'])->toBe('testing');
    } finally {
        @unlink($path);
    }
});

it('refuses to generate a partial file from a filtered run', function (string $option, string $value) {
    $path = doctorIgnorePath();

    $this->artisan('truss:doctor', ['--generate-suppressions' => true, $option => $value])->assertExitCode(2);

    expect(file_exists($path))->toBeFalse();
})->with([
    ['--table', 'ledger'],
    ['--only', 'integrity'],
    ['--skip', 'index'],
]);

it('refuses to generate or review with another format', function (string $flag) {
    doctorIgnorePath();

    $this->artisan('truss:doctor', [$flag => true, '--format' => 'json'])->assertExitCode(2);
})->with(['--generate-suppressions', '--review-suppressions']);

it('refuses to generate and review in one run', function () {
    doctorIgnorePath();

    $this->artisan('truss:doctor', ['--generate-suppressions' => true, '--review-suppressions' => true])->assertExitCode(2);
});

it('refuses to generate when suppressions are turned off, without offering an option artisan lacks', function () {
    config()->set('truss.doctor.suppressions', null);

    $this->artisan('truss:doctor', ['--generate-suppressions' => true])
        ->expectsOutputToContain('set truss.doctor.suppressions to a file path')
        ->doesntExpectOutputToContain('--suppressions=')
        ->assertExitCode(2);
});

it('refuses --preset with --generate-suppressions', function () {
    $path = doctorIgnorePath();

    $this->artisan('truss:doctor', ['--generate-suppressions' => true, '--preset' => 'none'])->assertExitCode(2);

    expect(file_exists($path))->toBeFalse();
});

it('keeps the entries the config only hides when it regenerates', function () {
    $path = doctorIgnorePath();
    $driver = DB::connection('testing')->getDriverName();
    Schema::create('flags', fn ($table) => $table->string('is_active')->primary());
    config()->set('truss.doctor.rules', ['TRUSS-INT-001' => false]);

    try {
        file_put_contents($path, json_encode(['suppressions' => [
            ['code' => 'TRUSS-TYP-002', 'table' => 'flags', 'column' => 'is_active', 'driver' => $driver], // strict-only rule
            ['code' => 'TRUSS-INT-001', 'table' => 'ledger', 'column' => null, 'driver' => $driver],       // disabled rule
            ['code' => 'TRUSS-INT-001', 'table' => 'gone', 'column' => null, 'driver' => $driver],         // really gone
        ]]));

        $this->artisan('truss:doctor', ['--generate-suppressions' => true])
            ->expectsOutputToContain('Removed 1 entry that the schema no longer produces.')
            ->assertExitCode(0);

        $tables = array_column(json_decode((string) file_get_contents($path), true)['suppressions'], 'table');

        expect($tables)->toContain('flags')->toContain('ledger')->not->toContain('gone');
    } finally {
        @unlink($path);
    }
});

it('refuses to overwrite a malformed suppression file', function () {
    $path = doctorIgnorePath();
    file_put_contents($path, '{not json');

    try {
        $this->artisan('truss:doctor', ['--generate-suppressions' => true])->assertExitCode(2);

        expect(file_get_contents($path))->toBe('{not json');
    } finally {
        @unlink($path);
    }
});

it('reviews the file and exits 1 only when an entry is stale', function () {
    $path = doctorIgnorePath();
    $driver = DB::connection('testing')->getDriverName();

    try {
        file_put_contents($path, json_encode(['suppressions' => [
            ['code' => 'TRUSS-INT-001', 'table' => 'ledger', 'column' => null, 'driver' => $driver],
        ]]));

        $this->artisan('truss:doctor', ['--review-suppressions' => true])
            ->expectsOutputToContain('1 live, 0 inactive, 0 stale, 0 not compared')
            ->assertExitCode(0);

        file_put_contents($path, json_encode(['suppressions' => [
            ['code' => 'TRUSS-INT-001', 'table' => 'gone', 'column' => null, 'driver' => $driver],
        ]]));

        $this->artisan('truss:doctor', ['--review-suppressions' => true])
            ->expectsOutputToContain('Stale (nothing produces it, remove it): TRUSS-INT-001 gone')
            ->assertExitCode(1);
    } finally {
        @unlink($path);
    }
});

it('reviews against every rule, so a preset, a disabled rule or an ignore never makes an entry stale', function () {
    $path = doctorIgnorePath();
    $driver = DB::connection('testing')->getDriverName();
    Schema::create('flags', fn ($table) => $table->string('is_active')->primary());
    config()->set('truss.doctor.rules', ['TRUSS-INT-001' => false]);
    config()->set('truss.doctor.ignore', ['TRUSS-IDX-006' => ['members']]);

    try {
        file_put_contents($path, json_encode(['suppressions' => [
            ['code' => 'TRUSS-TYP-002', 'table' => 'flags', 'column' => 'is_active', 'driver' => $driver],
            ['code' => 'TRUSS-INT-001', 'table' => 'ledger', 'column' => null, 'driver' => $driver],
        ]]));

        $this->artisan('truss:doctor', ['--review-suppressions' => true, '--fail-on' => 'info', '--preset' => 'recommended'])
            ->expectsOutputToContain('0 live, 2 inactive, 0 stale, 0 not compared')
            ->expectsOutputToContain('Inactive (its rule is disabled in config): TRUSS-INT-001 ledger')
            ->expectsOutputToContain('Inactive (its rule is not in the recommended preset): TRUSS-TYP-002 flags.is_active')
            ->assertExitCode(0);
    } finally {
        @unlink($path);
    }
});

it('does not compare an entry written on another driver', function () {
    $path = doctorIgnorePath();
    file_put_contents($path, json_encode(['suppressions' => [
        ['code' => 'TRUSS-INT-001', 'table' => 'ledger', 'column' => null, 'driver' => 'not-this-driver'],
    ]]));

    try {
        $this->artisan('truss:doctor', ['--review-suppressions' => true])
            ->expectsOutputToContain('0 stale, 1 not compared')
            ->assertExitCode(0);
    } finally {
        @unlink($path);
    }
});

it('says there is nothing to review when there is no file', function () {
    doctorIgnorePath();

    $this->artisan('truss:doctor', ['--review-suppressions' => true])
        ->expectsOutputToContain('Nothing to review')
        ->assertExitCode(0);
});

it('ignores an empty --preset when it generates', function () {
    $path = doctorIgnorePath();

    try {
        $this->artisan('truss:doctor', ['--generate-suppressions' => true, '--preset' => ''])->assertExitCode(0);
    } finally {
        @unlink($path);
    }
});

it('keeps an entry for an excluded table when it regenerates', function () {
    $path = doctorIgnorePath();
    $driver = DB::connection('testing')->getDriverName();
    config()->set('truss.doctor.exclude', ['ledger']);

    try {
        file_put_contents($path, json_encode(['suppressions' => [
            ['code' => 'TRUSS-INT-001', 'table' => 'ledger', 'column' => null, 'driver' => $driver],
        ]]));

        $this->artisan('truss:doctor', ['--generate-suppressions' => true])
            ->doesntExpectOutputToContain('Removed')
            ->assertExitCode(0);

        expect(array_column(json_decode((string) file_get_contents($path), true)['suppressions'], 'table'))->toContain('ledger');
    } finally {
        @unlink($path);
    }
});

it('keeps an entry for another connection in a single-connection application', function () {
    $path = doctorIgnorePath();
    $driver = DB::connection('testing')->getDriverName();

    try {
        file_put_contents($path, json_encode(['suppressions' => [
            ['code' => 'TRUSS-INT-001', 'table' => 'gone', 'column' => null, 'driver' => $driver, 'connection' => 'reporting'],
        ]]));

        $this->artisan('truss:doctor', ['--generate-suppressions' => true])
            ->doesntExpectOutputToContain('Removed')
            ->assertExitCode(0);

        expect(array_column(json_decode((string) file_get_contents($path), true)['suppressions'], 'table'))->toContain('gone');
    } finally {
        @unlink($path);
    }
});
