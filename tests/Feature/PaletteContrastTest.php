<?php

declare(strict_types=1);

/*
 * Text contrast of the shipped palette, computed from the token values in
 * truss.css with no browser. WCAG 1.4.3 asks 4.5:1 for normal text, and every
 * pair here is small text: the toolbar labels, the footer, and the 11px
 * relationship names on the diagram.
 *
 * Light --bp-muted and --bp-edge were #5f7396, which measures 4.24:1 on the page
 * background. Lighthouse on the live demo caught it on the relationship labels;
 * the docs site had already moved the same value to #56698a for the same reason.
 *
 * A custom truss.theme is the application's to keep accessible (see the theming
 * guide). This guards the defaults Truss ships.
 */

/** @return array<string, string> token => hex, for one block of truss.css */
function paletteBlock(string $selectorPattern): array
{
    $css = file_get_contents(dirname(__DIR__, 2).'/resources/css/truss.css');

    preg_match($selectorPattern, $css, $block);
    expect($block)->not->toBeEmpty();

    preg_match_all('/--(bp-[a-z-]+):\s*(#[0-9a-f]{3,6})\s*;/i', $block[1], $pairs, PREG_SET_ORDER);

    return array_column($pairs, 2, 1);
}

function relativeLuminance(string $hex): float
{
    $hex = ltrim($hex, '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
    }

    $channel = function (int $value): float {
        $c = $value / 255;

        return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    };

    [$r, $g, $b] = array_map('hexdec', str_split($hex, 2));

    return 0.2126 * $channel($r) + 0.7152 * $channel($g) + 0.0722 * $channel($b);
}

function contrastRatio(string $a, string $b): float
{
    $la = relativeLuminance($a);
    $lb = relativeLuminance($b);

    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

$themes = [
    'light' => '/:root\s*\{(.*?)\n\}/s',
    'dark (system)' => '/@media \(prefers-color-scheme: dark\)\s*\{\s*:root:not\(\[data-theme="light"\]\)\s*\{(.*?)\n  \}/s',
    'dark (toggle)' => '/:root\[data-theme="dark"\]\s*\{(.*?)\n\}/s',
];

// [text token, background token]
$pairs = [
    ['bp-muted', 'bp-bg'],
    ['bp-muted', 'bp-panel'],
    ['bp-muted', 'bp-field'],
    ['bp-edge', 'bp-edge-bg'],
    ['bp-edge', 'bp-bg'],
];

foreach ($themes as $theme => $pattern) {
    foreach ($pairs as [$text, $background]) {
        it("keeps --{$text} on --{$background} at AA in {$theme}", function () use ($pattern, $text, $background) {
            $palette = paletteBlock($pattern);

            expect($palette)->toHaveKeys([$text, $background]);
            expect(contrastRatio($palette[$text], $palette[$background]))->toBeGreaterThanOrEqual(4.5);
        });
    }
}
