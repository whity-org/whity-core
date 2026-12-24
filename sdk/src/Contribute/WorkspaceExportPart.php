<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Workspace\ExportWriter;

/**
 * Adds the plugin's data to "Download everything" (SDK 1.244, WHIT-1367,
 * design section 36 MW.5). Implement it on the plugin class.
 *
 * ```php
 * public function exportWorkspace(int $tenantId, ExportWriter $export): void
 * {
 *     $export->records('orders', $this->orders->each($tenantId));
 *     $export->leftOut('Card numbers, which we never store', 'أرقام البطاقات، فنحن لا نحفظها');
 * }
 * ```
 *
 * Called in the background, with the workspace in scope, for every workspace
 * the plugin is on in or was. Write what the workspace made and nothing else:
 *
 * - **Only this workspace's rows.** Name the workspace in every query.
 * - **No secrets:** no password, key, token or their hash, and no encrypted value.
 * - **Nothing an owner can't read in Whity today.** Leave it out and say so with `leftOut()`.
 *
 * A throw doesn't stop the export. What the plugin wrote until then is
 * removed, and the README and the page name the plugin as missing, as they do
 * for a plugin that has data and no export part.
 */
interface WorkspaceExportPart
{
    public function exportWorkspace(int $tenantId, ExportWriter $export): void;
}
