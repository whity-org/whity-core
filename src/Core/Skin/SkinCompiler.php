<?php

declare(strict_types=1);

namespace Whity\Core\Skin;

use Whity\Core\Branding\TenantTheme;
use Whity\Core\Theme\ThemeCompiler;
use Whity\Sdk\Skin\SkinValidator;

/**
 * A checked skin to what the app reads (WHIT-1722, docs/design/50-skins.md).
 * The theme half is {@see ThemeCompiler}, unchanged. The TypeScript side is
 * packages/plugin-sdk/src/skin/compile.ts; tests/fixtures/skin holds the one
 * answer both must give.
 */
final class SkinCompiler
{
    /** The variants of each family; the first is Whity's own. */
    private const COMPONENTS = ['button' => 'filled', 'card' => 'bordered', 'table' => 'lines', 'field' => 'boxed', 'navigation' => 'tint',
        'stat' => 'boxed', 'step' => 'dots', 'tab' => 'line', 'badge' => 'tint', 'avatar' => 'round', 'header' => 'line', 'featured' => 'brand', 'action' => 'plain'];

    /** How icons are drawn (SDK 1.257); the first is Whity's own. */
    private const ICONS = ['weight' => 'standard', 'ends' => 'round', 'fill' => 'outline', 'container' => 'none', 'open' => 'plain'];

    /**
     * @param array<string, mixed> $skin A skin that passed SkinValidator.
     * @param \Closure(string): string $url A path in the skin to an address.
     * @param array<string, mixed>|null $base The skin named by `extends`.
     * @param array<string, mixed> $overrides Colour roles the workspace set by hand (ThemeResolver).
     * @param string $contrast `standard`, or `high` for a person's Higher contrast (TH.12).
     * @return array{payload: array<string, mixed>, theme: array<string, mixed>, adjustments: list<array<string, mixed>>}
     */
    public static function compile(array $skin, \Closure $url, ?array $base = null, array $overrides = [], string $contrast = 'standard'): array
    {
        if ($base !== null) {
            $skin = self::resolve($skin, $base);
        }
        $files = static fn (array $a): array => ['light' => $url($a['light']), 'dark' => isset($a['dark']) ? $url($a['dark']) : null];
        $art = static function (mixed $a) use ($files): ?array {
            if ($a === null) {
                return null;
            }
            $all = is_array($a) ? $a : ['light' => $a];

            // SDK 1.248: a language is there only when it has files of its own.
            return $files($all) + array_map($files, array_intersect_key($all, ['en' => 1, 'ar' => 1]));
        };
        // SDK 1.256: the app's own icon, with its background.
        $icon = isset($skin['brand']['icon'])
            ? array_map(static fn (?string $path): ?string => $path === null ? null : $url($path), [...['app' => null, 'maskable' => null, 'tab' => null], ...$skin['brand']['icon']])
            : null;
        $theme = $skin['theme'] ?? [];
        $brand = isset($skin['brand']['colour']) ? strtolower((string) $skin['brand']['colour']) : null;
        if ($brand !== null && !isset($theme['colour']['seeds']['primary'])) {
            $theme['colour']['seeds']['primary'] = $brand;
        }
        $compiled = ThemeCompiler::compile($theme, null, $overrides, $contrast);
        // White text sits on the ink, so it stays dark.
        $ink = isset($skin['brand']['ink']) ? self::moveAway(strtolower((string) $skin['brand']['ink']), '#ffffff', 7.0) : null;
        if ($ink !== null) {
            $compiled['light']['ink'] = $compiled['dark']['ink'] = $ink;
        }
        if ($brand !== null) {
            // The brand colour is a surface in both modes and is never changed.
            $best = self::labelOn($brand, $ink);
            foreach (['light', 'dark'] as $mode) {
                $asked = strtolower((string) ($theme['colour']['overrides'][$mode]['brand-foreground'] ?? ''));
                $reads = $asked !== '' && TenantTheme::contrast($asked, $brand) >= 4.5;
                if ($asked !== '' && !$reads) {
                    $compiled['adjustments'][] = ['mode' => $mode, 'role' => 'brand-foreground', 'change' => 'override-dropped'];
                }
                $label = $reads ? $asked : $best;
                // For small text on the brand: the nearest shade that reaches 4.5:1.
                $surface = self::moveAway($brand, $label, 4.5);
                $own = array_intersect_key($overrides[$mode] ?? [], ['brand' => 1, 'brand-foreground' => 1]);
                $compiled[$mode] = [...$compiled[$mode], 'brand' => $brand, 'brand-foreground' => $label, 'brand-surface' => $surface, ...$own];
            }
        }

        // Text in the main colour: readable on the page, on cards and on the soft tint.
        foreach (['light', 'dark'] as $mode) {
            if (isset($compiled[$mode]['link'])) {
                continue;
            }
            $all = [...ThemeCompiler::base($mode), ...$compiled[$mode]];
            $link = $all['primary'];
            foreach (['background', 'card', 'primary-tint'] as $ground) {
                $link = self::moveAway($link, $all[$ground], 4.5);
            }
            // Always written: dark would otherwise inherit light's value through `:root`.
            $compiled[$mode]['link'] = $link;
            if ($link !== $all['primary']) {
                $compiled['adjustments'][] = ['mode' => $mode, 'role' => 'link', 'change' => 'darkened'];
            }
        }

        $type = $skin['typography'] ?? [];
        $vars = $compiled['vars'];
        $stack = static function (string $var, array $faces) use (&$vars, $theme): void {
            $pair = self::faces($theme, $var === 'font-heading');
            $own = [];
            foreach (['latin', 'arabic'] as $script) {
                $face = $faces[$script] ?? null;
                $own[] = $face === null ? $pair[$script] : (str_starts_with($face, 'skin:') ? 'skin-' . substr($face, 5) : $face);
            }
            $vars[$var] = implode(', ', array_map(static fn (string $f): string => "var(--font-{$f})", array_unique($own))) . ', ui-sans-serif, system-ui, sans-serif';
        };
        if (isset($type['body'])) {
            $stack('font-sans', $type['body']);
        }
        if (isset($type['body']) || isset($type['heading'])) {
            $stack('font-heading', [...($type['body'] ?? []), ...($type['heading'] ?? [])]);
        }

        if (isset($type['labels'])) {
            $stack('font-label', [...($type['body'] ?? []), ...$type['labels']]);
        }

        // A heading font's own 700 is used without asking, in headings only (docs/design/50-skins.md, question 6).
        // A weight the brand names is used as it is, 600 too; "standard" is Whity's own, lighter on card titles.
        $headingWeight = $type['headingWeight'] ?? (in_array(700, SkinValidator::weights($skin, 'heading'), true) ? 700 : 'standard');

        // Half a marker leaves letters half on the page: they must read on both, or the whole line is marked.
        $light = [...ThemeCompiler::base('light'), ...$compiled['light']];
        $mark = $type['headingMark'] ?? 'none';
        if ($mark === 'marker' && TenantTheme::contrast($light['heading'] ?? $light['foreground'], $light['highlighter'] ?? $light['primary-tint']) < 4.5) {
            $mark = 'block';
        }
        // The words on a featured card's button come with its colour; the button itself must show on the card.
        $components = [...self::COMPONENTS, ...($skin['components'] ?? [])];
        foreach ($components['action'] === 'plain' ? [] : ['light', 'dark'] as $mode) {
            $colours = [...ThemeCompiler::base($mode), ...$compiled[$mode]];
            $ground = match ($components['featured']) {
                'ink' => $colours['ink'] ?? '#171717',
                'tint' => $colours['primary-tint'],
                default => $colours['primary'],
            };
            $button = $components['action'] === 'highlighter' ? ($colours['highlighter'] ?? $colours['primary-tint']) : $colours['primary'];
            if (TenantTheme::contrast($button, $ground) < 3) {
                $components['action'] = 'plain';
                break;
            }
        }
        $icons = [];
        foreach (self::ICONS as $name => $own) {
            $icons["icon-{$name}"] = $skin['icons'][$name] ?? $own;
        }

        $shell = ['layout' => $skin['shell']['layout'] ?? 'sidebar', 'tone' => $skin['shell']['tone'] ?? 'page', 'menus' => $skin['shell']['menus'] ?? []];
        $signIn = $skin['signIn'] ?? [];

        return [
            'payload' => [
                'id' => $skin['id'],
                'version' => $skin['version'],
                'name' => $skin['name'],
                'attributes' => [
                    ...$components,
                    'tone' => $shell['tone'],
                    'heading-case' => $type['headingCase'] ?? 'normal',
                    'heading-scale' => $type['headingScale'] ?? 'standard',
                    'heading-weight' => $headingWeight === 700 ? 'bold' : (string) $headingWeight,
                    'numbers' => $type['numbers'] ?? 'mono',
                    'label-weight' => (string) ($type['labelWeight'] ?? 'standard'),
                    'heading-mark' => $mark,
                    'text-line' => $type['textLine'] ?? 'standard',
                    ...$icons,
                ],
                'fonts' => array_map(static fn (array $font): array => [
                    'variable' => 'font-skin-' . $font['id'],
                    'family' => $font['family'],
                    'faces' => array_map(static fn (array $f): array => ['url' => $url($f['path']), 'weight' => $f['weight'], 'script' => $f['script'] ?? null], $font['files']),
                ], $skin['fonts'] ?? []),
                'brand' => ['name' => $skin['brand']['name'] ?? null, 'logo' => $art($skin['brand']['logo'] ?? null), 'mark' => $art($skin['brand']['mark'] ?? null), 'standalone' => $art($skin['brand']['standalone'] ?? null), 'icon' => $icon, 'loader' => $art($skin['brand']['loader'] ?? null)],
                'shell' => $shell,
                'signIn' => ['layout' => $signIn['layout'] ?? 'split', 'artwork' => $art($signIn['artwork'] ?? null), 'headline' => $signIn['headline'] ?? null, 'message' => $signIn['message'] ?? null],
                'art' => ['empty' => $art($skin['art']['empty'] ?? null), 'error' => $art($skin['art']['error'] ?? null), 'home' => $art($skin['art']['home'] ?? null)],
                'icons' => array_map($url, $skin['icons']['files'] ?? []),
                'words' => ['strings' => $skin['words']['strings'] ?? []],
            ],
            'theme' => ['id' => $skin['id'], 'version' => $skin['version'], 'light' => $compiled['light'], 'dark' => $compiled['dark'], 'vars' => $vars, 'fonts' => $compiled['fonts']],
            'adjustments' => $compiled['adjustments'],
        ];
    }

    /** The label for a ground: the brand's ink where it reads at least as well as white, else black or white. */
    private static function labelOn(string $ground, ?string $ink): string
    {
        $white = TenantTheme::contrast('#ffffff', $ground);
        $black = TenantTheme::contrast('#171717', $ground);
        if ($ink !== null && TenantTheme::contrast($ink, $ground) >= max($white, min(4.5, $black))) {
            return $ink;
        }

        return $white >= $black ? '#ffffff' : '#171717';
    }

    /** A colour's lightness stepped away from another until the pair reaches `$min`, keeping hue and chroma. */
    private static function moveAway(string $hex, string $from, float $min): string
    {
        [$l, $c, $h] = TenantTheme::toOklch($hex);
        $down = TenantTheme::toOklch($from)[0] > 0.6;
        while (TenantTheme::contrast($hex, $from) < $min && ($down ? $l > 0 : $l < 1)) {
            $l = $down ? max(0.0, $l - 0.01) : min(1.0, $l + 0.01);
            $hex = TenantTheme::oklchHex($l, $c, $h);
        }

        return $hex;
    }

    /**
     * One step of inheritance: objects merge key by key, lists, values and
     * whole pictures replace, and the two lists of fonts join.
     *
     * @param array<string, mixed> $skin
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    public static function resolve(array $skin, array $base): array
    {
        $merge = static function (mixed $low, mixed $high) use (&$merge): mixed {
            // A child's logo never shows its base's dark or Arabic one, nor its icon its base's other shapes.
            if (!is_array($low) || !is_array($high) || array_is_list($low) || array_is_list($high) || is_string($high['light'] ?? null) || is_string($high['app'] ?? null)) {
                return $high;
            }
            foreach ($high as $key => $value) {
                $low[$key] = array_key_exists($key, $low) ? $merge($low[$key], $value) : $value;
            }

            return $low;
        };
        $own = array_column($skin['fonts'] ?? [], 'id');
        $fonts = [...array_filter($base['fonts'] ?? [], static fn (array $f): bool => !in_array($f['id'], $own, true)), ...($skin['fonts'] ?? [])];
        unset($base['extends'], $base['description'], $base['author']);
        $out = $merge($base, $skin);
        // Nor does a child with its own logo or mark sign people in under its base's.
        foreach (['logo' => 'standalone', 'mark' => 'icon'] as $set => $drops) {
            if (isset($skin['brand'][$set]) && !isset($skin['brand'][$drops])) {
                unset($out['brand'][$drops]);
            }
        }

        return $fonts === [] ? $out : [...$out, 'fonts' => array_values($fonts)];
    }

    /**
     * @param array<string, mixed> $theme
     * @return array{latin: string, arabic: string}
     */
    private static function faces(array $theme, bool $heading): array
    {
        // The compiler answers for a theme with only its type; Noto is its silent default.
        $vars = ThemeCompiler::compile(['type' => $theme['type'] ?? []])['vars'];
        $stack = $vars[$heading ? 'font-heading' : 'font-sans'] ?? 'var(--font-noto-sans), var(--font-noto-sans-arabic)';
        preg_match_all('/var\(--font-([a-z0-9-]+)\)/', $stack, $m);

        return ['latin' => $m[1][0], 'arabic' => $m[1][1] ?? $m[1][0]];
    }
}
