<?php

declare(strict_types=1);

use AlbertoArena\Truss\Cli\Application;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\Console\Command\Command;

/*
 * The doctor from the binary. Its exit codes are the artisan command's,
 * because the thing consuming them is a CI job that cannot tell which surface
 * ran: 0 clean, 1 findings at or above the fail level, 2 a bad option or a
 * schema that could not be read.
 *
 * The fixture's orders.user_id is a foreign key with no index, which SQLite
 * does not create for you, so TRUSS-IDX-001 fires at error severity. That is
 * what makes the default exit code 1 here rather than 0.
 */

beforeEach(function (): void {
    // The binary reads truss-doctor-ignore.json from the working directory, so
    // every test runs from an empty one: a stray file in the repository root
    // must not change what these tests see.
    $this->previousDirectory = (string) getcwd();
    $this->emptyDirectory = sys_get_temp_dir().'/truss-cli-doctor-'.uniqid();
    mkdir($this->emptyDirectory);
    chdir($this->emptyDirectory);
});

afterEach(function (): void {
    chdir($this->previousDirectory);
    @rmdir($this->emptyDirectory);
    Container::setInstance(null);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
    putenv('TRUSS_DSN');
});

it('reports findings and exits non-zero at the default fail level', function (): void {
    $tester = trussCliTester('doctor');

    $status = $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture()]);

    expect($status)->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('Truss doctor:')
        ->and($tester->getDisplay())->toContain('TRUSS-IDX-001');
});

it('exits zero on a schema with nothing to report', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'truss-clean-').'.sqlite';
    (new PDO('sqlite:'.$path))->exec('create table widgets (id integer primary key, label text)');

    $tester = trussCliTester('doctor');

    // "no findings." rather than "0 findings": the formatter has its own
    // wording for a clean pass, and it reads like a verdict rather than a count.
    expect($tester->execute(['--dsn' => 'sqlite:'.$path]))->toBe(Command::SUCCESS)
        ->and($tester->getDisplay())->toContain('no findings');
});

it('honours --fail-on=never, which is how a report runs without gating a build', function (): void {
    $tester = trussCliTester('doctor');

    $status = $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--fail-on' => 'never']);

    expect($status)->toBe(Command::SUCCESS)
        ->and($tester->getDisplay())->toContain('TRUSS-IDX-001');
});

it('raises the bar with --fail-on, so a warning-level gate ignores nothing above it', function (): void {
    // The fixture's finding is an error, so a warning threshold still fails:
    // the flag is a floor, not an equality test.
    $tester = trussCliTester('doctor');

    expect($tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--fail-on' => 'warning']))->toBe(Command::FAILURE);
});

it('emits machine-readable findings with --format=json', function (): void {
    $tester = trussCliTester('doctor');
    $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--format' => 'json', '--fail-on' => 'never']);

    $report = json_decode($tester->getDisplay(), true);

    expect(json_last_error())->toBe(JSON_ERROR_NONE)
        ->and($report['summary']['total'])->toBeGreaterThan(0)
        ->and($report['findings'][0]['code'])->toBe('TRUSS-IDX-001')
        ->and($report['findings'][0]['fingerprint'])->toBeString();
});

it('refuses an invalid option with exit 2 rather than guessing', function (array $options): void {
    $tester = trussCliTester('doctor');

    expect($tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), ...$options]))->toBe(2);
})->with([
    'format' => [['--format' => 'yaml']],
    'preset' => [['--preset' => 'aggressive']],
    'fail-on' => [['--fail-on' => 'sometimes']],
]);

it('narrows to one table', function (): void {
    $tester = trussCliTester('doctor');
    $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--table' => 'users', '--fail-on' => 'never']);

    expect($tester->getDisplay())->not->toContain('TRUSS-IDX-001');
});

it('skips a category, so a run can ignore a whole class of finding', function (): void {
    $tester = trussCliTester('doctor');
    $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--skip' => 'index', '--fail-on' => 'never']);

    expect($tester->getDisplay())->not->toContain('TRUSS-IDX-001');
});

it('answers to check as well, like the artisan command does', function (): void {
    // truss:doctor aliases truss:check. The binary keeps the alias so muscle
    // memory carries across, and so documentation can use either.
    expect(Application::create()->has('check'))->toBeTrue();
});

it('never prints a row of data', function (): void {
    $path = trussCliFixture();
    (new PDO('sqlite:'.$path))->exec("insert into users (email) values ('nobody@example.com')");

    $tester = trussCliTester('doctor');
    $tester->execute(['--dsn' => 'sqlite:'.$path, '--fail-on' => 'never']);

    expect($tester->getDisplay())->not->toContain('nobody@example.com');
});

it('has no --connection option, because one invocation reads one database', function (): void {
    $definition = Application::create()->find('doctor')->getDefinition();

    expect($definition->hasOption('connection'))->toBeFalse()
        ->and($definition->hasOption('dsn'))->toBeTrue();
});

it('reports an unreachable database as 2, never as 1, because 1 already means findings', function (): void {
    // The one exit code in this command that carries two meanings if nobody is
    // careful. A CI job reading 1 concludes "this schema has errors at or
    // above the fail level" and prints the doctor's report; if an unreachable
    // host could also produce 1, that job reports a schema problem that does
    // not exist and hides an infrastructure one that does. The artisan command
    // already draws this line: 2 is a configuration, connection or snapshot
    // error.
    $tester = trussCliTester('doctor');

    expect($tester->execute(['--dsn' => 'mysql://truss:hunter2@127.0.0.1:1/shop']))->toBe(2)
        ->and($tester->getDisplay())->not->toContain('TRUSS-');
});

it('reports a missing or unusable connection string as 2 as well', function (array $args): void {
    // Same reasoning: these are usage errors, and they must not be confused
    // with a verdict about a schema.
    expect(trussCliTester('doctor')->execute($args))->toBe(2);
})->with([
    'none given' => [[]],
    'not a connection string' => [[['--dsn' => 'shop']][0]],
]);

it('keeps the JSON summary shape when no suppression file exists', function (): void {
    // The binary's half of the upgrade guard in
    // tests/Feature/Doctor/NoSuppressionFileTest.php: no file, no new keys.
    $tester = trussCliTester('doctor');
    $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--format' => 'json', '--fail-on' => 'never']);

    $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

    expect(array_keys($report))->toBe(['findings', 'summary'])
        ->and(array_keys($report['summary']))->toBe(['total', 'error', 'warning', 'info']);
});

function cliSuppressionFile(string $contents): string
{
    $path = sys_get_temp_dir().'/truss-cli-ignore-'.uniqid().'.json';
    file_put_contents($path, $contents);

    return $path;
}

it('accepts a finding listed in the file given with --suppressions', function (): void {
    $path = cliSuppressionFile('{"suppressions": [{"code": "TRUSS-IDX-001", "table": "orders", "column": "user_id", "driver": "sqlite"}]}');
    $tester = trussCliTester('doctor');

    $status = $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--suppressions' => $path]);
    @unlink($path);

    expect($tester->getDisplay())->toContain('Suppressed: 1 accepted by the suppression file')
        ->not->toContain('TRUSS-IDX-001');
    expect($status)->toBe(Command::SUCCESS);
});

it('ignores the connection filter, since its own connection name is never the application one', function (): void {
    $path = cliSuppressionFile('{"suppressions": [{"code": "TRUSS-IDX-001", "table": "orders", "column": "user_id", "driver": "sqlite", "connection": "mysql"}]}');
    $tester = trussCliTester('doctor');

    $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--suppressions' => $path]);
    @unlink($path);

    expect($tester->getDisplay())->toContain('Suppressed: 1 accepted');
});

it('reads truss-doctor-ignore.json from the working directory by default', function (): void {
    $directory = sys_get_temp_dir().'/truss-cli-cwd-'.uniqid();
    mkdir($directory);
    file_put_contents($directory.'/truss-doctor-ignore.json', '{"suppressions": []}');
    $previous = (string) getcwd();
    chdir($directory);

    try {
        $tester = trussCliTester('doctor');
        $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture()]);

        expect($tester->getDisplay())->toContain('Suppressed: 0 accepted');
    } finally {
        chdir($previous);
        @unlink($directory.'/truss-doctor-ignore.json');
        @rmdir($directory);
    }
});

it('refuses a malformed suppression file with exit code 2 on stderr', function (): void {
    $path = cliSuppressionFile('{not json');
    $tester = trussCliTester('doctor');

    $status = $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--suppressions' => $path], ['capture_stderr_separately' => true]);
    @unlink($path);

    expect($status)->toBe(2)
        ->and($tester->getErrorOutput())->toContain($path);
});

it('generates a suppression file with no connection on the entries, then passes', function (): void {
    $path = sys_get_temp_dir().'/truss-cli-ignore-'.uniqid().'.json';
    $database = trussCliFixture();

    $generate = trussCliTester('doctor');
    $status = $generate->execute(['--dsn' => 'sqlite:'.$database, '--suppressions' => $path, '--generate-suppressions' => true]);

    $file = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

    $again = trussCliTester('doctor');
    $next = $again->execute(['--dsn' => 'sqlite:'.$database, '--suppressions' => $path]);
    @unlink($path);

    expect($status)->toBe(Command::SUCCESS)
        ->and($generate->getDisplay())->toContain("Wrote {$path}: accepted")
        ->and($file['suppressions'][0])->not->toHaveKey('connection')
        ->and($file['suppressions'][0]['driver'])->toBe('sqlite')
        ->and($next)->toBe(Command::SUCCESS);
});

it('reviews a suppression file and exits 1 on a stale entry', function (): void {
    $path = cliSuppressionFile('{"suppressions": [{"code": "TRUSS-IDX-001", "table": "gone", "column": null, "driver": "sqlite"}]}');
    $tester = trussCliTester('doctor');

    $status = $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--suppressions' => $path, '--review-suppressions' => true]);
    @unlink($path);

    expect($status)->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('Stale (nothing produces it, remove it): TRUSS-IDX-001 gone');
});

it('refuses to generate from a filtered run with exit code 2', function (): void {
    $tester = trussCliTester('doctor');

    $status = $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--generate-suppressions' => true, '--table' => 'orders']);

    expect($status)->toBe(2);
});

it('refuses --preset with --generate-suppressions', function (): void {
    $tester = trussCliTester('doctor');

    $status = $tester->execute(['--dsn' => 'sqlite:'.trussCliFixture(), '--generate-suppressions' => true, '--preset' => 'none'], ['capture_stderr_separately' => true]);

    expect($status)->toBe(2)
        ->and($tester->getErrorOutput())->toContain('--preset')
        ->and(file_exists('truss-doctor-ignore.json'))->toBeFalse();
});
