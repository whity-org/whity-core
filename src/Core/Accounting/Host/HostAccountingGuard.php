<?php

declare(strict_types=1);

namespace Whity\Core\Accounting\Host;

use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Branch\BranchRefusedException;
use Whity\Core\Branch\BranchScope;
use Whity\Core\Plugin\PluginIdentity;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Accounting\AccountingRejected;
use Whity\Sdk\PluginInterface;

/**
 * What the accounting host services share (SDK 1.154, WHIT-1318), the same
 * rules as inventory's:
 *
 * - THE WORKSPACE is the one the call runs in ({@see TenantContext}), read on
 *   every call and never kept. No workspace, or the system workspace, refuses
 *   with reason `no_workspace`.
 * - WRITES act as a person who is in that workspace and holds the permission.
 * - REFUSALS from core become the SDK's {@see AccountingRejected} with a
 *   stable reason.
 */
final class HostAccountingGuard
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     */
    public function __construct(
        private readonly AccountingDb $db,
        private readonly \Closure $hasPermission,
        ?\Closure $workspace = null,
        private readonly ?BranchAccess $branches = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    /** @throws AccountingRejected */
    public function workspace(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new AccountingRejected('Accounting needs a workspace, and this call has none.', 403, null, AccountingRejected::NO_WORKSPACE);
        }

        return $id;
    }

    /**
     * What a plugin's report covers. A plugin's report cannot say it is part
     * of the company, so while a person who reads some branches is acting, one
     * of theirs has to be named. The plugin or the system acting as itself,
     * and a person with no access to the books at all (what the plugin shows
     * them is its own to gate), read as asked.
     *
     * @throws AccountingRejected
     */
    public function reports(int $tenantId, ?int $ouId): BranchScope
    {
        try {
            $scope = $this->reads($tenantId, $ouId);
            if ($scope->isLimited() && $ouId === null) {
                throw BranchRefusedException::choose();
            }

            return $scope;
        } catch (BranchRefusedException $e) {
            throw new AccountingRejected($e->clientMessage . '.', 403, 'ouId', AccountingRejected::FORBIDDEN);
        }
    }

    /**
     * What the person acting reads of the books: their branches, or as asked
     * when it is the plugin itself, or somebody the books are closed to.
     *
     * @throws BranchRefusedException
     */
    public function reads(int $tenantId, ?int $ouId = null, string $permission = CorePermissions::ACCOUNTING_READ): BranchScope
    {
        $actor = AuditContext::getActor();
        if ($this->branches === null || $actor->profileId === null || !in_array($actor->kind, [Actor::PERSON, Actor::AGENT], true)
            || !($this->hasPermission)($actor->profileId, $permission, $tenantId)) {
            return BranchScope::branch($ouId);
        }

        return $this->branches->scope($tenantId, $actor->profileId, $permission, $ouId);
    }

    /** What a person writes for, who a plugin acts as: their branches, or everything. */
    public function writes(int $tenantId, int $profileId, string $permission): BranchScope
    {
        return $this->branches?->scope($tenantId, $profileId, $permission) ?? BranchScope::whole();
    }

    /** @throws AccountingRejected */
    public function writer(int $tenantId, int $profileId, string $permission): void
    {
        // 'service': a service account, such as the one a plugin's job acts as (WHIT-1592).
        $member = $profileId > 0 && $this->db->one(
            "SELECT 1 AS hit FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status IN ('active', 'service')",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) !== null;
        if (!$member) {
            throw new AccountingRejected('That person is not in this workspace.', 403, null, AccountingRejected::FORBIDDEN);
        }
        if (!($this->hasPermission)($profileId, $permission, $tenantId)) {
            throw new AccountingRejected('That person can\'t do this here (' . $permission . ').', 403, null, AccountingRejected::FORBIDDEN);
        }
    }

    /**
     * The slug of a plugin object the loader loaded.
     *
     * @throws AccountingRejected
     */
    public static function slugOf(PluginInterface $plugin): string
    {
        try {
            return PluginIdentity::slugOf($plugin);
        } catch (\Throwable) {
            throw new AccountingRejected('Only a loaded plugin can write the books.', 403, null, AccountingRejected::FORBIDDEN);
        }
    }

    /** @throws AccountingRejected */
    public static function useContext(string $how): AccountingRejected
    {
        return new AccountingRejected('The books are written through the plugin context: ' . $how . '.', 403, null, AccountingRejected::USE_PLUGIN_CONTEXT);
    }

    /**
     * Runs core work, turning its refusals into the SDK's.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws AccountingRejected
     */
    public static function run(callable $work): mixed
    {
        try {
            return $work();
        } catch (BranchRefusedException $e) {
            throw new AccountingRejected($e->clientMessage . '.', 403, 'ouId', AccountingRejected::FORBIDDEN);
        } catch (AccountingRejectedException $e) {
            $field = $e->extra['field'] ?? null;
            $code = $e->extra['code'] ?? null;
            $reason = match (true) {
                $code === 'vetoed' => AccountingRejected::VETOED,
                $code === 'unbalanced' => AccountingRejected::UNBALANCED,
                $code === 'period_closed' => AccountingRejected::PERIOD_CLOSED,
                $e->status === 403 => AccountingRejected::FORBIDDEN,
                $e->status === 404 => AccountingRejected::NOT_FOUND,
                $e->status === 409 => AccountingRejected::CONFLICT,
                default => AccountingRejected::INVALID,
            };

            throw new AccountingRejected($e->clientMessage, $e->status, is_string($field) ? $field : null, $reason);
        }
    }
}
