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
