<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;

/*
 * Mermaid is about 1 MB. As a plain <script> in <head> it blocked rendering
 * until it had downloaded and run: Lighthouse on the live demo put first paint
 * at about 6 s on a simulated mobile connection, 5 s of it this one file.
 *
 * `defer` is safe because the only reader is truss.js, a module script, and
 * deferred and module scripts run after parsing in document order. Mermaid's
 * tag comes first, so window.mermaid is set before truss.js evaluates.
 */

beforeEach(function () {
    config()->set('truss.enabled', true);
    Gate::define('viewTruss', fn ($user = null) => true);
});

function scriptTags(string $html): array
{
    preg_match_all('/<script\b[^>]*>/i', $html, $tags);

    return $tags[0];
}

it('defers the self-hosted Mermaid script', function () {
    $html = $this->get('/truss')->assertOk()->getContent();

    $mermaid = collect(scriptTags($html))->first(fn ($tag) => str_contains($tag, 'mermaid.min.js'));

    expect($mermaid)->not->toBeNull()->toMatch('/\sdefer[\s>]/');
});

it('defers Mermaid when it comes from a configured CDN', function () {
    config()->set('truss.diagram.mermaid_url', 'https://cdn.example.test/mermaid.min.js');

    $html = $this->get('/truss')->assertOk()->getContent();

    $mermaid = collect(scriptTags($html))->first(fn ($tag) => str_contains($tag, 'cdn.example.test'));

    expect($mermaid)->not->toBeNull()->toMatch('/\sdefer[\s>]/');
});

it('loads Mermaid before the module that reads it', function () {
    $tags = scriptTags($this->get('/truss')->assertOk()->getContent());

    $mermaid = collect($tags)->search(fn ($tag) => str_contains($tag, 'mermaid.min.js'));
    $app = collect($tags)->search(fn ($tag) => str_contains($tag, 'truss.js') && str_contains($tag, 'type="module"'));

    expect($mermaid)->toBeInt()
        ->and($app)->toBeInt()
        ->and($mermaid)->toBeLessThan($app);
});
