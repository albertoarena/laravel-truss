<?php

declare(strict_types=1);

use AlbertoArena\Truss\Facades\Truss;
use AlbertoArena\Truss\Mcp\Tools\GetStructuralReview;
use AlbertoArena\Truss\Mcp\TrussSchemaServer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * The upgrade guard for suppressions.
 *
 * DoctorReport feeds five surfaces: the artisan command, the binary, the
 * dashboard payload, the HTML export and the MCP review tool. Teams commit HTML
 * exports and gate them with `--check`, so one new key in the doctor payload
 * would turn every one of those builds red on upgrade. With no suppression file,
 * every surface must keep the exact shape it had before suppressions existed.
 *
 * The binary's half of this guard is in tests/Cli/DoctorCommandTest.php, since
 * that directory boots no application.
 */

/** The summary keys every surface carried before suppressions existed. */
const DOCTOR_SUMMARY_KEYS = ['total', 'error', 'warning', 'info'];

beforeEach(function (): void {
    // A missing file is the state every existing install is in.
    config()->set('truss.doctor.suppressions', sys_get_temp_dir().'/truss-no-such-file-'.uniqid().'.json');

    Schema::create('members', function ($table): void {
        $table->id();
        $table->string('email')->unique();
    });
    Schema::create('ledger', function ($table): void {
        $table->string('entry');
    });
});

it('keeps the JSON summary shape when no suppression file exists', function (): void {
    $output = new BufferedOutput;
    Artisan::call('truss:doctor', ['--format' => 'json', '--fail-on' => 'never'], $output);

    $report = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);

    expect(array_keys($report))->toBe(['findings', 'summary'])
        ->and(array_keys($report['summary']))->toBe(DOCTOR_SUMMARY_KEYS);
});

it('keeps the console report free of a suppression line when no file exists', function (): void {
    $output = new BufferedOutput;
    Artisan::call('truss:doctor', ['--fail-on' => 'never'], $output);

    expect($output->fetch())
        ->toStartWith('Truss doctor: 1 finding (1 error, 0 warning, 0 info)')
        ->not->toContain('accepted')
        ->not->toContain('ignored');
});

it('keeps the dashboard payload doctor shape when no file exists', function (): void {
    config()->set('truss.enabled', true);

    $payload = Truss::payload();

    expect(array_keys($payload['doctor']))->toBe(['summary', 'findings'])
        ->and(array_keys($payload['doctor']['summary']))->toBe(DOCTOR_SUMMARY_KEYS);
});

it('keeps the HTML export doctor payload shape when no file exists', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'truss-html-');

    expect(Artisan::call('truss:export', ['--format' => 'html', '--output' => $file]))->toBe(0);

    preg_match('#<script type="application/json" data-truss-payload>(.*?)</script>#s', (string) file_get_contents($file), $matches);
    @unlink($file);

    $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

    expect(array_keys($payload['doctor']))->toBe(['summary', 'findings'])
        ->and(array_keys($payload['doctor']['summary']))->toBe(DOCTOR_SUMMARY_KEYS);
});

it('keeps the MCP review payload free of suppression keys when no file exists', function (): void {
    TrussSchemaServer::tool(GetStructuralReview::class)
        ->assertOk()
        ->assertSee('summary')
        ->assertDontSee('suppressed')
        ->assertDontSee('accepted');
});
