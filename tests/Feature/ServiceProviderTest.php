<?php

declare(strict_types=1);

use AlbertoArena\Truss\TrussServiceProvider;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

it('boots and registers the Truss service provider', function () {
    expect(app()->getProvider(TrussServiceProvider::class))
        ->toBeInstanceOf(TrussServiceProvider::class);
});

/*
 * From the field study (docs/adr/0002-defer-gate-registration.md): Truss could
 * not boot in October CMS, which ships its own auth and does not bind Laravel's
 * Gate contract. Every artisan command died, including truss:doctor, which is
 * documented as safe for CI and never consults the gate.
 *
 * Testbench always binds the contract, which is exactly why the whole suite
 * passed while this was broken in the wild. The binding is removed here on
 * purpose.
 */
it('boots when the host application does not bind the Gate contract', function () {
    $app = app();

    unset($app[GateContract::class]);
    Gate::clearResolvedInstances();

    try {
        (new TrussServiceProvider($app))->boot();
    } catch (Throwable $e) {
        $this->fail('Truss must boot without the Gate contract: '.$e->getMessage());
    }

    expect(app()->bound(GateContract::class))->toBeFalse();
});

/*
 * Issue #45: the provider used spatie/laravel-package-tools for three calls
 * (merge a config file, load views, register commands). Laravel does all three
 * itself, so the dependency bought nothing an installer could see except one
 * more package in vendor/ and one more release to wait for on a Laravel major.
 */
it('is a plain Laravel service provider, with no scaffolding dependency', function () {
    expect(get_parent_class(TrussServiceProvider::class))->toBe(ServiceProvider::class);

    $composer = json_decode(file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);

    expect($composer['require'])->not->toHaveKey('spatie/laravel-package-tools');
});

// The publish tags are documented (README, the docs site), so they are a
// public contract that has to survive the provider changing underneath them.
it('publishes the config under the truss-config tag', function () {
    $paths = ServiceProvider::pathsToPublish(TrussServiceProvider::class, 'truss-config');

    expect($paths)->toHaveCount(1)
        ->and(realpath(array_key_first($paths)))->toBe(realpath(dirname(__DIR__, 2).'/config/truss.php'))
        ->and(array_values($paths)[0])->toBe(config_path('truss.php'));
});

it('publishes the views under the truss-views tag', function () {
    $paths = ServiceProvider::pathsToPublish(TrussServiceProvider::class, 'truss-views');

    expect($paths)->toHaveCount(1)
        ->and(realpath(array_key_first($paths)))->toBe(realpath(dirname(__DIR__, 2).'/resources/views'))
        ->and(array_values($paths)[0])->toBe(resource_path('views/vendor/truss'));
});

it('registers the views under the truss namespace', function () {
    expect(view()->exists('truss::index'))->toBeTrue();
});

it('registers every artisan command', function () {
    $commands = array_keys(Artisan::all());

    expect($commands)->toContain(
        'truss:rebuild', 'truss:show', 'truss:open', 'truss:diff', 'truss:doctor', 'truss:export',
    );
});
