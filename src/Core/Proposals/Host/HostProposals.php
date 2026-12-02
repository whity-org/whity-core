<?php

declare(strict_types=1);

namespace Whity\Core\Proposals\Host;

use Whity\Core\Crm\DealViewer;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Proposals\Proposals as CoreProposals;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Proposals\Proposals;
use Whity\Sdk\Proposals\ProposalsRejected;

/**
 * Proposals for plugins (SDK 1.187, WHIT-1479), in the workspace the call
 * runs in ({@see TenantContext}, read on every call and never kept). Writes
 * act as a person after checking they are in the workspace and hold
 * `proposals:write`, as the routes do. Core's refusals become
 * {@see ProposalsRejected} with a stable reason.
 */
final class HostProposals implements Proposals
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     * @param \Closure(int, ?int): DealViewer $viewer which deals a person sees
     * @param string $appBase where the customer's page is
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     */
    public function __construct(
        private readonly CoreProposals $proposals,
        private readonly InventoryDb $db,
        private readonly \Closure $hasPermission,
        private readonly \Closure $viewer,
        private readonly string $appBase,
        ?\Closure $workspace = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function list(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $tenantId = $this->tenant();
        $id = static fn (string $name): ?int => is_int($filter[$name] ?? null) ? $filter[$name] : null;
        $text = static fn (string $name): ?string => is_string($filter[$name] ?? null) ? $filter[$name] : null;

        return self::run(fn (): array => $this->proposals->list(
            $tenantId, ['status' => $text('status'), 'contact_id' => $id('contact_id'), 'deal_id' => $id('deal_id'), 'q' => $text('q')], $limit, $offset
        ));
    }

    public function get(int $proposalId): array
    {
        $tenantId = $this->tenant();

        return self::run(fn (): array => $this->proposals->get($tenantId, $proposalId));
    }

    public function createDraft(int $actingProfileId, array $data, ?string $externalRef = null): array
    {
        $tenantId = $this->writer($actingProfileId);

        return self::run(fn (): array => $this->proposals->create(
            $tenantId, $actingProfileId, $data, ['idempotency_key' => $externalRef], ($this->viewer)($tenantId, $actingProfileId)
        )['proposal']);
    }

    public function addItems(int $actingProfileId, int $proposalId, array $items): array
    {
        $tenantId = $this->writer($actingProfileId);

        return self::run(function () use ($tenantId, $proposalId, $items): array {
            $this->db->transaction(function () use ($tenantId, $proposalId, $items): void {
                foreach ($items as $item) {
                    $this->proposals->addItem($tenantId, $proposalId, $item);
                }
            });

            return $this->proposals->get($tenantId, $proposalId);
        });
    }

    public function price(int $proposalId): array
    {
        $proposal = $this->get($proposalId);

        return $proposal['totals'] + ['currency' => $proposal['currency']];
    }

    public function send(int $actingProfileId, int $proposalId, bool $confirmStale = false): array
    {
        $tenantId = $this->writer($actingProfileId);
        $sent = self::run(fn (): array => $this->proposals->send($tenantId, $proposalId, $actingProfileId, $confirmStale));

        return [
            'proposal' => $sent['proposal'], 'sent' => $sent['sent'],
            'link' => $sent['token'] === null ? null : rtrim($this->appBase, '/') . '/proposal/' . $sent['token'],
        ];
    }

    private function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new ProposalsRejected('Proposals need a workspace, and this call has none.', 403, null, ProposalsRejected::NO_WORKSPACE);
        }

        return $id;
    }

    private function writer(int $profileId): int
    {
        $tenantId = $this->tenant();
        $member = $profileId > 0 && $this->db->one(
            "SELECT 1 AS hit FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active'",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) !== null;
        if (!$member) {
            throw new ProposalsRejected('That person is not in this workspace.', 403, null, ProposalsRejected::FORBIDDEN);
        }
        if (!($this->hasPermission)($profileId, CorePermissions::PROPOSALS_WRITE, $tenantId)) {
            throw new ProposalsRejected('That person can\'t change proposals here (proposals:write).', 403, null, ProposalsRejected::FORBIDDEN);
        }

        return $tenantId;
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
                403 => ProposalsRejected::FORBIDDEN,
                404 => ProposalsRejected::NOT_FOUND,
                409 => ProposalsRejected::CONFLICT,
                default => ProposalsRejected::INVALID,
            };

            throw new ProposalsRejected($e->clientMessage, $e->status, is_string($field) ? $field : null, $reason);
        }
    }
}
