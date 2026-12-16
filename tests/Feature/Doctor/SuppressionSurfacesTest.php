<?php

declare(strict_types=1);

use AlbertoArena\Truss\Facades\Truss;
use AlbertoArena\Truss\Mcp\Tools\GetStructuralReview;
use AlbertoArena\Truss\Mcp\TrussSchemaServer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/*
 * A suppression file applies on every surface the doctor reaches, not only in
 * the command: the dashboard, the MCP review tool and the HTML export. Each one
 * says that findings were accepted, so nothing reads an accepted list as "no
 * problems". A malformed file never breaks a page or a tool: those surfaces
 * show every finding and say why. The export is a command, so it exits 2.
 */

beforeEach(function (): void {
    Schema::create('members', function ($table): void {
        $table->id();
    });
    Schema::create('ledger', function ($table): void {
        $table->string('entry');
    });

    $this->ignoreFile = sys_get_temp_dir().'/truss-surfaces-'.uniqid().'.json';
    config()->set('truss.doctor.suppressions', $this->ignoreFile);
    config()->set('truss.enabled', true);
});

afterEach(function (): void {
    @unlink($this->ignoreFile);
});

function acceptLedger(string $path): void
{
    file_put_contents($path, json_encode(['suppressions' => [
        ['code' => 'TRUSS-INT-001', 'table' => 'ledger', 'column' => null, 'driver' => DB::connection('testing')->getDriverName()],
    ]]));
}

function htmlDoctorPayload(): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'truss-html-');
    expect(Artisan::call('truss:export', ['--format' => 'html', '--output' => $file]))->toBe(0);
    preg_match('#<script type="application/json" data-truss-payload>(.*?)</script>#s', (string) file_get_contents($file), $matches);
    @unlink($file);

    return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['doctor'];
}

it('applies the file to the dashboard payload and counts what it accepted', function (): void {
    acceptLedger($this->ignoreFile);

    $doctor = Truss::payload()['doctor'];

    expect($doctor['summary'])->toMatchArray(['total' => 0, 'suppressed' => 1])
        ->and($doctor)->not->toHaveKey('suppressions_unreadable');
});

it('shows every finding on the dashboard and flags a malformed file', function (): void {
    file_put_contents($this->ignoreFile, '{not json');
    Log::spy();

    $doctor = Truss::payload()['doctor'];

    expect($doctor['summary']['total'])->toBe(1)
        ->and($doctor['summary'])->not->toHaveKey('suppressed')
        ->and($doctor['suppressions_unreadable'])->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, $this->ignoreFile));
});

it('applies the file to the MCP review and says the findings were accepted, not absent', function (): void {
    acceptLedger($this->ignoreFile);

    TrussSchemaServer::tool(GetStructuralReview::class)
        ->assertOk()
        ->assertSee('"suppressed"')
        ->assertSee('accepted in the suppression file, not absent');
});

it('tells an MCP client when the file is unreadable, so no finding reads as new', function (): void {
    file_put_contents($this->ignoreFile, '{not json');
    Log::spy();

    TrussSchemaServer::tool(GetStructuralReview::class)
        ->assertOk()
        ->assertSee('The suppression file could not be read, so this review shows every finding.')
        ->assertDontSee('unreadable, all findings shown')
        ->assertSee('TRUSS-INT-001');
});

it('applies the file to the HTML export', function (): void {
    acceptLedger($this->ignoreFile);

    expect(htmlDoctorPayload()['summary'])->toMatchArray(['total' => 0, 'suppressed' => 1]);
});

it('refuses an HTML export with a malformed file, rather than baking a notice into it', function (): void {
    file_put_contents($this->ignoreFile, '{not json');
    $file = (string) tempnam(sys_get_temp_dir(), 'truss-html-');

    $status = Artisan::call('truss:export', ['--format' => 'html', '--output' => $file]);
    $output = Artisan::output();
    @unlink($file);

    expect($status)->toBe(2)->and($output)->toContain($this->ignoreFile);
});

it('leaves the formats that carry no doctor report alone when the file is malformed', function (): void {
    file_put_contents($this->ignoreFile, '{not json');

    expect(Artisan::call('truss:export', ['--format' => 'dbml']))->toBe(0);
});

it('warns about a malformed file once, not on every page load', function (): void {
    file_put_contents($this->ignoreFile, '{not json');
    Log::spy();

    Truss::payload();
    Truss::payload();
    TrussSchemaServer::tool(GetStructuralReview::class)->assertOk();

    Log::shouldHaveReceived('warning')->once();
});

it('warns again once the malformed file changes', function (): void {
    file_put_contents($this->ignoreFile, '{not json');
    Log::spy();

    Truss::payload();
    file_put_contents($this->ignoreFile, '{still not json');
    clearstatcache();
    Truss::payload();

    Log::shouldHaveReceived('warning')->twice();
});

it('still logs a malformed file on a cache store that cannot remember anything', function (): void {
    // The null store has no add(), so Repository::add() falls back to put(),
    // which returns false there. That must mean "log", not "already logged".
    config()->set('cache.stores.null', ['driver' => 'null']);
    config()->set('cache.default', 'null');
    file_put_contents($this->ignoreFile, '{not json');
    Log::spy();

    Truss::payload();

    Log::shouldHaveReceived('warning')->once();
});
