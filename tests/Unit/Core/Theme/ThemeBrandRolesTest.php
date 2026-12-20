<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Theme;

use PHPUnit\Framework\TestCase;
use Whity\Core\Branding\TenantTheme;
use Whity\Core\Theme\ThemeCompiler;
use Whity\Core\Theme\ThemeValidator;

/**
 * Brand roles (30-themes §15): a text link colour apart from the button fill,
 * the main button's hover and press, a highlighter pair, and the outline of
 * floating layers. All optional overrides: a theme without them compiles as
 * before. The brand here is an example; nothing names a client.
 */
final class ThemeBrandRolesTest extends TestCase
{
    private const FILL = '#0c95d4';
    private const LINK = '#096c9a';
    private const HOVER = '#30a5da';
    private const PRESSED = '#55b5e1';
    private const MARKER = '#0ce466';
    private const INK = '#032230';
    private const LINE = '#4b819b';

    /**
     * @param array<string, string> $light
     * @param array<string, string> $dark
     * @return array<string, mixed>
     */
    private static function theme(array $light, array $dark = [], string $elevation = 'outline'): array
    {
        return [
            'schemaVersion' => 1,
            'id' => 'acme.brand',
            'version' => '1.0.0',
            'name' => ['en' => 'Brand'],
            'colour' => [
                'seeds' => ['primary' => self::FILL],
                'exactSeeds' => true,
                'darkPrimary' => 'keep',
                'overrides' => array_filter(['light' => $light, 'dark' => $dark]),
            ],
            'elevation' => ['style' => $elevation],
        ];
    }

    /** @return array<string, string> */
    private static function all(): array
    {
        return [
            'link' => self::LINK,
            'primary-hover' => self::HOVER,
            'primary-pressed' => self::PRESSED,
            'highlighter' => self::MARKER,
            'on-highlighter' => self::INK,
            'float-border' => self::LINE,
        ];
    }

    public function testTheRolesAreOverridableAndValidate(): void
    {
        foreach (array_keys(self::all()) as $role) {
            self::assertContains($role, ThemeCompiler::overridableRoles(), $role);
        }
        self::assertSame([], ThemeValidator::validate(self::theme(self::all())));
    }

    public function testTheyCompileAsGivenWhenTheyRead(): void
    {
        $light = ThemeCompiler::compile(self::theme(self::all()))['light'];

        self::assertSame(self::LINK, $light['link']);
        self::assertSame(self::HOVER, $light['primary-hover']);
        self::assertSame(self::PRESSED, $light['primary-pressed']);
        self::assertSame(self::MARKER, $light['highlighter']);
        self::assertSame(self::INK, $light['on-highlighter']);
        // Outline elevation draws floating layers in the float border.
        self::assertSame('0 0 0 1px ' . self::LINE, $light['shadow-float']);
    }

    public function testAThemeWithoutThemEmitsNone(): void
    {
        $compiled = ThemeCompiler::compile(self::theme([]));
        foreach (['light', 'dark'] as $mode) {
            foreach (array_keys(self::all()) as $role) {
                self::assertArrayNotHasKey($role, $compiled[$mode], "{$mode} {$role}");
            }
        }
        self::assertStringNotContainsString(self::LINE, $compiled['light']['shadow-float']);
    }

    public function testAFaintLinkOrHoverNeverStays(): void
    {
        $compiled = ThemeCompiler::compile(self::theme(['link' => '#bfe6f7', 'primary-hover' => '#123040']));
        $light = $compiled['light'];
        // Dropped back to the primary, or moved until it reads: never left failing.
        if (isset($light['link'])) {
            self::assertGreaterThanOrEqual(4.5, TenantTheme::contrast($light['link'], $light['background'] ?? '#ffffff'));
        }
        if (isset($light['primary-hover'])) {
            self::assertGreaterThanOrEqual(4.5, TenantTheme::contrast($light['primary-hover'], $light['primary-foreground']));
        }
        $roles = array_column(array_filter($compiled['adjustments'], static fn (array $a): bool => $a['mode'] === 'light'), 'role');
        self::assertContains('link', $roles);
        self::assertContains('primary-hover', $roles);
    }

    public function testLightOnlyRolesDoNotLeakIntoDarkUnchecked(): void
    {
        $dark = ThemeCompiler::compile(self::theme(self::all()))['dark'];

        // A light-only link, hover and press fall back to dark's primary.
        self::assertSame($dark['primary'], $dark['link']);
        self::assertSame($dark['primary'], $dark['primary-hover']);
        self::assertSame($dark['primary'], $dark['primary-pressed']);
        // The highlighter carries over as a pair, so it still reads.
        self::assertSame(self::MARKER, $dark['highlighter']);
        self::assertSame(self::INK, $dark['on-highlighter']);
        self::assertStringNotContainsString(self::LINE, $dark['shadow-float']);
    }

    public function testDarkOverridesAreKept(): void
    {
        $dark = ThemeCompiler::compile(self::theme(self::all(), ['link' => '#0d9fe3', 'float-border' => self::LINE]))['dark'];

        self::assertSame('#0d9fe3', $dark['link']);
        self::assertSame('0 0 0 1px ' . self::LINE, $dark['shadow-float']);
    }
}
