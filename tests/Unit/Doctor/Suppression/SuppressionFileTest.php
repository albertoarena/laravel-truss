<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Suppression\InvalidSuppressionFile;
use AlbertoArena\Truss\Doctor\Suppression\Suppression;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionFile;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionSet;

function suppressionPath(): string
{
    return sys_get_temp_dir().'/truss-suppressions-'.uniqid().'.json';
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/truss-suppressions-*') ?: [] as $file) {
        @unlink($file);
    }
});

it('returns null when there is no file', function () {
    expect(SuppressionFile::read(suppressionPath()))->toBeNull();
});

it('reads the entries in the file', function () {
    $path = suppressionPath();
    file_put_contents($path, json_encode(['truss_version' => '1.17.0', 'suppressions' => [
        ['code' => 'TRUSS-INT-002', 'table' => 'audit_log', 'column' => 'actor_id', 'driver' => 'mysql'],
        ['code' => 'TRUSS-IDX-003', 'table' => 'orders', 'column' => null, 'driver' => 'pgsql', 'connection' => 'reporting'],
        ['code' => 'TRUSS-INT-001', 'table' => 'logs'],
    ]]));

    expect(SuppressionFile::read($path)?->entries())->toEqual([
        new Suppression('TRUSS-INT-002', 'audit_log', 'actor_id', 'mysql'),
        new Suppression('TRUSS-IDX-003', 'orders', null, 'pgsql', 'reporting'),
        new Suppression('TRUSS-INT-001', 'logs', null),
    ]);
});

it('refuses a malformed file instead of reading it as empty', function (string $contents) {
    $path = suppressionPath();
    file_put_contents($path, $contents);

    SuppressionFile::read($path);
})->throws(InvalidSuppressionFile::class)->with([
    'not json' => ['{not json'],
    'truncated' => ['{"suppressions": [{"code": "TRUSS-INT-001", "tab'],
    'not an object' => ['[]'],
    'no list' => ['{"truss_version": "1.17.0"}'],
    'list is an object' => ['{"suppressions": {"a": 1}}'],
    'entry not an object' => ['{"suppressions": ["TRUSS-INT-001"]}'],
    'missing code' => ['{"suppressions": [{"table": "logs"}]}'],
    'missing table' => ['{"suppressions": [{"code": "TRUSS-INT-001"}]}'],
    'column not a string' => ['{"suppressions": [{"code": "TRUSS-INT-001", "table": "logs", "column": 5}]}'],
    'driver not a string' => ['{"suppressions": [{"code": "TRUSS-INT-001", "table": "logs", "driver": true}]}'],
]);

it('names the path in the error', function () {
    $path = suppressionPath();
    file_put_contents($path, '{not json');

    expect(fn () => SuppressionFile::read($path))->toThrow(InvalidSuppressionFile::class, $path);
});

it('writes a stable file: sorted, fixed key order, pretty, LF and a trailing newline', function () {
    $path = suppressionPath();

    SuppressionFile::write($path, new SuppressionSet(
        new Suppression('TRUSS-INT-002', 'users', 'b', 'mysql'),
        new Suppression('TRUSS-INT-001', 'logs', null, 'mysql'),
        new Suppression('TRUSS-INT-002', 'users', 'a', 'mysql'),
        new Suppression('TRUSS-IDX-003', 'orders', null, 'pgsql', 'reporting'),
    ), '1.17.0');

    expect((string) file_get_contents($path))->toBe(<<<'JSON'
{
    "truss_version": "1.17.0",
    "suppressions": [
        {
            "code": "TRUSS-INT-001",
            "table": "logs",
            "column": null,
            "driver": "mysql"
        },
        {
            "code": "TRUSS-INT-002",
            "table": "users",
            "column": "a",
            "driver": "mysql"
        },
        {
            "code": "TRUSS-INT-002",
            "table": "users",
            "column": "b",
            "driver": "mysql"
        },
        {
            "code": "TRUSS-IDX-003",
            "table": "orders",
            "column": null,
            "driver": "pgsql",
            "connection": "reporting"
        }
    ]
}

JSON);
});

it('writes the same bytes for the same entries in any order', function () {
    $a = suppressionPath();
    $b = suppressionPath();
    $one = new Suppression('TRUSS-INT-001', 'logs', null, 'mysql');
    $two = new Suppression('TRUSS-INT-002', 'users', 'a', 'mysql');

    SuppressionFile::write($a, new SuppressionSet($one, $two), '1.17.0');
    SuppressionFile::write($b, new SuppressionSet($two, $one), '1.17.0');

    expect(file_get_contents($a))->toBe(file_get_contents($b));
});

it('reads back what it wrote', function () {
    $path = suppressionPath();
    $set = new SuppressionSet(new Suppression('TRUSS-INT-002', 'users', 'a', 'mysql', 'main'));

    SuppressionFile::write($path, $set, '1.17.0');

    expect(SuppressionFile::read($path)?->entries())->toEqual($set->entries());
});

it('writes through a temporary file, so a reader never sees a partial file', function () {
    $path = suppressionPath();
    file_put_contents($path, '{"suppressions": []}');

    SuppressionFile::write($path, new SuppressionSet(new Suppression('TRUSS-INT-001', 'logs', null)), '1.17.0');

    expect(glob(dirname($path).'/'.basename($path).'.*') ?: [])->toBe([])
        ->and(SuppressionFile::read($path)?->entries())->toHaveCount(1);
});

it('refuses to write to a directory that does not exist', function () {
    SuppressionFile::write('/nonexistent-dir/truss-doctor-ignore.json', new SuppressionSet, '1.17.0');
})->throws(RuntimeException::class);

it('gives the written file the usual permissions, not owner-only', function () {
    $path = suppressionPath();

    SuppressionFile::write($path, new SuppressionSet, '1.17.0');

    expect(fileperms($path) & 0777)->toBe(0666 & ~umask());
});

it('says the list is missing for an empty object, not that the file is not an object', function () {
    $path = suppressionPath();
    file_put_contents($path, '{}');

    expect(fn () => SuppressionFile::read($path))->toThrow(InvalidSuppressionFile::class, 'expected a "suppressions" list');
});
