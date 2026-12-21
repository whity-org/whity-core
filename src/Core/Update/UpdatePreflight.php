<?php

declare(strict_types=1);

namespace Whity\Core\Update;

use Composer\Semver\Comparator;
use Composer\Semver\Semver;

/**
 * What an update to a given core version would do, worked out BEFORE it is
 * applied (WHIT-587).
 *
 * The check that would have saved a real deployment its afternoon:
 *
 *     This update will quarantine 1 plugin:
 *       Elmak: requires core '^0.1', but 0.2.0 would be provided
 *
 * That was discovered only by running `migrate run` after updating. Everything
 * needed to say it in advance is already on the host: each installed plugin's
 * declared core constraint and inter-plugin dependencies, and the target
 * version. This class evaluates the same gates the plugin loader runs at boot,
 * against the TARGET core version instead of the running one.
 *
 * What it deliberately does NOT claim: the target release's plugin SDK
 * version. That number lives in the release's source and is not known until
 * it is installed, so the SDK gate cannot be forecast here; the result says so
 * ({@see self::SDK_CHECKED}) rather than implying the plugins are safe on that
 * axis too.
 *
 * Pure: no I/O. The caller supplies the requirements (from the plugin loader)
 * and the target.
 */
final class UpdatePreflight
{
    /** The target release's plugin SDK version is not known in advance. */
    public const SDK_CHECKED = false;

    public const VERDICT_QUARANTINED = 'quarantined';
    public const VERDICT_UNAFFECTED = 'unaffected';

    /** The target core version is outside the plugin's declared constraint. */
    public const CAUSE_CORE_CONSTRAINT = 'core_constraint';

    /** The declared core constraint cannot be parsed; the loader refuses it too. */
    public const CAUSE_UNPARSEABLE = 'unparseable';

    /** A plugin this one depends on would be quarantined. */
    public const CAUSE_DEPENDENCY = 'dependency';

    /**
     * Forecast every plugin against $targetVersion.
     *
     * A plugin is quarantined by the target when its declared core constraint
     * refuses that version (or cannot be parsed, which the loader also
     * refuses), or when a plugin it depends on would be quarantined — the
     * loader's dependency gate cascades, so the forecast does too. Plugin
     * versions do not change with a core update, so the dependency VERSION
     * ranges are not re-evaluated: a range that fails today already keeps the
     * plugin from loading, which `currently_loaded` reports.
     *
     * @param list<array{name: string, version: string, core_constraint: string, dependencies: array<string, string>, currently_loaded: bool}> $plugins
     * `reason` is the English sentence the loader would log; `cause` and
     * `depends_on` carry the same thing as data, for a screen that words it
     * in the reader's language.
     *
     * @return list<array{name: string, version: string, core_constraint: string, currently_loaded: bool, verdict: string, cause: ?string, depends_on: ?string, reason: ?string}>
     */
    public static function forecastPlugins(array $plugins, string $targetVersion): array
    {
        /** @var array<string, array{cause: string, depends_on: ?string, reason: string}> $quarantinedBy */
        $quarantinedBy = [];

        foreach ($plugins as $plugin) {
            $constraint = $plugin['core_constraint'];
            if ($constraint === '') {
                continue;
            }

            try {
                if (!Semver::satisfies($targetVersion, $constraint)) {
                    $quarantinedBy[$plugin['name']] = [
                        'cause' => self::CAUSE_CORE_CONSTRAINT,
                        'depends_on' => null,
                        'reason' => "requires core '{$constraint}', but {$targetVersion} would be provided",
                    ];
                }
            } catch (\UnexpectedValueException) {
                $quarantinedBy[$plugin['name']] = [
                    'cause' => self::CAUSE_UNPARSEABLE,
                    'depends_on' => null,
                    'reason' => "declares an unparseable core constraint '{$constraint}'",
                ];
            }
        }

        // Cascade to dependents, to a fixpoint, as the loader does.
        do {
            $changed = false;
            foreach ($plugins as $plugin) {
                if (isset($quarantinedBy[$plugin['name']])) {
                    continue;
                }
                foreach (array_keys($plugin['dependencies']) as $dependency) {
                    if (isset($quarantinedBy[$dependency])) {
                        $quarantinedBy[$plugin['name']] = [
                            'cause' => self::CAUSE_DEPENDENCY,
                            'depends_on' => (string) $dependency,
                            'reason' => "depends on plugin '{$dependency}', which would be quarantined",
                        ];
                        $changed = true;
                        break;
                    }
                }
            }
        } while ($changed);

        $forecast = [];
        foreach ($plugins as $plugin) {
            $why = $quarantinedBy[$plugin['name']] ?? null;
            $forecast[] = [
                'name' => $plugin['name'],
                'version' => $plugin['version'],
                'core_constraint' => $plugin['core_constraint'],
                'currently_loaded' => $plugin['currently_loaded'],
                'verdict' => $why === null ? self::VERDICT_UNAFFECTED : self::VERDICT_QUARANTINED,
                'cause' => $why['cause'] ?? null,
                'depends_on' => $why['depends_on'] ?? null,
                'reason' => $why['reason'] ?? null,
            ];
        }

        return $forecast;
    }

    /**
     * How many plugins that load TODAY the target would quarantine — the
     * number an operator needs before deciding. A plugin that already does
     * not load is not "broken by the update".
     *
     * @param list<array{currently_loaded: bool, verdict: string}> $forecast
     */
    public static function newlyQuarantined(array $forecast): int
    {
        $count = 0;
        foreach ($forecast as $plugin) {
            if ($plugin['currently_loaded'] && $plugin['verdict'] === self::VERDICT_QUARANTINED) {
                $count++;
            }
        }

        return $count;
    }

    /** Whether $version is a plain MAJOR.MINOR.PATCH (an optional leading v is accepted). */
    public static function isVersion(string $version): bool
    {
        return preg_match('/^v?\d+\.\d+\.\d+$/', $version) === 1;
    }

    /** `v0.3.0` → `0.3.0`. */
    public static function normalise(string $version): string
    {
        return ltrim($version, 'v');
    }

    /** Whether moving from $current to $target is forward (an update, not a downgrade or a no-op). */
    public static function isUpgrade(string $current, string $target): bool
    {
        return Comparator::greaterThan(self::normalise($target), self::normalise($current));
    }
}
