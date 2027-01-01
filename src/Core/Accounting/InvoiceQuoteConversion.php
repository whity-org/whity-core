<?php

declare(strict_types=1);

namespace Whity\Core\Accounting;

use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Contribute\WorkspaceQuoteConversion;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\Sales\ConversionCheck;
use Whity\Sdk\Sales\ConversionResult;
use Whity\Sdk\Sales\QuoteSnapshot;
use Whity\Sdk\Sales\QuoteSnapshotLine;

/**
 * An accepted quote turned into a draft invoice (WHIT-1318 A2a, design
 * section 34 §3.3, register QT.6): core accounting's `invoice` target. The
 * draft keeps the quote's customer, prices, discounts and tax categories; a
 * person checks it and issues it.
 *
 * A quote paid in parts, such as a proposal's phase (WHIT-1486, design section
 * 44 §11), becomes a draft for each part. The first is the quote's target.
 */
final class InvoiceQuoteConversion implements WorkspaceQuoteConversion
{
    /** What a refusal names as its source. */
    private const EVENT = 'sales.quote.converting';

    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /**
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     * @param (\Closure(int, int): ?list<array{key: string, share_bp: int, note: string}>)|null $parts workspace, quote: the parts it is paid in, or null for one invoice
     */
    public function __construct(
        private readonly Invoices $invoices,
        private readonly UnitCatalog $units,
        ?\Closure $workspace = null,
        private readonly ?\Whity\Auth\RoleChecker $roles = null,
        private readonly ?\Closure $parts = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function key(): string
    {
        return 'invoice';
    }

    public function label(): array
    {
        return ['en' => 'Invoice', 'ar' => 'فاتورة'];
    }

    public function canConvert(QuoteSnapshot $quote, int $actingProfileId): ConversionCheck
    {
        if ($quote->lines === []) {
            return ConversionCheck::no('The quote has no lines to invoice');
        }
        $tenantId = ($this->workspace)();
        if ($tenantId !== null) {
            if ($this->roles !== null
                && !$this->roles->hasPermissionForProfile($actingProfileId, \Whity\Core\RBAC\CorePermissions::INVOICES_WRITE, $tenantId)) {
                return ConversionCheck::no('You need permission to create invoices');
            }
            $base = strtoupper($this->invoices->baseCurrency($tenantId));
            if ($quote->currency !== '' && strtoupper($quote->currency) !== $base) {
                return ConversionCheck::no("This quote is in {$quote->currency}, but the workspace's books are in {$base}");
            }
        }

        return ConversionCheck::yes();
    }

    public function convert(QuoteSnapshot $quote, int $actingProfileId): ConversionResult
    {
        $tenantId = ($this->workspace)();
        if ($tenantId === null) {
            throw new HookVetoException(self::EVENT, 'There is no workspace to invoice in');
        }
        if ($this->roles !== null
            && !$this->roles->hasPermissionForProfile($actingProfileId, \Whity\Core\RBAC\CorePermissions::INVOICES_WRITE, $tenantId)) {
            throw new HookVetoException(self::EVENT, 'You need permission to create invoices');
        }
        $base = strtoupper($this->invoices->baseCurrency($tenantId));
        if ($quote->currency !== '' && strtoupper($quote->currency) !== $base) {
            throw new HookVetoException(self::EVENT, "This quote is in {$quote->currency}, but the workspace's books are in {$base}");
        }
        $lines = [];
        foreach ($quote->lines as $l) {
            $line = [
                'description' => $l->description,
                'quantity' => $l->quantity,
                'unit_price_minor' => $l->priceMinor,
                'discount_bp' => $l->discountBp,
                // The rate the customer accepted, never one guessed from the category (#3460).
                'tax_code' => $this->taxCode($tenantId, $l),
            ];
            if ($l->variantId !== null) {
                $line['variant_id'] = $l->variantId;
                if ($l->unitId !== null && is_string($code = $this->units->row($tenantId, $l->unitId)['code'] ?? null)) {
                    $line['unit'] = $code;
                }
            }
            $lines[] = $line;
        }
        $parts = $this->parts === null ? null : ($this->parts)($tenantId, $quote->id);
        // The quote's notes are the team's and an invoice prints its own, so they aren't copied.
        $parts = $parts === null || $parts === [] ? [['key' => 'accepted', 'share_bp' => 10000, 'note' => '']] : $parts;
        $ids = [];
        try {
            foreach (self::split($lines, array_column($parts, 'share_bp')) as $i => $share) {
                // Nothing to pay in this part; a quote for nothing still makes its one invoice.
                if (count($parts) > 1 && array_sum(array_column($share, 'unit_price_minor')) === 0 && ($i > 0 || array_sum(array_column($lines, 'unit_price_minor')) > 0)) {
                    continue;
                }
                $ids[] = (int) $this->invoices->create($tenantId, $actingProfileId, [
                    'contact_id' => $quote->contactId,
                    'prices_include_tax' => $quote->pricesIncludeTax,
                    'notes' => trim('Quote ' . $quote->number . "\n" . $parts[$i]['note']),
                    'lines' => $share,
                ], ['quote_id' => $quote->id, 'external_ref' => 'quote:' . $quote->id . ($parts[$i]['key'] === 'accepted' ? '' : ':' . $parts[$i]['key'])])['invoice']['id'];
            }
        } catch (AccountingRejectedException $e) {
            throw new HookVetoException(self::EVENT, $e->clientMessage);
        }
        $id = $ids[0];

        return new ConversionResult($id, (count($ids) > 1 ? count($ids) . ' draft invoices for ' : 'Draft invoice for ') . $quote->contactName, '/money/invoices/' . $id);
    }

    private function taxCode(int $tenantId, QuoteSnapshotLine $line): int
    {
        try {
            return $this->invoices->acceptedTaxCode($tenantId, $line->taxCategory, $line->taxBp, $line->description);
        } catch (AccountingRejectedException $e) {
            throw new HookVetoException(self::EVENT, $e->clientMessage);
        }
    }

    /**
     * The lines of each part; the last takes what rounding leaves, so together they are the quote.
     *
     * @param list<array<string, mixed>> $lines
     * @param non-empty-list<int> $shares in basis points
     * @return non-empty-list<list<array<string, mixed>>>
     */
    private static function split(array $lines, array $shares): array
    {
        $left = array_map(static fn (array $l): int => (int) $l['unit_price_minor'], $lines);
        $out = [];
        foreach ($shares as $n => $share) {
            $part = [];
            foreach ($lines as $i => $line) {
                $price = $n === count($shares) - 1 ? $left[$i] : (int) round((int) $line['unit_price_minor'] * $share / 10000);
                $left[$i] -= $price;
                $part[] = ['unit_price_minor' => $price] + $line;
            }
            $out[] = $part;
        }

        return $out;
    }
}
