<?php

declare(strict_types=1);

namespace Whity\Core\Sales;

use Whity\Core\Audit\AuditContext;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Db\DbBool;
use Whity\Core\Inventory\BranchedPlaces;
use Whity\Core\Inventory\Host\HostInventoryGuard;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Sales\SalesOrder;
use Whity\Sdk\Sales\SalesOrderLine;
use Whity\Sdk\Sales\SalesOrderRefused;
use Whity\Sdk\Sales\SalesOrders as SdkSalesOrders;

/**
 * Sales orders for plugins (SDK 1.218, WHIT-1584), in the workspace the call
 * runs in. Every order goes through {@see SalesOrders}, the same checks,
 * reservations and events as the order screen; the plugin's reference makes
 * a retry answer the order it made.
 *
 * The one in the container serves every plugin, so it can't tell their
 * references apart; {@see forPlugin()} makes the one `$ctx->sales()` gives (#3468).
 */
final class HostSalesOrders implements SdkSalesOrders
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     * @param (\Closure(int, ?int): DealViewer)|null $viewer which deals a person sees
     */
    public function __construct(
        private readonly SalesOrders $orders,
        private readonly \Closure $hasPermission,
        ?\Closure $workspace = null,
        private readonly ?\Closure $viewer = null,
        private readonly ?HostInventoryGuard $guard = null,
        private readonly ?string $plugin = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    /** The same orders, taken as this plugin. */
    public function forPlugin(string $slug): self
    {
        return new self($this->orders, $this->hasPermission, $this->workspace, $this->viewer, $this->guard, $slug);
    }

    public function list(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $tenantId = $this->tenant();

        return $this->call(fn (): array => array_map(
            static fn (array $o): SalesOrder => self::order($o, []),
            $this->orders->list($tenantId, [
                'status' => $filter['status'] ?? null,
                'contact_id' => $filter['contactId'] ?? null,
                'deal_id' => $filter['dealId'] ?? null,
                'quote_id' => $filter['quoteId'] ?? null,
            ], $limit, $offset, $this->guard?->reads($tenantId, CorePermissions::SALES_ORDERS_READ)->orderSql('o.location_id', 'o.created_by_profile_id', AuditContext::getActor()->profileId) ?? '')
        ));
    }

    public function get(int $orderId): ?SalesOrder
    {
        $tenantId = $this->tenant();
        try {
            if ($this->guard !== null) {
                $this->guard->branched()?->salesOrder($tenantId, $this->guard->reads($tenantId, CorePermissions::SALES_ORDERS_READ), $orderId, AuditContext::getActor()->profileId);
            }
            $o = $this->orders->get($tenantId, $orderId);
        } catch (InventoryRejectedException) {
            return null;
        } catch (SalesRejectedException $e) {
            return $e->status === 404 ? null : throw self::refused($e);
        }

        return self::order($o, self::lines($o));
    }

    public function create(array $data, int $actingProfileId, string $externalRef): SalesOrder
    {
        $tenantId = $this->tenant();
        if (!($this->hasPermission)($actingProfileId, CorePermissions::SALES_ORDERS_WRITE, $tenantId)) {
            throw new SalesOrderRefused('This person can\'t take sales orders here.', SalesOrderRefused::NOT_ALLOWED);
        }
        $externalRef = trim($externalRef);
        if ($externalRef === '' || strlen($externalRef) > 100) {
            throw new SalesOrderRefused('externalRef is text of up to 100 characters', SalesOrderRefused::INVALID, 'externalRef');
        }
        $lines = $data['lines'] ?? null;
        $head = [];
        foreach ([
            'contactId' => 'contact_id', 'dealId' => 'deal_id', 'locationId' => 'location_id', 'orderDate' => 'order_date',
            'expectedOn' => 'expected_on', 'currency' => 'currency', 'pricesIncludeTax' => 'prices_include_tax',
            'customerRef' => 'customer_ref', 'notes' => 'notes',
        ] as $from => $to) {
            if (array_key_exists($from, $data)) {
                $head[$to] = $data[$from];
            }
        }
        $head['lines'] = is_array($lines) ? array_map(static function (mixed $l): mixed {
            if (!is_array($l)) {
                return $l;
            }
            $out = [];
            foreach ([
                'variantId' => 'variant_id', 'description' => 'description', 'quantity' => 'quantity', 'unit' => 'unit',
                'priceMinor' => 'price_minor', 'discountBp' => 'discount_bp', 'taxBp' => 'tax_bp', 'taxCategory' => 'tax_category',
            ] as $from => $to) {
                if (array_key_exists($from, $l)) {
                    $out[$to] = $l[$from];
                }
            }

            return $out;
        }, $lines) : $lines;
        return $this->call(function () use ($tenantId, $actingProfileId, $head, $externalRef): SalesOrder {
            $head = $this->guard === null ? $head : BranchedPlaces::shipping($this->guard->writes($tenantId, $actingProfileId, CorePermissions::SALES_ORDERS_WRITE), $head, true);
            $made = $this->orders->create($tenantId, $actingProfileId, $head, $this->taken($externalRef), $this->viewer === null ? null : ($this->viewer)($tenantId, $actingProfileId));
            $o = $this->orders->get($tenantId, (int) $made['order']['id']);

            return self::order($o, self::lines($o), (bool) $made['repeated']);
        });
    }

    /**
     * Whose order it is. A plugin's name and its reference together can be
     * longer than the column, so they are kept as a hash.
     *
     * @return array{idempotency_key: string, source_plugin?: string}
     */
    private function taken(string $externalRef): array
    {
        if ($this->plugin === null) {
            // As every order since SDK 1.218, so their retries still find them.
            return ['idempotency_key' => 'plugin:' . $externalRef];
        }

        return ['idempotency_key' => 'plugin-order:' . hash('sha256', $this->plugin . "\n" . $externalRef), 'source_plugin' => mb_substr($this->plugin, 0, 60)];
    }

    // ── inside ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $o
     * @param list<SalesOrderLine> $lines
     */
    private static function order(array $o, array $lines, bool $repeated = false): SalesOrder
    {
        return new SalesOrder(
            (int) $o['id'],
            (string) $o['number'],
            (string) $o['status'],
            (int) $o['contact_id'],
            is_int($o['deal_id'] ?? null) ? $o['deal_id'] : null,
            is_int($o['quote_id'] ?? null) ? $o['quote_id'] : null,
            is_int($o['location_id'] ?? null) ? $o['location_id'] : null,
            (string) $o['order_date'],
            (string) $o['currency'],
            (int) $o['subtotal_minor'],
            (int) $o['tax_minor'],
            (int) $o['total_minor'],
            (string) $o['customer_ref'],
            is_string($o['source_plugin'] ?? null) ? $o['source_plugin'] : null,
            $lines,
            $repeated,
        );
    }

    /**
     * @param array<string, mixed> $o
     * @return list<SalesOrderLine>
     */
    private static function lines(array $o): array
    {
        $lines = is_array($o['lines'] ?? null) ? $o['lines'] : [];

        return array_values(array_map(static fn (array $l): SalesOrderLine => new SalesOrderLine(
            (int) $l['id'],
            is_int($l['variant_id'] ?? null) ? $l['variant_id'] : null,
            is_string($l['unit'] ?? null) ? $l['unit'] : null,
            (string) $l['description'],
            (string) $l['quantity'],
            (string) $l['delivered'],
            (string) $l['invoiced'],
            DbBool::of($l['needs_delivery']),
            (int) $l['price_minor'],
            (int) $l['discount_bp'],
            (int) $l['tax_bp'],
            (int) $l['line_total_minor'],
        ), $lines));
    }

    private function tenant(): int
    {
        return ($this->workspace)() ?? throw new SalesOrderRefused('Sales orders need a workspace to work in.', SalesOrderRefused::NO_WORKSPACE);
    }

    /**
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    private function call(\Closure $do): mixed
    {
        try {
            return $do();
        } catch (SalesRejectedException $e) {
            throw self::refused($e);
        } catch (InventoryRejectedException $e) {
            throw new SalesOrderRefused($e->clientMessage, SalesOrderRefused::NOT_ALLOWED, 'locationId');
        } catch (\Whity\Sdk\Hooks\HookVetoException $e) {
            throw new SalesOrderRefused($e->getMessage(), SalesOrderRefused::VETOED);
        }
    }

    private static function refused(SalesRejectedException $e): SalesOrderRefused
    {
        $field = isset($e->extra['field']) && is_string($e->extra['field']) ? $e->extra['field'] : null;

        return new SalesOrderRefused(
            $e->clientMessage,
            match (true) {
                $e->status === 404 => SalesOrderRefused::NOT_FOUND,
                $e->status === 403 => SalesOrderRefused::NOT_ALLOWED,
                default => SalesOrderRefused::INVALID,
            },
            $field,
        );
    }
}
