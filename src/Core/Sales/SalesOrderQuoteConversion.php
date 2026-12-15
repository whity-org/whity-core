<?php

declare(strict_types=1);

namespace Whity\Core\Sales;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Contribute\WorkspaceQuoteConversion;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\Sales\ConversionCheck;
use Whity\Sdk\Sales\ConversionResult;
use Whity\Sdk\Sales\QuoteSnapshot;

/**
 * An accepted quote turned into a sales order (WHIT-1584, design section 34
 * §3.3, register QT.6): core's `sales_order` target. The order keeps the
 * quote's customer, deal, prices, discounts and taxes; with inventory on it
 * reserves the goods at once.
 */
final class SalesOrderQuoteConversion implements WorkspaceQuoteConversion
{
    /** What a refusal names as its source. */
    private const EVENT = 'sales.quote.converting';

    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /** @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default */
    public function __construct(
        private readonly SalesOrders $orders,
        ?\Closure $workspace = null,
        private readonly ?\Whity\Auth\RoleChecker $roles = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function key(): string
    {
        return 'sales_order';
    }

    public function label(): array
    {
        return ['en' => 'Sales order', 'ar' => 'أمر بيع'];
    }

    public function canConvert(QuoteSnapshot $quote, int $actingProfileId): ConversionCheck
    {
        if ($quote->lines === []) {
            return ConversionCheck::no('The quote has no lines to order');
        }
        $tenantId = ($this->workspace)();
        if ($tenantId !== null && $this->roles !== null
            && !$this->roles->hasPermissionForProfile($actingProfileId, CorePermissions::SALES_ORDERS_WRITE, $tenantId)) {
            return ConversionCheck::no('You need permission to take sales orders');
        }

        return ConversionCheck::yes();
    }

    public function convert(QuoteSnapshot $quote, int $actingProfileId): ConversionResult
    {
        $tenantId = ($this->workspace)() ?? throw new HookVetoException(self::EVENT, 'There is no workspace to take the order in');
        if ($this->roles !== null && !$this->roles->hasPermissionForProfile($actingProfileId, CorePermissions::SALES_ORDERS_WRITE, $tenantId)) {
            throw new HookVetoException(self::EVENT, 'You need permission to take sales orders');
        }
        try {
            $order = $this->orders->fromQuote($tenantId, $quote->id, $actingProfileId);
        } catch (SalesRejectedException $e) {
            throw new HookVetoException(self::EVENT, $e->clientMessage);
        }

        return new ConversionResult((int) $order['id'], 'Sales order ' . $order['number'] . ' for ' . $quote->contactName, '/sales/orders/' . $order['id']);
    }
}
