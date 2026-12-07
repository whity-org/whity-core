<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Loyalty\WalletPassIssuer;

/**
 * A plugin that puts loyalty cards in a phone's wallet (SDK 1.201, design section
 * 45 §11, register MK.29).
 *
 * Core offers a workspace's customers the wallets {@see WalletPassIssuer::wallets()}
 * says it has set up, and tells the issuer what a customer has whenever it
 * changes. Core calls it in the web app and in background workers, so build it
 * from {@see \Whity\app()} services only, and read nothing while loading.
 *
 * - **No issuer**, or none that has a wallet set up for the workspace: customers
 *   see no button, and the loyalty programme works as before.
 * - **More than one:** each wallet has one issuer. When two have the same wallet
 *   set up for a workspace, the one offered first makes the cards.
 * - **A key another plugin's issuer already has** is refused and logged, and so is
 *   one without a name in English and Arabic. The plugin still loads.
 * - **The plugin is off** for a workspace: core calls nothing for it.
 */
interface PluginWalletPassIssuersInterface
{
    /** @return list<WalletPassIssuer> */
    public function getWalletPassIssuers(): array;
}
