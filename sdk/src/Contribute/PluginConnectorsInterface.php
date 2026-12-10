<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Connectors\Connector;

/**
 * A plugin that connects workspaces to outside products: a CRM, an ERP, an
 * accounting package (SDK 1.214, design section 46 §6.1, WHIT-1583).
 *
 * Nothing syncs until someone with `connections:manage` signs in under
 * Settings › Connections and accepts the first-sync preview. A key another
 * connector already has is refused. A plugin off in a workspace offers its
 * connectors nothing there, and their connections stop.
 */
interface PluginConnectorsInterface
{
    /** @return list<Connector> */
    public function getConnectors(): array;
}
