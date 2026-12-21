<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * The guided way to fill a form (WHIT-1688, beta): one question per screen with
 * large choices, offered beside the normal form when a workspace turns on
 * `forms.guided_mode`, or when a form asks for it itself (WHIT-1707): `off`,
 * `offered`, or `test`, which gives a share of people the guided way first and
 * measures both ({@see GuidedRuns}). Off by default.
 *
 * The fill pages read the answer from the form's render (`guided_mode`), so it is
 * the same for a member, a signed-in filler and a stranger on the public link.
 * Nothing about the form, its answers or its checks changes: it only adds an offer.
 *
 * A form's author may put an icon on a choice. Only the names in {@see ICONS} are
 * kept, so a stored name always draws, on the web and on the phone.
 */
final class GuidedMode
{
    /** Icons an option may carry; the web's OPTION_ICONS lists the same names. */
    public const ICONS = [
        'check', 'close', 'minus', 'ban', 'help', 'star', 'flag', 'user',
        'users', 'calendar', 'clock', 'money', 'document', 'mail', 'phone', 'world',
    ];

    public const OFF = 'off';
    public const OFFERED = 'offered';
    public const TEST = 'test';

    /** What a form may choose for itself; null follows the workspace. */
    public const MODES = [self::OFF, self::OFFERED, self::TEST];

    private function __construct()
    {
    }

    /** Whether this workspace offers the guided way. False without settings to ask. */
    public static function on(?SettingsService $settings, int $tenantId): bool
    {
        if ($settings === null) {
            return false;
        }

        $value = $settings->effective($tenantId)[SettingsRegistry::FORMS_GUIDED_MODE] ?? null;

        return $value === 'true';
    }

    /**
     * How this form treats the guided way: its own choice, or its workspace's.
     *
     * @param array<string, mixed> $form A normalized `forms` row.
     */
    public static function modeFor(?SettingsService $settings, array $form): string
    {
        $own = $form['guided_fill'] ?? null;
        if (in_array($own, self::MODES, true)) {
            return $own;
        }

        return self::on($settings, (int) ($form['tenant_id'] ?? 0)) ? self::OFFERED : self::OFF;
    }

    /**
     * What a fill page is told. `guided_mode` alone is what an older page reads, and
     * in a test it still offers the switch.
     *
     * @param array<string, mixed> $form
     * @return array{guided_mode: bool, guided_test: bool}
     */
    public static function forPage(?SettingsService $settings, array $form): array
    {
        $mode = self::modeFor($settings, $form);

        return ['guided_mode' => $mode !== self::OFF, 'guided_test' => $mode === self::TEST];
    }

    public static function isIcon(mixed $name): bool
    {
        return is_string($name) && in_array($name, self::ICONS, true);
    }
}
