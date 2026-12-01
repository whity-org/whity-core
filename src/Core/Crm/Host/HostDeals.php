<?php

declare(strict_types=1);

namespace Whity\Core\Crm\Host;

use Whity\Core\Crm\Deals as CoreDeals;
use Whity\Core\Crm\DealViewer;
use Whity\Sdk\Crm\CrmRejected;
use Whity\Sdk\Crm\Deal;
use Whity\Sdk\Crm\Deals;

/**
 * Deals for plugins (SDK 1.179, WHIT-1451), in the workspace the call runs
 * in. Reads see every deal; writes act as a person through
 * {@see HostCrmGuard::writer()}, exactly as the routes do.
 */
final class HostDeals implements Deals
{
    private const FILTER_KEYS = ['pipeline_id', 'stage_id', 'status', 'owner_profile_id', 'contact_id', 'company_id', 'q'];

    public function __construct(
        private readonly CoreDeals $deals,
        private readonly HostCrmGuard $guard,
    ) {
    }

    public function list(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $tenantId = $this->guard->workspace();
        $unknown = array_diff(array_keys($filter), self::FILTER_KEYS);
        if ($unknown !== []) {
            throw new CrmRejected('Unknown filter: ' . implode(', ', $unknown), 422, (string) reset($unknown), CrmRejected::INVALID);
        }
        $rows = HostCrmGuard::run(fn (): array => $this->deals->list($tenantId, DealViewer::everyone(), $filter, max(1, min(self::MAX_LIMIT, $limit)), max(0, $offset)));

        return array_map(static fn (array $row): Deal => Deal::fromArray($row), $rows['data']);
    }

    public function get(int $dealId): Deal
    {
        $tenantId = $this->guard->workspace();

        return Deal::fromArray(HostCrmGuard::run(fn (): array => $this->deals->get($tenantId, DealViewer::everyone(), $dealId)));
    }

    public function create(int $actingProfileId, array $data): Deal
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId);
        $meta = [
            'external_ref' => is_string($data['external_ref'] ?? null) ? $data['external_ref'] : null,
            'source' => is_string($data['source'] ?? null) ? $data['source'] : 'manual',
        ];
        unset($data['external_ref'], $data['source']);

        return Deal::fromArray(HostCrmGuard::run(fn (): array => $this->deals->create($tenantId, $viewer, $actingProfileId, $data, $meta)['deal']));
    }

    public function update(int $actingProfileId, int $dealId, array $changes): Deal
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId);

        return Deal::fromArray(HostCrmGuard::run(fn (): array => $this->deals->update($tenantId, $viewer, $dealId, $changes, $actingProfileId)));
    }

    public function move(int $actingProfileId, int $dealId, int $stageId, ?int $pipelineId = null): Deal
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId);

        return Deal::fromArray(HostCrmGuard::run(fn (): array => $this->deals->move($tenantId, $viewer, $dealId, ['stage_id' => $stageId, 'pipeline_id' => $pipelineId], $actingProfileId)));
    }

    public function win(int $actingProfileId, int $dealId, ?int $valueMinor = null): Deal
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId);

        return Deal::fromArray(HostCrmGuard::run(fn (): array => $this->deals->win($tenantId, $viewer, $dealId, $valueMinor === null ? [] : ['value_minor' => $valueMinor], $actingProfileId)));
    }

    public function lose(int $actingProfileId, int $dealId, int $lostReasonId, string $note = ''): Deal
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId);

        return Deal::fromArray(HostCrmGuard::run(fn (): array => $this->deals->lose($tenantId, $viewer, $dealId, ['lost_reason_id' => $lostReasonId, 'note' => $note], $actingProfileId)));
    }

    public function reopen(int $actingProfileId, int $dealId): Deal
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId);

        return Deal::fromArray(HostCrmGuard::run(fn (): array => $this->deals->reopen($tenantId, $viewer, $dealId, $actingProfileId)));
    }
}
