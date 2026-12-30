<?php

declare(strict_types=1);

use AlbertoArena\Truss\Cli\Application;
use AlbertoArena\Truss\Cli\Bootstrapper;
use AlbertoArena\Truss\Cli\Dsn;
use AlbertoArena\Truss\Facades\Truss;
use AlbertoArena\Truss\Mcp\Tools\GetStructuralReview;
use AlbertoArena\Truss\Mcp\TrussSchemaServer;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/*
 * The upgrade guard, in bytes.
 *
 * The files in tests/Fixtures/doctor-upgrade were written by this test on the
 * last release, before suppressions existed. With the default config and no
 * suppression file, every doctor output must still produce exactly those
 * bytes and the same exit code, so nobody who upgrades sees a change until
 * they add a file.
 *
 * TRUSS_WRITE_GOLDEN=1 writes the files instead of comparing. Only do that on
 * the commit the guard is meant to protect, never to make a failure go away.
 *
 * SQLite only: findings depend on the driver, so the bytes do.
 */

beforeEach(function (): void {
    if (DB::connection('testing')->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('the golden files were written on SQLite');
    }

    // The default config, untouched, and no file where it points.
    expect(file_exists(base_path('truss-doctor-ignore.json')))->toBeFalse();

    config()->set('truss.enabled', true);

    Schema::create('members', function ($table): void {
        $table->id();
        $table->string('email');
    });
    Schema::create('ledger', function ($table): void {
        $table->string('entry');
        $table->decimal('amount')->nullable();
    });
    Schema::create('posts', function ($table): void {
        $table->id();
        $table->foreignId('member_id')->constrained('members');
        $table->string('is_published');
        $table->softDeletes();
    });
});

function golden(string $name, string $actual): void
{
    $path = dirname(__DIR__, 2).'/Fixtures/doctor-upgrade/'.$name;

    if (getenv('TRUSS_WRITE_GOLDEN') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path));
}

it('prints the same console report and exit code as the last release', function (): void {
    $output = new BufferedOutput;
    $status = Artisan::call('truss:doctor', [], $output);

    golden('console.txt', $output->fetch());
    golden('console.exit', (string) $status);
    expect($status)->toBe(1);
});

it('prints the same JSON report as the last release', function (): void {
    $output = new BufferedOutput;
    Artisan::call('truss:doctor', ['--format' => 'json'], $output);

    golden('report.json', $output->fetch());
});

it('serves the same dashboard doctor payload as the last release', function (): void {
    golden('dashboard-doctor.json', json_encode(Truss::payload()['doctor'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
});

it('embeds the same doctor payload in the HTML export as the last release', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'truss-golden-');
    expect(Artisan::call('truss:export', ['--format' => 'html', '--output' => $file]))->toBe(0);
    preg_match('#<script type="application/json" data-truss-payload>(.*?)</script>#s', (string) file_get_contents($file), $matches);
    @unlink($file);

    $doctor = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['doctor'];

    golden('html-doctor.json', json_encode($doctor, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
});

it('returns the same MCP review as the last release', function (): void {
    $response = TrussSchemaServer::tool(GetStructuralReview::class);
    $content = (fn () => $this->response->toArray())->call($response);
    unset($content['id']); // a random JSON-RPC request id

    golden('mcp-review.json', json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
});

it('prints the same binary report and exit code as the last release', function (): void {
    $application = Container::getInstance();
    $database = trussCliFixture();
    $previous = (string) getcwd();
    $empty = sys_get_temp_dir().'/truss-golden-cwd-'.uniqid();
    mkdir($empty);
    chdir($empty);

    try {
        Bootstrapper::boot(Dsn::parse('sqlite:'.$database));

        $console = new CommandTester(Application::create()->find('doctor'));
        $status = $console->execute(['--dsn' => 'sqlite:'.$database]);

        $json = new CommandTester(Application::create()->find('doctor'));
        $json->execute(['--dsn' => 'sqlite:'.$database, '--format' => 'json']);
    } finally {
        chdir($previous);
        @rmdir($empty);
        @unlink($database);
        Container::setInstance($application);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($application);
    }

    golden('binary-console.txt', $console->getDisplay());
    golden('binary-console.exit', (string) $status);
    golden('binary-report.json', $json->getDisplay());
    expect($status)->toBe(1);
});
