<?php

declare(strict_types=1);

namespace Whity\Core\Update;

use Composer\Semver\Semver;

/**
 * Spot a caret constraint on a zero-major version before it breaks (WHIT-587).
 *
 * On a pre-1.0 version a caret pins the MINOR: `^0.2` means `>=0.2.0 <0.3.0`,
 * not "0.2 or anything newer". Plugin authors write it believing it is
 * permissive, and find out on the next minor release, when the host
 * quarantines the plugin:
 *
 *     Plugin Elmak quarantined: requires core '^0.1', but the host provides 0.2.0
 *
 * That message is good, but it arrives after the update. The host can see it
 * coming: the plugin loads today, and the very next minor release will refuse
 * it. {@see self::warning()} says so while the plugin still works, so the
 * author can fix the constraint before a release breaks their users.
 *
 * Pure: no I/O, no logging. The plugin loader decides where the words go.
 */
final class ZeroMajorCaret
{
    /** A caret on a zero-major version: `^0.2`, `^0.2.1`, `^ v0.3`. */
    private const PATTERN = '/\^\s*v?(0\.\d+)/';

    /**
     * The warning for a constraint that loads on $hostVersion but will refuse
     * the next minor release, or null when there is nothing to warn about.
     *
     * Null when the constraint has no zero-major caret, when it does not
     * accept the host today (the load gate quarantines it, which says more),
     * when the next minor is accepted anyway (`^0.2 || ^0.3`), or when either
     * side cannot be parsed (the load gate reports an unparseable constraint
     * on its own).
     *
     * @param string $constraint  The plugin's declared constraint.
     * @param string $hostVersion The version the host provides (core or SDK).
     * @param string $what        What the constraint is against, for the message: "core" or "plugin SDK".
     */
    public static function warning(string $constraint, string $hostVersion, string $what): ?string
    {
        if (preg_match(self::PATTERN, $constraint, $caret) !== 1) {
            return null;
        }

        $nextMinor = self::nextMinor($hostVersion);
        if ($nextMinor === null) {
            return null;
        }

        try {
            if (!Semver::satisfies($hostVersion, $constraint)) {
                return null;
            }
            if (Semver::satisfies($nextMinor, $constraint)) {
                return null;
            }
        } catch (\UnexpectedValueException) {
            return null;
        }

        return sprintf(
            "requires %s '%s', and on a version below 1.0 a caret pins the minor ('^%s' means >=%s.0 <%s), "
            . 'so it will refuse %s, the next minor release. It loads on %s today; '
            . "if it is meant to keep working, widen the constraint (for example '>=%s <1.0').",
            $what,
            $constraint,
            $caret[1],
            $caret[1],
            self::bumpMinor($caret[1]),
            $nextMinor,
            $hostVersion,
            $caret[1]
        );
    }

    /** `0.2.31` → `0.3.0`; null when the version is not MAJOR.MINOR[.PATCH]. */
    private static function nextMinor(string $version): ?string
    {
        if (preg_match('/^v?(\d+)\.(\d+)(?:\.\d+)?(?:[-+].*)?$/', trim($version), $m) !== 1) {
            return null;
        }

        return $m[1] . '.' . ((int) $m[2] + 1) . '.0';
    }

    /** `0.2` → `0.3.0`. */
    private static function bumpMinor(string $majorMinor): string
    {
        [$major, $minor] = explode('.', $majorMinor);

        return $major . '.' . ((int) $minor + 1) . '.0';
    }
}
