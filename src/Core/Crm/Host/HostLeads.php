<?php

declare(strict_types=1);

namespace Whity\Core\Crm\Host;

use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Leads as CoreLeads;
use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Crm\CrmRejected;
use Whity\Sdk\Crm\Lead;
use Whity\Sdk\Crm\Leads;

/**
 * Leads for plugins (SDK 1.181, WHIT-1457), in the workspace the call runs
 * in. Reads see every lead; writes act as a person with `leads:write`
 * through {@see HostCrmGuard::writer()}, exactly as the routes do.
 */
final class HostLeads implements Leads
{
    public function __construct(
        private readonly CoreLeads $leads,
        private readonly HostCrmGuard $guard,
    ) {
    }

    public function capture(int $actingProfileId, array $data, string $source, ?string $sourceRef = null, ?string $externalRef = null): Lead
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId, CorePermissions::LEADS_WRITE);
        $result = HostCrmGuard::run(fn (): array => $this->leads->capture($tenantId, $viewer, $actingProfileId, $data, [
            'source' => $source, 'source_ref' => $sourceRef, 'external_ref' => $externalRef,
        ]));

        return Lead::fromArray($result['lead']);
    }

    public function get(int $leadId): Lead
    {
        $tenantId = $this->guard->workspace();

        return Lead::fromArray(HostCrmGuard::run(fn (): array => $this->leads->get($tenantId, DealViewer::everyone(), $leadId)));
    }

    public function list(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $tenantId = $this->guard->workspace();
        $result = HostCrmGuard::run(fn (): array => $this->leads->list($tenantId, DealViewer::everyone(), $filter, $limit, $offset));

        return array_map(static fn (array $l): Lead => Lead::fromArray($l), $result['data']);
    }

    public function convert(int $actingProfileId, int $leadId, array $choices = []): array
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId, CorePermissions::LEADS_WRITE);
        if (($choices['create_deal'] ?? true) !== false) {
            $this->guard->writer($tenantId, $actingProfileId, CorePermissions::DEALS_WRITE);
        }
        $result = HostCrmGuard::run(fn (): array => $this->leads->convert($tenantId, $viewer, $leadId, $choices, $actingProfileId));

        return ['lead' => Lead::fromArray($result['lead']), 'contact_id' => $result['contact_id'], 'company_id' => $result['company_id'], 'deal_id' => $result['deal_id']];
    }

    /** @throws CrmRejected */
    public function disqualify(int $actingProfileId, int $leadId, string $reason): Lead
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId, CorePermissions::LEADS_WRITE);

        return Lead::fromArray(HostCrmGuard::run(fn (): array => $this->leads->disqualify($tenantId, $viewer, $leadId, $reason, $actingProfileId)));
    }
}
