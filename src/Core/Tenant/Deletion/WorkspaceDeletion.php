<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Queue\QueueService;
use Whity\Core\Scheduler\CronExpression;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\Export\WorkspaceExports;
use Whity\Core\Tenant\WorkspaceLifecycle;
use Whity\Sdk\Hooks\Events;

/**
 * Asking to delete a workspace, and keeping it after all (WHIT-1368, design
 * section 36, MW.6).
 *
 * Asking puts one mark on the workspace's row and stops its renewal. Nothing
 * else changes for 14 days, so keeping it is taking the mark away. What deletes
 * afterwards is {@see WorkspacePurge}.
 */
final class WorkspaceDeletion
{
    public const DAYS = 14;

    public const AUDIT_REQUESTED = 'workspace.deletion_requested';
    public const AUDIT_KEPT = 'workspace.deletion_cancelled';
    public const AUDIT_NOW = 'workspace.deletion_brought_forward';
    /** For the operator: a backup from the days it was closing must not be restored without looking. */
    public const AUDIT_NOT_NOTED = 'workspace.kept_not_noted';

    /** What renewal is after the workspace was kept. */
    public const RENEWAL_ON = 'on';
    public const RENEWAL_OFF = 'off';
    public const RENEWAL_UNTOUCHED = 'untouched';

    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
        private readonly QueueService $queue,
        private readonly HookManager $hooks,
        private readonly ?AuditLogger $audit = null,
        private readonly ?WorkspaceRenewal $renewal = null,
        private readonly ?DeletedWorkspaces $list = null,
        /** @var ?\Closure(): list<string> every table the installed plugins have described, in lower case */
        private readonly ?\Closure $described = null,
    ) {
    }

    /** After how many days no backup holds it any more, when the operator has said so. */
    public function backupDays(): ?int
    {
        return ((int) ($this->settings->getGlobal()[SettingsRegistry::WORKSPACES_BACKUP_DAYS] ?? 0)) ?: null;
    }

    /**
     * Whether owners may delete their workspaces here. Off until the operator
     * says so. 'auto' is only where people create their own (MW.13): on an
     * installation with one workspace, deleting it would delete the site.
     */
    public function isAvailable(): bool
    {
        $settings = $this->settings->getGlobal();

        return match ($settings[SettingsRegistry::WORKSPACES_SELF_DELETE] ?? 'off') {
            'on' => true,
            'auto' => ($settings[SettingsRegistry::WORKSPACES_SELF_CREATE_ENABLED] ?? 'false') === 'true',
            default => false,
        };
    }

    /** What the owner types to confirm: the handle, or the name of a workspace without one. */
    public function typed(int $tenantId): string
    {
        $row = $this->row($tenantId);

        return is_string($row['slug']) && $row['slug'] !== '' ? $row['slug'] : (string) $row['name'];
    }

    /** @return list<string> codes of {@see DeletionBlocks} */
    public function blocks(int $tenantId): array
    {
        $blocks = array_keys((new DeletionBlocks($this->db))->of($tenantId));
        try {
            if ($this->renewal?->isTheOwnersToEnd($tenantId) === true) {
                $blocks[] = DeletionBlocks::RENEWAL;
            }
        } catch (\Throwable $e) {
            // Starting asks again, and stops there when there is still no answer.
            ScrubbedErrorLog::failure('[workspace-deletion] renewal of workspace ' . $tenantId, $e);
        }

        return $blocks;
    }

    /**
     * Everything but the identity check, before a code is sent.
     *
     * @throws DeletionRefused
     */
    public function check(int $tenantId, string $typed, bool $withoutCopy): void
    {
        if (!$this->isAvailable()) {
            throw new DeletionRefused(DeletionRefused::NOT_AVAILABLE);
        }
        $this->mustBeOpen($tenantId);
        $wanted = $this->typed($tenantId);
        if ($wanted === '' || mb_strtolower(ltrim(trim($typed), '@')) !== mb_strtolower($wanted)) {
            throw new DeletionRefused(DeletionRefused::WRONG_HANDLE);
        }
        if (!$withoutCopy && !$this->hasCopy($tenantId)) {
            throw new DeletionRefused(DeletionRefused::COPY_FIRST);
        }
        $this->mustNotBeBlocked($tenantId);
    }

    /** Whether an owner downloaded a copy that is still there, so a recent one. */
    public function hasCopy(int $tenantId): bool
    {
        $exports = new WorkspaceExports($this->db);
        $copy = $exports->latest($tenantId);

        return $copy !== null && $copy['downloaded_at'] !== null && $exports->isThere($copy);
    }

    /**
     * An owner asked, and {@see self::check()} and the identity check passed.
     *
     * @param array<string, mixed> $how for the audit log
     * @return string when it will be deleted, UTC
     * @throws DeletionRefused
     */
    public function start(int $tenantId, int $profileId, array $how = []): string
    {
        return $this->close($tenantId, $profileId, $tenantId, $how);
    }

    /**
     * The operator, for a workspace nobody is in any more.
     *
     * @throws DeletionRefused
     */
    public function startAsOperator(int $tenantId, ?int $profileId): string
    {
        return $this->close($tenantId, $profileId, 0, ['by' => 'operator']);
    }

    /**
     * The operator, for one that is closing already: its days are over now. The
     * worker deletes it on its next turn, if nothing stands in the way. For one
     * whose days were over long ago, this is the word the worker waits for.
     *
     * @throws DeletionRefused
     */
    public function now(int $tenantId, ?int $profileId): string
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->db->prepare("UPDATE tenants SET deletion_purge_at = :now WHERE id = :t AND id > 0 AND lifecycle = 'closing'");
        $stmt->execute([':now' => $now, ':t' => $tenantId]);
        if ($stmt->rowCount() !== 1) {
            throw new DeletionRefused(DeletionRefused::NOT_CLOSING);
        }
        $this->record(0, $tenantId, $profileId, self::AUDIT_NOW, []);

        return $now;
    }

    /**
     * Any owner, until the deletion has begun.
     *
     * @return string one of the RENEWAL_ constants
     * @throws DeletionRefused
     */
    public function keep(int $tenantId, int $profileId): string
    {
        $renewalStopped = DeletionProgress::of($this->db, $tenantId)->renewalStopped;
        $was = $this->row($tenantId);
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "UPDATE tenants SET lifecycle = 'active', deletion_requested_at = NULL, deletion_requested_by_profile_id = NULL,
                    deletion_purge_at = NULL, deletion_progress = NULL WHERE id = :t AND lifecycle = 'closing'"
            );
            $stmt->execute([':t' => $tenantId]);
            if ($stmt->rowCount() !== 1) {
                throw new DeletionRefused(DeletionRefused::NOT_CLOSING);
            }
            $this->carryOnFromNow($tenantId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->noteKept($tenantId, $was);
        $renewal = $renewalStopped ? $this->resumeRenewal($tenantId) : self::RENEWAL_UNTOUCHED;
        $this->record($tenantId, $tenantId, $profileId, self::AUDIT_KEPT, ['renewal' => $renewal]);
        $this->hooks->dispatch(Events::WORKSPACE_DELETION_CANCELLED, ['tenant_id' => $tenantId, 'kept_by' => $profileId]);
        $this->tell($tenantId, DeletionNoticeJob::KEPT, $profileId);

        return $renewal;
    }

    /**
     * Outside the database, for a backup from the days it was closing. The
     * workspace is open again whether or not this works.
     *
     * @param array<string, mixed> $was its row before
     */
    private function noteKept(int $tenantId, array $was): void
    {
        try {
            $this->list?->addKept($tenantId, (string) $was['created_at'], (string) $was['deletion_requested_at']);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-deletion] noting that workspace ' . $tenantId . ' was kept', $e);
            $this->record(0, $tenantId, null, self::AUDIT_NOT_NOTED, []);
        }
    }

    /** @param array<string, mixed> $how */
    private function close(int $tenantId, ?int $profileId, int $auditIn, array $how): string
    {
        $this->mustBeOpen($tenantId);
        $this->mustNotBeBlocked($tenantId);
        // First, because it can fail, and then nothing has changed.
        $progress = new DeletionProgress();
        $progress->renewalStopped = $this->stopRenewal($tenantId);

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $until = $now->modify('+' . self::DAYS . ' days')->format('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            "UPDATE tenants SET lifecycle = 'closing', deletion_requested_at = :now, deletion_requested_by_profile_id = :p, deletion_purge_at = :until
              WHERE id = :t AND id > 0 AND lifecycle = 'active'"
        );
        $stmt->execute([':now' => $now->format('Y-m-d H:i:s'), ':p' => $profileId, ':until' => $until, ':t' => $tenantId]);
        if ($stmt->rowCount() !== 1) {
            // Another owner was a moment faster, and their request stands.
            throw new DeletionRefused(DeletionRefused::ALREADY_CLOSING);
        }
        $progress->waitsFor($this->tablesNobodyDescribed($tenantId), true);
        $progress->save($this->db, $tenantId);

        $this->record($auditIn, $tenantId, $profileId, self::AUDIT_REQUESTED, $how + ['purge_at' => $until]);
        $this->hooks->dispatch(Events::WORKSPACE_DELETION_SCHEDULED, ['tenant_id' => $tenantId, 'requested_by' => $profileId, 'purge_at' => $until]);
        $this->tell($tenantId, DeletionNoticeJob::SCHEDULED, $profileId);

        return $until;
    }

    /**
     * It closes all the same: the operator has 14 days to see to them, and
     * {@see WorkspacePurge::lookAhead()} looks again every hour.
     *
     * @return list<DeletionWait>
     */
    private function tablesNobodyDescribed(int $tenantId): array
    {
        try {
            return $this->described === null ? [] : (new PurgeTables($this->db))->nobodyDescribed($tenantId, ($this->described)());
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-deletion] the tables of workspace ' . $tenantId, $e);

            return [];
        }
    }

    private function mustBeOpen(int $tenantId): void
    {
        if ($this->row($tenantId)['lifecycle'] !== WorkspaceLifecycle::ACTIVE) {
            throw new DeletionRefused(DeletionRefused::ALREADY_CLOSING);
        }
    }

    private function mustNotBeBlocked(int $tenantId): void
    {
        $blocks = $this->blocks($tenantId);
        if ($blocks !== []) {
            throw new DeletionRefused(DeletionRefused::BLOCKED, $blocks);
        }
    }

    /** @throws DeletionRefused when it renews and could not be stopped */
    private function stopRenewal(int $tenantId): bool
    {
        if ($this->renewal === null) {
            return false;
        }
        try {
            if ($this->renewal->canStop()) {
                // Whether or not the plan itself renews: its add-ons may.
                $this->renewal->stop($tenantId);

                return true;
            }
            if ($this->renewal->isOutOfReach($this->db, $tenantId)) {
                throw new \RuntimeException('It has a subscription, and no payment plugin is on to stop it.');
            }
            if (!$this->renewal->isTheOwnersToEnd($tenantId)) {
                return false;
            }
            throw new \RuntimeException('It renews, and the payment plugin can not stop that.');
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-deletion] stopping the renewal of workspace ' . $tenantId, $e);
            throw new DeletionRefused(DeletionRefused::BILLING);
        }
    }

    private function resumeRenewal(int $tenantId): string
    {
        try {
            if ($this->renewal?->resume($tenantId) !== true) {
                return self::RENEWAL_OFF;
            }

            // A workspace without a plan, or whose owner had cancelled it, isn't told that it renews.
            return $this->renewal->renews($tenantId) ? self::RENEWAL_ON : self::RENEWAL_UNTOUCHED;
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-deletion] renewing workspace ' . $tenantId . ' again', $e);

            return self::RENEWAL_OFF;
        }
    }

    /** Routines that were due while it was closed don't all run at once: each carries on from its next time. */
    private function carryOnFromNow(int $tenantId): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $stmt = $this->db->prepare('SELECT id, cron_expression FROM scheduled_jobs WHERE tenant_id = :t AND next_run_at <= :now');
        $stmt->execute([':t' => $tenantId, ':now' => $now->format('Y-m-d H:i:s')]);
        $move = $this->db->prepare('UPDATE scheduled_jobs SET next_run_at = :next WHERE id = :id AND tenant_id = :t');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $job) {
            try {
                $next = (new CronExpression((string) $job['cron_expression']))->nextRunAfter($now);
            } catch (\Throwable) {
                continue;
            }
            $move->execute([':next' => $next->format('Y-m-d H:i:s'), ':id' => $job['id'], ':t' => $tenantId]);
        }
    }

    /** Under the installation, so the closing workspace doesn't hold its own notice back. */
    private function tell(int $tenantId, string $what, ?int $profileId): void
    {
        try {
            $this->queue->dispatch(DeletionNoticeJob::NAME, ['workspace' => $tenantId, 'what' => $what, 'by' => $profileId], ['tenant_id' => 0]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-deletion] telling the people of workspace ' . $tenantId, $e);
        }
    }

    /** @param array<string, mixed> $metadata */
    private function record(int $in, int $tenantId, ?int $profileId, string $action, array $metadata): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $in,
            'actor_user_id' => $profileId,
            'target_type' => 'tenant',
            'target_id' => $tenantId,
            'metadata' => $metadata,
        ]);
    }

    /** @return array<string, mixed> */
    private function row(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT name, slug, created_at, lifecycle, deletion_requested_at FROM tenants WHERE id = :t');
        $stmt->execute([':t' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $tenantId > 0 ? $row : throw new DeletionRefused(DeletionRefused::NOT_AVAILABLE);
    }
}
