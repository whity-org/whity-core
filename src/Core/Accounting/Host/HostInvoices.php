<?php

declare(strict_types=1);

namespace Whity\Core\Accounting\Host;

use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\Invoices as CoreInvoices;
use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Accounting\AccountingRejected;
use Whity\Sdk\Accounting\Invoice;
use Whity\Sdk\Accounting\Invoices;
use Whity\Sdk\PluginInterface;

/**
 * Core's sales invoices for plugins (SDK 1.155, WHIT-1318), in the workspace
 * the call runs in.
 *
 * The instance in the container reads and refuses writes with reason
 * `use_plugin_context`. {@see self::for()} gives a copy bound to a plugin the
 * loader loaded, handed out as `$ctx->accounting()->invoices()`: its drafts
 * belong to that plugin and its external references are namespaced
 * `<slug>:<ref>`, so one plugin never collides with another's.
 */
final class HostInvoices implements Invoices
{
    private const KEYS = [
        'kind' => 'kind', 'supplierNumber' => 'supplier_number', 'contactId' => 'contact_id', 'issueDate' => 'issue_date', 'supplyDate' => 'supply_date', 'dueDate' => 'due_date',
        'paymentTermsDays' => 'payment_terms_days', 'pricesIncludeTax' => 'prices_include_tax', 'notes' => 'notes',
    ];

    private const LINE_KEYS = [
        'variantId' => 'variant_id', 'description' => 'description', 'quantity' => 'quantity', 'unit' => 'unit',
        'unitPriceMinor' => 'unit_price_minor', 'discountBp' => 'discount_bp', 'taxCode' => 'tax_code',
        'taxCategory' => 'tax_category', 'accountId' => 'account_id', 'ouId' => 'ou_id',
    ];

    public function __construct(
        private readonly CoreInvoices $invoices,
        private readonly HostAccountingGuard $guard,
        private readonly ?string $owner = null,
        private readonly ?InvoiceRouteGoneNotice $routeGone = null,
    ) {
    }

    /** A copy that writes as `$plugin`. Host-side only. */
    public function for(PluginInterface $plugin): self
    {
        return new self($this->invoices, $this->guard, HostAccountingGuard::slugOf($plugin), $this->routeGone);
    }

    public function list(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $tenantId = $this->guard->workspace();
        $bills = isset($filter['kind']) && str_starts_with((string) $filter['kind'], 'purchase');
        $theirs = $this->guard->reads($tenantId, null, $bills ? CorePermissions::BILLS_READ : CorePermissions::INVOICES_READ);
        $rows = HostAccountingGuard::run(fn (): array => $this->invoices->list($tenantId, array_filter([
            'side' => $bills ? 'purchase' : null,
            'kind' => $filter['kind'] ?? null,
            'status' => $filter['status'] ?? null,
            'contact_id' => $filter['contactId'] ?? null,
            'from' => $filter['from'] ?? null,
            'to' => $filter['to'] ?? null,
        ], static fn (mixed $v): bool => $v !== null), $limit, $offset, $theirs));

        return array_map(fn (array $row): Invoice => $this->get((int) $row['id']), $rows);
    }

    public function get(int $invoiceId): Invoice
    {
        $tenantId = $this->guard->workspace();

        return Invoice::fromArray(HostAccountingGuard::run(function () use ($tenantId, $invoiceId): array {
            $invoice = $this->invoices->get($tenantId, $invoiceId);
            $bill = CoreInvoices::sideOf((string) $invoice['kind']) === 'purchase';
            $theirs = $this->guard->reads($tenantId, null, $bill ? CorePermissions::BILLS_READ : CorePermissions::INVOICES_READ);

            return $theirs->isLimited() ? $this->invoices->get($tenantId, $invoiceId, $theirs) : $invoice;
        }));
    }

    public function createDraft(array $data, int $actingProfileId, ?string $externalRef = null): Invoice
    {
        $owner = $this->owner();
        $tenantId = $this->guard->workspace();
        $permission = ($data['kind'] ?? 'sale') === 'purchase' ? CorePermissions::BILLS_WRITE : CorePermissions::INVOICES_WRITE;
        $this->guard->writer($tenantId, $actingProfileId, $permission);
        $body = [];
        foreach (self::KEYS as $from => $to) {
            if (array_key_exists($from, $data)) {
                $body[$to] = $data[$from];
            }
        }
        if (isset($data['lines']) && is_array($data['lines'])) {
            $body['lines'] = array_map(static function (mixed $line): mixed {
                if (!is_array($line)) {
                    return $line;
                }
                $out = [];
                foreach (self::LINE_KEYS as $from => $to) {
                    if (array_key_exists($from, $line)) {
                        $out[$to] = $line[$from];
                    }
                }

                return $out;
            }, array_values($data['lines']));
        }
        $named = array_filter($body['lines'] ?? [], static fn (mixed $line): bool => is_array($line) && ($line['ou_id'] ?? null) !== null) !== [];
        $result = HostAccountingGuard::run(fn (): array => $this->invoices->create($tenantId, $actingProfileId, $body, [
            'owner_plugin' => $owner,
            'external_ref' => $externalRef === null ? null : $owner . ':' . $externalRef,
            // A branch the plugin names has to be the person's; one it leaves out is filled in.
            'branches' => $named ? $this->guard->writes($tenantId, $actingProfileId, $permission) : null,
        ]));

        return Invoice::fromArray($result['invoice']);
    }

    public function issue(int $invoiceId, int $actingProfileId): Invoice
    {
        $this->owner();
        $tenantId = $this->guard->workspace();
        $this->mayWrite($tenantId, $invoiceId, $actingProfileId);

        return Invoice::fromArray(HostAccountingGuard::run(function () use ($tenantId, $invoiceId, $actingProfileId): array {
            try {
                return $this->invoices->issue($tenantId, $invoiceId, $actingProfileId);
            } catch (AccountingRejectedException $e) {
                // Nobody may be looking when a plugin issues.
                match ($e->extra['code'] ?? null) {
                    'route_gone' => $this->routeGone?->tell($tenantId, $actingProfileId),
                    'nobody_at_step' => $this->routeGone?->tell($tenantId, $actingProfileId, (string) ($e->extra['step'] ?? '')),
                    default => null,
                };

                throw $e;
            }
        }));
    }

    public function credit(int $invoiceId, int $actingProfileId, ?array $lines = null, string $reason = '', ?string $externalRef = null): Invoice
    {
        $owner = $this->owner();
        $tenantId = $this->guard->workspace();
        $this->mayWrite($tenantId, $invoiceId, $actingProfileId);
        $data = ['reason' => $reason];
        if ($lines !== null) {
            $data['lines'] = array_map(static fn (array $l): array => array_filter(
                ['line_id' => $l['lineId'], 'quantity' => $l['quantity'] ?? null],
                static fn (mixed $v): bool => $v !== null
            ), $lines);
        }
        $result = HostAccountingGuard::run(fn (): array => $this->invoices->credit($tenantId, $invoiceId, $actingProfileId, $data, [
            'owner_plugin' => $owner,
            'external_ref' => $externalRef === null ? null : $owner . ':' . $externalRef,
        ]));

        return Invoice::fromArray($result['invoice']);
    }

    public function cancelDraft(int $invoiceId, int $actingProfileId): Invoice
    {
        $this->owner();
        $tenantId = $this->guard->workspace();
        $this->mayWrite($tenantId, $invoiceId, $actingProfileId);

        return Invoice::fromArray(HostAccountingGuard::run(fn (): array => $this->invoices->cancel($tenantId, $invoiceId, $actingProfileId)));
    }

    /** The person writes this kind, and this one is not another branch's. */
    private function mayWrite(int $tenantId, int $invoiceId, int $profileId): void
    {
        $permission = $this->permissionFor($tenantId, $invoiceId);
        $this->guard->writer($tenantId, $profileId, $permission);
        $theirs = $this->guard->writes($tenantId, $profileId, $permission);
        if ($theirs->isLimited()) {
            HostAccountingGuard::run(fn (): array => $this->invoices->get($tenantId, $invoiceId, $theirs));
        }
    }

    /** A bill is written with bills:write, an invoice with invoices:write. */
    private function permissionFor(int $tenantId, int $invoiceId): string
    {
        $kind = (string) ($this->invoices->row($tenantId, $invoiceId)['kind'] ?? 'sale');

        return CoreInvoices::sideOf($kind) === 'purchase' ? CorePermissions::BILLS_WRITE : CorePermissions::INVOICES_WRITE;
    }

    private function owner(): string
    {
        return $this->owner ?? throw HostAccountingGuard::useContext('$ctx->accounting()->invoices()');
    }
}
