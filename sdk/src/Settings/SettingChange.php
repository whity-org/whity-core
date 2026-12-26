<?php

declare(strict_types=1);

namespace Whity\Sdk\Settings;

/**
 * A change someone asked for to one of your plugin's own settings, before it
 * is written (SDK 1.282, WHIT-2114). See
 * {@see \Whity\Sdk\Contribute\PluginSettingsGuardInterface}.
 */
final class SettingChange
{
    public function __construct(
        /**
         * The workspace, or null when the deployment's own value changes: then
         * every workspace without a value of its own follows it. See
         * {@see self::forEveryWorkspace()}.
         */
        public readonly ?int $tenantId,
        /** Your bare key, as you declared it. */
        public readonly string $key,
        /** The value in effect now, defaults included. */
        public readonly ?string $before,
        /** The value asked for, or null when the stored value is cleared ("back to the default"). */
        public readonly ?string $after,
        /** Who asked, or null with no person behind it. */
        public readonly ?int $actorProfileId,
        /**
         * The value in effect once saved. Compare this with $before, not $after:
         * a workspace that clears its value follows the deployment's value, or
         * the default when the deployment has none. You are asked only when the
         * value in effect changes.
         */
        public readonly ?string $afterInEffect = null,
    ) {
    }

    /**
     * True when the deployment's own value changes, so every workspace without
     * a value of its own changes with it. Answer for all of them at once: you
     * may count across them with your own query, but your words must never
     * name a workspace, a person or anything in them.
     */
    public function forEveryWorkspace(): bool
    {
        return $this->tenantId === null;
    }

    /** True when the stored value is cleared, so the value in effect falls back. */
    public function isCleared(): bool
    {
        return $this->after === null;
    }
}
