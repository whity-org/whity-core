<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * Screens a plugin adds to a platform's console (SDK 1.198, WHIT-1519, design
 * section 45 §4.5): each is one of its own screens
 * ({@see PluginFrontendInterface}), opened as a tab of the console instead of,
 * or as well as, from the sidebar.
 *
 * ```php
 * public function getPlatformScreens(): array
 * {
 *     return ['delivery-zones'];   // ids of your screens
 * }
 * ```
 *
 * A tab shows to people who hold the screen's own permission, in a workspace
 * that owns a platform and has your plugin on. An id that is none of your
 * screens is dropped with a logged reason.
 */
interface PlatformScreensInterface
{
    /** @return list<string> */
    public function getPlatformScreens(): array;
}
