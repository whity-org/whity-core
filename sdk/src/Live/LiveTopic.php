<?php

declare(strict_types=1);

namespace Whity\Sdk\Live;

/**
 * The shape of a live-updates topic and scope (SDK 1.223, #2862), shared by
 * the host, the block validator and {@see LiveUpdates}.
 */
final class LiveTopic
{
    /** A topic as a plugin declares and publishes it: `results`. */
    public const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,47}$/';

    /**
     * A block's `liveTopic` as the host serves it, qualified with the plugin's
     * namespace ({@see \Whity\Sdk\PluginNamespace}): `exam_board:results`.
     */
    public const QUALIFIED_PATTERN = '/^[a-z][a-z0-9_]*:[a-z][a-z0-9_]{0,47}$/';

    /** A scope: an id, never words. */
    public const SCOPE_PATTERN = '/^[A-Za-z0-9_.:\-]{1,64}$/';

    /** The fewest seconds a block may poll at when the line is not open. */
    public const MIN_REFRESH_SECONDS = 60;

    /** The most seconds `refreshSeconds` may say (one day). */
    public const MAX_REFRESH_SECONDS = 86400;

    private function __construct()
    {
    }

    public static function isName(string $topic): bool
    {
        return preg_match(self::NAME_PATTERN, $topic) === 1;
    }

    public static function isQualified(string $topic): bool
    {
        return preg_match(self::QUALIFIED_PATTERN, $topic) === 1;
    }

    public static function isScope(string $scope): bool
    {
        return preg_match(self::SCOPE_PATTERN, $scope) === 1;
    }
}
