<?php

declare(strict_types=1);

namespace Whity\Core\Skin;

use Whity\Core\Branding\Branding;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\TenantTheme;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Theme\ThemeCompiler;
use Whity\Sdk\Skin\WorkspaceSkin;

/** The host side of {@see WorkspaceSkin} (SDK 1.238): the look of the workspace in the request's context, with every colour filled in. */
final class HostWorkspaceSkin implements WorkspaceSkin
{
    public function __construct(private readonly BrandingService $branding)
    {
    }

    public function colour(string $role, string $mode = 'light'): string
    {
        $colours = $this->current()['colours'];

        return $colours[$mode][$role] ?? throw new \InvalidArgumentException(
            "There is no colour \"{$role}\" in {$mode} mode. Colours: " . implode(', ', array_keys($colours[$mode] ?? $colours['light'])) . '.'
        );
    }

    public function labelOn(string $hex): string
    {
        return TenantTheme::contrast('#ffffff', $hex) >= TenantTheme::contrast('#171717', $hex) ? '#ffffff' : '#171717';
    }

    public function word(string $key, string $language): ?string
    {
        $words = $this->branding()->skin['words']['strings'][$key] ?? null;

        return is_array($words) ? ($words[$language] ?? $words['en'] ?? null) : null;
    }

    public function current(): array
    {
        $branding = $this->branding();
        $skin = $branding->skin;
        $theme = $branding->theme ?? [];
        // A workspace with only a main colour has no theme of its own.
        if ($theme === [] && $branding->mainColor !== null) {
            $theme = ThemeCompiler::compile([], $branding->mainColor);
        }
        $colours = [];
        $charts = [];
        foreach (['light', 'dark'] as $mode) {
            $own = array_filter($theme[$mode] ?? [], static fn (mixed $v): bool => is_string($v) && preg_match('/^#[0-9a-f]{6}$/', $v) === 1);
            $colours[$mode] = ThemeCompiler::complete($mode, $own);
            $charts[$mode] = array_map(static fn (int $i): string => $colours[$mode]["chart-{$i}"], [1, 2, 3, 4, 5]);
        }

        return [
            'id' => (string) ($theme['id'] ?? 'whity.default'),
            'version' => (string) ($theme['version'] ?? '1.0.0'),
            'colours' => $colours,
            'vars' => $theme['vars'] ?? [],
            'charts' => $charts,
            'attributes' => $skin['attributes'] ?? [],
            'brand' => [
                'name' => $branding->siteName,
                'colour' => $colours['light']['brand'],
                'logoUrl' => $branding->logoWideUrl,
                'markUrl' => $branding->logoSquareUrl,
                'names' => $branding->skinNames() ?? ['en' => $branding->siteName],
                'logo' => $skin['brand']['logo'] ?? self::picture($branding->logoWideUrl, $branding->logoWideDarkUrl),
                'mark' => $skin['brand']['mark'] ?? self::picture($branding->logoSquareUrl, $branding->logoSquareDarkUrl),
            ],
        ];
    }

    /** @return array{light: string, dark: ?string}|null */
    private static function picture(?string $light, ?string $dark): ?array
    {
        return $light === null ? null : ['light' => $light, 'dark' => $dark];
    }

    private function branding(): Branding
    {
        $workspace = TenantContext::getTenantId();

        return $this->branding->effective($workspace !== null && $workspace > 0 ? $workspace : 0);
    }
}
