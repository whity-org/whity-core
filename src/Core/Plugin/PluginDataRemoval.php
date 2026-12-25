<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

/**
 * Which uninstalled plugin's data is being removed for good right now
 * (WHIT-2087). A plugin reads it as `$ctx->removingData()`.
 *
 * Only {@see \Whity\Core\Queue\Jobs\PurgeRemovedPluginsJob} calls
 * {@see during()}, once the 30 days are over. Every other way down() runs is a
 * rollback, and leaves this unset.
 */
final class PluginDataRemoval
{
    private static ?string $plugin = null;

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function during(string $pluginName, callable $work): mixed
    {
        self::$plugin = $pluginName;
        try {
            return $work();
        } finally {
            self::$plugin = null;
        }
    }

    public static function isFor(string $pluginName): bool
    {
        return self::$plugin === $pluginName;
    }
}
