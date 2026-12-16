<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Formatters\ConsoleFormatter;
use AlbertoArena\Truss\Doctor\Formatters\DoctorFormats;
use AlbertoArena\Truss\Doctor\Formatters\GithubFormatter;
use AlbertoArena\Truss\Doctor\Formatters\JsonFormatter;
use AlbertoArena\Truss\Doctor\Formatters\JunitFormatter;
use AlbertoArena\Truss\Doctor\Severity;

/*
 * One list of formats for both doctor commands, so a format cannot land on the
 * artisan command and not on the binary, or the reverse.
 */

it('accepts every supported format and nothing else', function () {
    expect(DoctorFormats::names())->toBe(['console', 'json', 'github', 'junit'])
        ->and(DoctorFormats::isValid('json'))->toBeTrue()
        ->and(DoctorFormats::isValid('nope'))->toBeFalse()
        ->and(DoctorFormats::isValid(''))->toBeFalse();
});

it('builds the formatter for a format', function (string $format, string $class) {
    $formatter = DoctorFormats::make($format, rules: [], failOn: Severity::Error, connection: 'testing');

    expect($formatter)->toBeInstanceOf($class);
})->with([
    ['console', ConsoleFormatter::class],
    ['json', JsonFormatter::class],
    ['github', GithubFormatter::class],
    ['junit', JunitFormatter::class],
]);

it('refuses to build an unknown format', function () {
    DoctorFormats::make('nope', rules: [], failOn: Severity::Error, connection: 'testing');
})->throws(InvalidArgumentException::class);
