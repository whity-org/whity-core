<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Db\DbBool;
use Whity\Core\Plugin\Workspace\PluginWorkspaceGate;
use Whity\Sdk\Payments\PaymentGateway;

/**
 * The gateways this installation has, and which of them each workspace turned
 * on (WHIT-1518, design section 45 §7.1). Core registers cash; plugins add
 * theirs through `PluginPaymentGatewaysInterface`.
 *
 * Off means no new payment. {@see get()} still answers it, because what was
 * paid before it was turned off can still be notified and refunded.
 */
final class Gateways
{
    /** @var array<string, array{gateway: PaymentGateway, plugin: ?string}> */
    private array $all = [];

    private ?PluginWorkspaceGate $workspaceGate = null;

    public function __construct(private readonly AccountingDb $db)
    {
        $this->all[CashGateway::KEY] = ['gateway' => new CashGateway(), 'plugin' => null];
    }

    public function setWorkspaceGate(PluginWorkspaceGate $gate): void
    {
        $this->workspaceGate = $gate;
    }

    /** Offer a plugin's gateway. Null when it was taken, else why not. */
    public function offer(string $plugin, PaymentGateway $gateway): ?string
    {
        $key = $gateway->key();
        if (preg_match('/^[a-z][a-z0-9-]{1,39}$/', $key) !== 1) {
            return "its key '{$key}' is not 2 to 40 lowercase letters, digits and '-', starting with a letter";
        }
        // The same plugin loaded again replaces its own.
        if (isset($this->all[$key]) && $this->all[$key]['plugin'] !== $plugin) {
            return "another gateway is called '{$key}'";
        }
        $label = $gateway->label();
        if (trim($label['en'] ?? '') === '' || trim($label['ar'] ?? '') === '') {
            return 'it has no name in English and Arabic';
        }
        $this->all[$key] = ['gateway' => $gateway, 'plugin' => $plugin];

        return null;
    }

    /** Whether or not this workspace takes payments with it now. */
    public function get(string $key): ?PaymentGateway
    {
        return $this->all[$key]['gateway'] ?? null;
    }

    /** The gateway, when this workspace turned it on and can take money with it now. */
    public function usable(int $tenantId, string $key): ?PaymentGateway
    {
        $gateway = $this->isOffered($tenantId, $key) ? $this->get($key) : null;

        return $gateway !== null && $this->isOn($tenantId, $key) && $gateway->isReady($tenantId) ? $gateway : null;
    }

    /**
     * What this workspace can choose from, cash first.
     *
     * @return list<PaymentGateway>
     */
    public function offered(int $tenantId): array
    {
        $offered = [];
        foreach ($this->all as $key => $one) {
            if ($this->isOffered($tenantId, $key)) {
                $offered[] = $one['gateway'];
            }
        }

        return $offered;
    }

    /** A plugin switched off for a workspace offers it nothing there. */
    public function isOffered(int $tenantId, string $key): bool
    {
        $plugin = $this->all[$key]['plugin'] ?? null;

        return isset($this->all[$key]) && ($plugin === null || $this->workspaceGate?->isPluginOffForWorkspace($plugin, $tenantId) !== true);
    }

    public function isOn(int $tenantId, string $key): bool
    {
        $row = $this->db->one('SELECT enabled FROM pay_gateways WHERE tenant_id = :tenant_id AND gateway = :gateway', [':tenant_id' => $tenantId, ':gateway' => $key]);

        return $row !== null && DbBool::of($row['enabled']);
    }

    public function turn(int $tenantId, string $key, bool $on): void
    {
        $this->webhookKey($tenantId, $key);
        if (!$on) {
            $this->setDeposits($tenantId, $key, null);
        }
        $this->db->run(
            'UPDATE pay_gateways SET enabled = :on, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND gateway = :gateway',
            [':on' => $on, ':tenant_id' => $tenantId, ':gateway' => $key]
        );
    }

    /**
     * The gateway that takes this workspace's booking deposits, and whether it
     * reserves them until the visit. Null: none was chosen.
     *
     * @return array{gateway: string, hold: bool}|null
     */
    public function deposits(int $tenantId): ?array
    {
        $row = $this->db->one('SELECT gateway, deposits FROM pay_gateways WHERE tenant_id = :tenant_id AND deposits IS NOT NULL ORDER BY id LIMIT 1', [':tenant_id' => $tenantId]);

        return $row === null ? null : ['gateway' => (string) $row['gateway'], 'hold' => $row['deposits'] === 'hold'];
    }

    /** `now`, `hold`, or null when this gateway doesn't take the deposits. */
    public function depositsOf(int $tenantId, string $key): ?string
    {
        $chosen = $this->deposits($tenantId);

        return $chosen !== null && $chosen['gateway'] === $key ? ($chosen['hold'] ? 'hold' : 'now') : null;
    }

    /** One gateway at a time takes them. */
    public function setDeposits(int $tenantId, string $key, ?string $how): void
    {
        $this->webhookKey($tenantId, $key);
        $this->db->transaction(function () use ($tenantId, $key, $how): void {
            if ($how !== null) {
                $this->db->run('UPDATE pay_gateways SET deposits = NULL WHERE tenant_id = :tenant_id AND gateway <> :gateway', [':tenant_id' => $tenantId, ':gateway' => $key]);
            }
            $this->db->run('UPDATE pay_gateways SET deposits = :how WHERE tenant_id = :tenant_id AND gateway = :gateway', [':how' => $how, ':tenant_id' => $tenantId, ':gateway' => $key]);
        });
    }

    /** @return array<string, array<string, string>> what people read, by key */
    public function labels(): array
    {
        return array_map(static fn (array $one): array => $one['gateway']->label(), $this->all);
    }

    /** The part of the notification address that names this workspace, made the first time it is asked for. */
    public function webhookKey(int $tenantId, string $key): string
    {
        $this->db->run(
            'INSERT INTO pay_gateways (tenant_id, gateway, webhook_key) VALUES (:tenant_id, :gateway, :key) ON CONFLICT (tenant_id, gateway) DO NOTHING',
            [':tenant_id' => $tenantId, ':gateway' => $key, ':key' => bin2hex(random_bytes(24))]
        );

        return (string) ($this->db->one(
            'SELECT webhook_key FROM pay_gateways WHERE tenant_id = :tenant_id AND gateway = :gateway',
            [':tenant_id' => $tenantId, ':gateway' => $key]
        )['webhook_key'] ?? '');
    }

    /** The workspace a notification is for, or null. */
    public function workspaceFor(string $key, string $webhookKey): ?int
    {
        if (preg_match('/^[a-f0-9]{48}$/', $webhookKey) !== 1) {
            return null;
        }
        // @tenant-guard-ignore: this lookup establishes the workspace of a notification from 192 random bits; every statement after it binds the workspace it returns
        $row = $this->db->one('SELECT tenant_id FROM pay_gateways WHERE webhook_key = :key AND gateway = :gateway', [':key' => $webhookKey, ':gateway' => $key]);

        return AccountingDb::int($row['tenant_id'] ?? null);
    }
}
