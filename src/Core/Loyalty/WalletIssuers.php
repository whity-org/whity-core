<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Core\Container\HostWiredService;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Plugin\Workspace\PluginWorkspaceGate;
use Whity\Sdk\Loyalty\WalletPassIssuer;

/**
 * What can put a loyalty card in a phone's wallet (WHIT-1525, register MK.29).
 * Core has none of its own: plugins add theirs through
 * `PluginWalletPassIssuersInterface`.
 */
final class WalletIssuers implements HostWiredService
{
    /** @var array<string, array{issuer: WalletPassIssuer, plugin: string}> */
    private array $all = [];

    private ?PluginWorkspaceGate $workspaceGate = null;

    public function setWorkspaceGate(PluginWorkspaceGate $gate): void
    {
        $this->workspaceGate = $gate;
    }

    /** Offer a plugin's issuer. Null when it was taken, else why not. */
    public function offer(string $plugin, WalletPassIssuer $issuer): ?string
    {
        $key = $issuer->key();
        if (preg_match('/^[a-z][a-z0-9-]{1,39}$/D', $key) !== 1) {
            return "its key '{$key}' is not 2 to 40 lowercase letters, digits and '-', starting with a letter";
        }
        // The same plugin loaded again replaces its own.
        if (isset($this->all[$key]) && $this->all[$key]['plugin'] !== $plugin) {
            return "another wallet card issuer is called '{$key}'";
        }
        $label = $issuer->label();
        if (trim($label['en'] ?? '') === '' || trim($label['ar'] ?? '') === '') {
            return 'it has no name in English and Arabic';
        }
        $this->all[$key] = ['issuer' => $issuer, 'plugin' => $plugin];

        return null;
    }

    /**
     * The ones this workspace has on, set up or not.
     *
     * @return array<string, WalletPassIssuer> by key
     */
    public function on(int $tenantId): array
    {
        $on = [];
        foreach ($this->all as $key => $one) {
            if ($this->workspaceGate?->isPluginOffForWorkspace($one['plugin'], $tenantId) !== true) {
                $on[$key] = $one['issuer'];
            }
        }

        return $on;
    }

    /**
     * Who makes the card for each wallet this workspace has set up. When two can,
     * the first one does.
     *
     * @return array<string, WalletPassIssuer> by wallet, Apple first
     */
    public function forWallets(int $tenantId): array
    {
        $found = [];
        foreach ($this->on($tenantId) as $key => $issuer) {
            try {
                $wallets = $issuer->wallets($tenantId);
            } catch (\Throwable $e) {
                // A plugin that fails takes its own button away, never the page.
                ScrubbedErrorLog::failure("[loyalty] {$key} could not say which wallets it has", $e);
                continue;
            }
            foreach (array_intersect([WalletPassIssuer::APPLE, WalletPassIssuer::GOOGLE], $wallets) as $wallet) {
                $found[$wallet] ??= $issuer;
            }
        }
        ksort($found);

        return $found;
    }
}
