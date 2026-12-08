<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use PDO;
use Whity\Core\PluginLoader;
use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * Shared monotonic plugin-topology epoch for multi-worker FrankenPHP fleets (#2519).
 *
 * Every RBAC-authorized plugin lifecycle mutation (enable, disable, re-enable,
 * upload, uninstall, reinstall, reload) bumps `plugins.topology_epoch` in
 * `app_settings`. Persistent workers compare their local epoch against the
 * shared epoch at request start and call {@see PluginLoader::reload()} whenever
 * behind — converging routes, hooks, capabilities, and lifecycle states across
 * all workers without enabling unauthenticated disk hot-reload (WC-160).
 */
final class PluginTopologyEpoch
{
    public const SETTING_KEY = 'plugins.topology_epoch';

    private readonly GlobalSettingsRepository $globals;

    public function __construct(PDO|GlobalSettingsRepository $storage)
    {
        $this->globals = $storage instanceof GlobalSettingsRepository
            ? $storage
            : new GlobalSettingsRepository($storage);
    }

    /**
     * Read the current shared plugin topology epoch (0 when unset or unreadable).
     */
    public function current(): int
    {
        try {
            $raw = $this->globals->get(self::SETTING_KEY);
            if ($raw === null || !is_numeric($raw)) {
                return 0;
            }

            return max(0, (int) $raw);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Atomically advance the shared plugin topology epoch and return the new value.
     */
    public function bump(): int
    {
        try {
            return $this->globals->increment(self::SETTING_KEY);
        } catch (\Throwable $e) {
            error_log('[PluginTopologyEpoch] failed to bump epoch: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Reload the local worker's plugin loader if another worker bumped the epoch.
     *
     * @param PluginLoader $loader      This worker's plugin loader.
     * @param int          $localEpoch  This worker's last-observed epoch (updated in place).
     * @return bool True when the worker was behind and triggered a reload check.
     */
    public function syncIfStale(PluginLoader $loader, int &$localEpoch): bool
    {
        $remoteEpoch = $this->current();
        if ($remoteEpoch <= $localEpoch) {
            return false;
        }

        $loader->reload();
        $localEpoch = $remoteEpoch;

        return true;
    }
}
