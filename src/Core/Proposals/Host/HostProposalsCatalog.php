<?php

declare(strict_types=1);

namespace Whity\Core\Proposals\Host;

use Whity\Core\Proposals\Catalog as CoreCatalog;
use Whity\Core\Proposals\PriceBook as CorePriceBook;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Proposals\Catalog;
use Whity\Sdk\Proposals\PriceBook;
use Whity\Sdk\Proposals\ProposalsRejected;

/**
 * The proposal catalog and price book for plugins (SDK 1.186, WHIT-1472):
 * reads only, in the workspace the call runs in ({@see TenantContext}, read
 * on every call and never kept). Core's refusals become
 * {@see ProposalsRejected} with a stable reason.
 */
final class HostProposalsCatalog implements Catalog, PriceBook
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /** @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default */
    public function __construct(
        private readonly CoreCatalog $catalog,
        private readonly CorePriceBook $priceBook,
        ?\Closure $workspace = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function catalogs(): array
    {
        $tenantId = $this->tenant();

        return self::run(fn (): array => $this->catalog->catalogs($tenantId));
    }

    public function catalog(int $catalogId): array
    {
        $tenantId = $this->tenant();

        return self::run(fn (): array => $this->catalog->catalog($tenantId, $catalogId));
    }

    public function version(int $versionId): array
    {
        $tenantId = $this->tenant();

        return self::run(fn (): array => $this->catalog->version($tenantId, $versionId));
    }

    public function entries(array $filter = []): array
    {
        $tenantId = $this->tenant();

        return self::run(fn (): array => $this->priceBook->list($tenantId, $filter)['data']);
    }

    public function entry(int $entryId): array
    {
        $tenantId = $this->tenant();

        return self::run(fn (): array => $this->priceBook->get($tenantId, $entryId));
    }

    private function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new ProposalsRejected('Proposals need a workspace, and this call has none.', 403, null, ProposalsRejected::NO_WORKSPACE);
        }

        return $id;
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function run(callable $work): mixed
    {
        try {
            return $work();
        } catch (ProposalsRejectedException $e) {
            $field = $e->extra['field'] ?? null;
            $reason = match ($e->status) {
                404 => ProposalsRejected::NOT_FOUND,
                409 => ProposalsRejected::CONFLICT,
                default => ProposalsRejected::INVALID,
            };

            throw new ProposalsRejected($e->clientMessage, $e->status, is_string($field) ? $field : null, $reason);
        }
    }
}
