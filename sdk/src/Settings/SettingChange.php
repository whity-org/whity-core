<?php

declare(strict_types=1);

namespace Whity\Sdk\Settings;

/**
 * A change someone asked for to one of your plugin's own settings, before it
 * is written (SDK 1.289, WHIT-2114). See
 * {@see \Whity\Sdk\Contribute\PluginSettingsGuardInterface}.
 */
final class SettingChange
{
    public function __construct(
        /** The workspace, or null when the deployment's own value changes (every workspace without its own follows it). */
        public readonly ?int $tenantId,
        /** Your bare key, as you declared it. */
        public readonly string $key,
        /** The value the workspace has now, defaults included. */
        public readonly ?string $before,
        /** The value asked for, or null when it goes back to its default. */
        public readonly ?string $after,
        /** Who asked, or null with no person behind it. */
        public readonly ?int $actorProfileId,
    ) {
    }
}
