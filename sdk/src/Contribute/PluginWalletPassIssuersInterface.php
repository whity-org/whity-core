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
 * For a workspace that has the plugin off, core calls nothing.
 */
interface PluginWalletPassIssuersInterface
{
    /** @return list<WalletPassIssuer> */
    public function getWalletPassIssuers(): array;
}
