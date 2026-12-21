<?php

declare(strict_types=1);

namespace Whity\Core\DesktopPlugins;

use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Where each desktop module starts on people's computers in one workspace
 * (WHIT-1699): Off, Ask first or Allowed for the work a module does on its own,
 * its scheduled jobs and its reactions to events.
 *
 * A starting point, not a permission: Whity Desktop uses it only while the
 * person on that computer has not chosen, and what the module may do is still
 * the device's role. A module without one starts at the app's own default.
 *
 * Kept in the workspace's settings (`desktop.module_defaults`). Reading drops
 * anything that is not a known start, so a value written by a newer version
 * reads as not set.
 */
final class DesktopModuleDefaults
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    /** @return array<string, string> plugin name => off, ask_first or allowed */
    public function of(int $tenantId): array
    {
        $stored = json_decode($this->settings->effective($tenantId)[SettingsRegistry::DESKTOP_MODULE_DEFAULTS] ?? '{}', true);
        $starts = [];
        foreach (is_array($stored) ? $stored : [] as $name => $start) {
            if (is_string($start) && in_array($start, SettingsRegistry::DESKTOP_MODULE_STARTS, true)) {
                $starts[(string) $name] = $start;
            }
        }

        return $starts;
    }

    /**
     * Change some modules; null puts one back on the app's own default. The
     * modules not named keep what they have.
     *
     * @param array<string, string|null> $changes
     */
    public function change(int $tenantId, array $changes): void
    {
        $starts = $this->of($tenantId);
        foreach ($changes as $name => $start) {
            if ($start === null) {
                unset($starts[$name]);
            } else {
                $starts[$name] = $start;
            }
        }
        ksort($starts);
        $this->settings->setTenant(
            $tenantId,
            SettingsRegistry::DESKTOP_MODULE_DEFAULTS,
            $starts === [] ? null : json_encode((object) $starts, JSON_THROW_ON_ERROR)
        );
    }
}
