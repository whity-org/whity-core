<?php

declare(strict_types=1);

namespace Whity\Core\Branding;

use Whity\Core\Settings\SettingsRegistry as Keys;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Skin\SkinLibrary;

/**
 * Where the menu stands: at the side, or across the top (SK.4, WHIT-2332).
 *
 * The installation's choice counts for everybody, and without one its skin's
 * `shell.layout` does. A workspace's own choice counts only while whoever runs
 * the installation lets workspaces choose (`branding.workspace_menu`). It is
 * read, never removed, so turning the switch off and on again brings it back.
 */
final class MenuStyle
{
    public const SIDE = 'sidebar';
    public const TOP = 'topbar';
    /** The styles that are built. A new one is added here, in the settings card and in the shell. */
    public const STYLES = [self::SIDE, self::TOP];

    /** @param array<string, mixed>|null $skin The skin in use; its shell is always the installation's. */
    public static function inUse(SettingsService $settings, int $tenantId, ?array $skin): string
    {
        $choice = self::choice($settings, $tenantId);
        if ($choice['allowed'] && $choice['current'] !== '') {
            return $choice['current'];
        }

        return $choice['installation'] !== '' ? $choice['installation'] : self::ofSkin($skin);
    }

    /**
     * What was chosen where. `current` is this level's own choice and
     * `installation` the installation's; '' is none.
     *
     * @return array{allowed: bool, current: string, installation: string}
     */
    public static function choice(SettingsService $settings, int $tenantId): array
    {
        $global = $settings->getGlobal();
        $installation = self::known($global[Keys::BRANDING_MENU_STYLE] ?? '');
        $own = $tenantId === SettingsService::SYSTEM_TENANT_ID
            ? $installation
            : (in_array(Keys::BRANDING_MENU_STYLE, $settings->overriddenKeys($tenantId), true)
                ? self::known($settings->effective($tenantId)[Keys::BRANDING_MENU_STYLE] ?? '')
                : '');

        return [
            'allowed' => ($global[Keys::BRANDING_WORKSPACE_MENU] ?? 'false') === 'true',
            'current' => $own,
            'installation' => $installation,
        ];
    }

    /** What a workspace with no choice of its own gets. */
    public static function everywhere(SettingsService $settings, SkinLibrary $skins): string
    {
        $global = $settings->getGlobal();
        $installation = self::known($global[Keys::BRANDING_MENU_STYLE] ?? '');
        $skin = trim($global[Keys::BRANDING_SKIN] ?? '');

        return $installation !== '' ? $installation : self::ofSkin($skin === '' ? null : $skins->find($skin));
    }

    /** @param array<string, mixed>|null $skin */
    private static function ofSkin(?array $skin): string
    {
        $shell = is_array($skin['shell'] ?? null) ? $skin['shell'] : [];

        // `rail` is drawn as the side menu for now.
        return ($shell['layout'] ?? null) === self::TOP ? self::TOP : self::SIDE;
    }

    private static function known(string $value): string
    {
        return in_array($value, self::STYLES, true) ? $value : '';
    }
}
