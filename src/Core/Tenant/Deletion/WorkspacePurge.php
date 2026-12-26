<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Queue\StoppedJobWords;
use Whity\Core\Db\DbBool;
use Whity\Core\Billing\External\ResolvingBillingPortal;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\HandleRules;
use Whity\Core\Tenant\Handles;
use Whity\Core\Tenant\IndirectlyScopedTables;
use Whity\Core\Tenant\WorkspaceData;
use Whity\Core\Tenant\WorkspaceLifecycle;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\PluginInterface;
use Whity\Storage\StorageDriverFactory;
use Whity\Storage\StorageDriverInterface;

/**
 * Deletes everything one workspace has (WHIT-1368, design section 36, MW.6).
 *
 * It runs once the workspace's 14 days are over, in steps that only ever delete
 * what is still there, so it can stop anywhere and carry on:
 *
 *  1. ask: whatever may refuse does so now, while nothing has changed;
 *  2. the point of no return, in one transaction: closing to purging, sessions
 *     ended, memberships gone, and plugins delete their own rows;
 *  3. files, rows that name it from elsewhere, then every table with its id;
 *  4. look again: the real tables and the file storage, not our lists. Twice,
 *     an hour apart, for a worker that was still writing;
 *  5. the row that is left says "Deleted workspace" and holds its number.
 *
 * TOUCHING NOTHING ELSE. Every delete goes through {@see self::remove()}, which
 * names the workspace AND asks the database, in the same statement, whether
 * that workspace is purging. Workspace 0 can't be, by migration 474's trigger.
 */
final class WorkspacePurge
{
    /** Rows in one statement, so other workspaces' work goes on in between. */
    private const BATCH = 5000;

    /** How often it tries before it says something won't go. */
    private const ROUNDS = 3;

    /** So many files in a row that can't be deleted: the storage is down, and each more is only a wait. */
    private const GIVE_UP = 5;

    /** Files deleted between two notes of how many; each table notes its own. */
    private const NOTE_FILES = 20;

    /** The operator's page waits this long for the counts of all workspaces together. */
    private const COUNT_MS = 2000;

    /** Seconds between the two looks. */
    private const LOOK_AGAIN = 3600;

    private const LOCK = 0x57485753; // 'WHWS'

    /** Whoever first looks this long after the date did not wait 14 days: it is an old request that came back. */
    private const LATE = 2 * 86400;

    /** Days before the end that the owners are reminded. */
    private const REMIND_BEFORE = 3;

    /** What happens to a row of ANOTHER workspace, or a person, that names this one. */
    private const NAMED_ELSEWHERE = [
        // The name it shows is the one left on our row, "Deleted workspace".
        'chat_participants.from_tenant_id' => 'keep',
        'customer_consents.scope_tenant_id' => 'delete',
        'loy_entries.funded_by_tenant_id' => 'clear',
        'native_sign_in_codes.provider_tenant_id' => 'delete',
        'platforms.owner_tenant_id' => 'delete',
        // Clearing it would say that the person has shown they hold the address.
        'profile_emails.vouched_by_tenant_id' => 'keep',
        'referral_attributions.funded_by_tenant_id' => 'clear',
        'two_factor_recovery_requests.first_approver_tenant_id' => 'clear',
    ];

    /** A column nobody has answered for: its rows aren't touched, and the deletion waits. */
    private const WAIT = 'wait';

    /**
     * The one way a delete reaches a row it doesn't name: a foreign key that
     * deletes or clears a row of ANOTHER workspace along with its parent here.
     * These are the ones that can happen and are meant to. A row that points at
     * this workspace by any other key stops the deletion before it begins.
     */
    private const LINKS_FROM_OTHERS = [
        // While it is on the platform, a deletion waits (heldBy). Only invitations, refusals and those who left get here.
        'platform_vendors' => [
            'platform_id' => "A place on this workspace's platform goes with the platform.",
            'plan_id+platform_id' => 'Goes with that place.',
            'commission_rule_id+platform_id' => 'Goes with that place.',
        ],
        'platform_applications' => [
            'platform_id' => 'An application to the platform goes with it.',
            'form_submission_id' => 'The answers belong to the workspace of the platform, and go with it.',
        ],
        'platform_subscriptions' => [
            'platform_id' => 'What it paid the platform for ended with its place there.',
            'plan_id+platform_id' => 'Goes with that.',
        ],
        // A session follows the person from workspace to workspace. One that is in this workspace ends.
        'push_subscriptions' => ['session_id' => 'The browser is signed out, so it gets no more notifications until the next sign-in.'],
        'remote_pairings' => ['session_id' => 'The phone is signed out, so it is paired again after the next sign-in.'],
    ];

    private readonly PurgeTables $tables;
    private readonly DeletedWorkspaces $deleted;
    private ?float $until = null;

    /**
     * @param StorageDriverInterface                         $files     The INSTALLATION's storage. A workspace's own bucket is the customer's.
     * @param \Closure(): list<string>                       $described Every table the installed plugins have described, in lower case.
     * @param ?\Closure(int, PurgeResult): void              $alert     Tells the operator that a deletion waits or is stuck, once for each reason.
     * @param int                                            $lookAgain Seconds between the two looks.
     */
    public function __construct(
        private readonly PDO $db,
        private readonly StorageDriverInterface $files,
        private readonly \Closure $described,
        private readonly HookManager $hooks,
        private readonly ?AuditLogger $audit = null,
        private readonly ?\Closure $alert = null,
        private readonly int $lookAgain = self::LOOK_AGAIN,
        private readonly ?DeletionNotifier $notifier = null,
        private readonly ?WorkspaceRenewal $renewal = null,
    ) {
        $this->tables = new PurgeTables($db);
        $this->deleted = new DeletedWorkspaces($files);
    }

    /**
     * As the worker and `whity-cli` run it.
     *
     * @param \Closure(): iterable<PluginInterface> $plugins every plugin the installation has loaded
     * @param ?\Closure(int, PurgeResult): void     $alert
     */
    public static function forInstallation(PDO $db, HookManager $hooks, \Closure $plugins, ?AuditLogger $audit = null, ?\Closure $alert = null, int $lookAgain = self::LOOK_AGAIN, ?DeletionNotifier $notifier = null): self
    {
        // Not the forgiving `fromSettingsOrLocal()`: a storage that is set up
        // wrongly must stop a deletion, not look empty.
        $files = StorageDriverFactory::fromSettings(
            new SettingsService(new GlobalSettingsRepository($db), new TenantSettingsRepository($db)),
            $_ENV,
            getenv('STORAGE_ROOT') ?: dirname(__DIR__, 4) . '/storage',
        );

        return new self($db, $files, static fn (): array => PurgeTables::describedBy($plugins()), $hooks, $audit, $alert, $lookAgain, $notifier, new WorkspaceRenewal(ResolvingBillingPortal::outsideTheApp($plugins())));
    }

    /** @return list<int> the workspaces whose time has come, and those begun */
    public function due(): array
    {
        $stmt = $this->db->prepare(
            "SELECT id FROM tenants WHERE id > 0 AND (lifecycle = 'purging' OR (lifecycle = 'closing' AND deletion_purge_at <= :now)) ORDER BY id"
        );
        $stmt->execute([':now' => gmdate('Y-m-d H:i:s')]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Take one workspace as far as it goes.
     *
     * @param ?int $seconds Stop after about this long; the next run carries on.
     * @throws PurgeRefused when this workspace may not be purged
     */
    public function run(int $tenantId, ?int $seconds = null): PurgeResult
    {
        $this->until = $seconds === null ? null : microtime(true) + $seconds;
        if (!$this->lock()) {
            return new PurgeResult(PurgeResult::WORKING, [new DeletionWait(DeletionWait::BUSY, 'Another worker is deleting a workspace.')]);
        }
        try {
            $result = $this->step($tenantId);
        } catch (PurgeRefused $e) {
            throw $e;
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-purge] workspace ' . $tenantId, $e);
            $result = $this->row($tenantId)['lifecycle'] === WorkspaceLifecycle::PURGING
                ? new PurgeResult(PurgeResult::STUCK, [new DeletionWait(DeletionWait::ERROR, 'It stopped with an error. The details are in the log.')])
                : new PurgeResult(PurgeResult::HELD, [new DeletionWait(DeletionWait::ERROR, 'It could not begin because of an error. Nothing was deleted. The details are in the log.')]);
        } finally {
            $this->unlock();
        }
        $this->say($tenantId, $result);

        return $result;
    }

    /**
     * After a restore: the workspaces that were deleted and are back. The same
     * workspace, not one that has only been given the same number since.
     *
     * @return list<int>
     */
    public function cameBack(): array
    {
        $back = [];
        $stmt = $this->db->prepare("SELECT created_at FROM tenants WHERE id = :t AND lifecycle <> 'deleted'");
        foreach ($this->deleted->all() as $entry) {
            $stmt->execute([':t' => $entry['workspace']]);
            if ($entry['workspace'] > 0 && $stmt->fetchColumn() === $entry['created_at']) {
                $back[] = $entry['workspace'];
            }
        }

        return array_values(array_unique($back));
    }

    /**
     * After a restore: workspaces that are closing by a request an owner has
     * taken back since. They stay closed until an owner keeps them again.
     *
     * @return list<int>
     */
    public function keptBefore(): array
    {
        $stmt = $this->db->query("SELECT id, created_at, deletion_requested_at FROM tenants WHERE id > 0 AND lifecycle = 'closing' ORDER BY id");
        $kept = array_filter(
            $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC),
            fn (array $row): bool => $this->deleted->wasKept((int) $row['id'], (string) $row['created_at'], (string) $row['deletion_requested_at']),
        );

        return array_values(array_map(static fn (array $row): int => (int) $row['id'], $kept));
    }

    /** Close a workspace that came back, with its 14 days already over. */
    public function closeAgain(int $tenantId): void
    {
        if (!in_array($tenantId, $this->cameBack(), true)) {
            throw new PurgeRefused('This workspace is not on the list of deleted ones.');
        }
        // A request of its own, so that it isn't taken for an older one an owner took back.
        $this->db->prepare("UPDATE tenants SET lifecycle = 'closing', deletion_requested_at = :now, deletion_purge_at = :at WHERE id = :t AND lifecycle IN ('active', 'closing')")
            ->execute([':now' => gmdate('Y-m-d H:i:s'), ':at' => gmdate('Y-m-d H:i:s', time() - 60), ':t' => $tenantId]);
    }

    private function step(int $tenantId): PurgeResult
    {
        $row = $this->row($tenantId);
        if ($row['lifecycle'] === WorkspaceLifecycle::CLOSING) {
            if ($row['deletion_purge_at'] === null || (string) $row['deletion_purge_at'] > gmdate('Y-m-d H:i:s')) {
                throw new PurgeRefused('This workspace can still be kept: its date has not come.');
            }
            $progress = DeletionProgress::of($this->db, $tenantId);
            if ($progress->lookedAt === null) {
                $progress->lookedAt = time();
                $progress->save($this->db, $tenantId);
            }
            $held = $this->heldBy($tenantId);
            if ($held !== []) {
                return new PurgeResult(PurgeResult::HELD, $held);
            }
            try {
                $this->begin($tenantId);
            } catch (HookVetoException $e) {
                return new PurgeResult(PurgeResult::HELD, [new DeletionWait(DeletionWait::PLUGIN, 'A plugin asks to wait: ' . $e->reason(), [$e->reason()])]);
            }
        } elseif ($row['lifecycle'] !== WorkspaceLifecycle::PURGING) {
            throw new PurgeRefused('Only a workspace that is closing can be deleted.');
        }

        // Kept outside the database, in case a backup from before today is restored.
        $this->deleted->add($tenantId, (string) $row['created_at']);

        return $this->finish($tenantId);
    }

    /**
     * What stands in the way, asked before anything changes.
     *
     * @return list<DeletionWait>
     */
    public function heldBy(int $tenantId): array
    {
        $held = $this->heldByItsAge($tenantId);
        $held = [...$held, ...$this->tables->nobodyDescribed($tenantId, ($this->described)())];
        foreach ($this->tables->namedElsewhere() as [$table, $column]) {
            if (self::answerFor($table, $column) === self::WAIT && ($count = $this->tables->countOfOthers($table, $column, $tenantId)) > 0) {
                $held[] = new DeletionWait(DeletionWait::LINKED, "{$count} rows in {$table} name this workspace in {$column}, and nobody has said what happens to them.", ["{$table}.{$column} ({$count})"]);
            }
        }
        foreach (array_diff_key($this->tables->pointingAt($tenantId), self::linksFromOthers()) as $key => $count) {
            $held[] = new DeletionWait(DeletionWait::LINKED, "{$count} rows of another workspace belong to rows of this one ({$key}), and would go or change with it.", ["{$key} ({$count})"]);
        }
        foreach ((new DeletionBlocks($this->db))->of($tenantId) as $code => $says) {
            $held[] = new DeletionWait($code, $says);
        }
        $held = [...$held, ...$this->heldByItsSubscription($tenantId)];
        try {
            $this->filesOf($tenantId);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-purge] files of workspace ' . $tenantId, $e);
            $held[] = new DeletionWait(DeletionWait::STORAGE, 'The file storage does not answer.');
        }

        return $held;
    }

    /**
     * Asked once more: an owner may have turned renewal back on at the payment
     * provider since it closed. A payment plugin that can stop renewals ends
     * the subscription itself, or refuses, on `tenant.deleting`.
     *
     * @return list<DeletionWait>
     */
    private function heldByItsSubscription(int $tenantId): array
    {
        if ($this->row($tenantId)['lifecycle'] !== WorkspaceLifecycle::CLOSING) {
            return [];
        }
        try {
            // One that Whity stopped when it closed ends by itself.
            if ($this->renewal?->isOutOfReach($this->db, $tenantId) === true && !DeletionProgress::of($this->db, $tenantId)->renewalStopped) {
                return [new DeletionWait(DeletionWait::SUBSCRIPTION, 'It has a subscription, and no payment plugin is on that could say whether it would be charged again.')];
            }

            return $this->renewal?->isTheOwnersToEnd($tenantId) === true
                ? [new DeletionWait(DeletionBlocks::RENEWAL, 'Something it pays for would be charged again. An owner ends it at the payment provider first.')]
                : [];
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-purge] renewal of workspace ' . $tenantId, $e);

            return [new DeletionWait(DeletionWait::PAYMENT_SERVICE, 'The payment service does not answer.')];
        }
    }

    /**
     * Restoring a backup brings old requests back, and by then their date is
     * over: without this, a workspace its owner kept would be deleted at once.
     *
     * @return list<DeletionWait>
     */
    private function heldByItsAge(int $tenantId): array
    {
        $row = $this->row($tenantId);
        if ($row['lifecycle'] !== WorkspaceLifecycle::CLOSING) {
            return [];
        }
        try {
            if ($this->deleted->wasKept($tenantId, (string) $row['created_at'], (string) $row['deletion_requested_at'])) {
                return [new DeletionWait(DeletionWait::KEPT, 'An owner kept this workspace, and a restored backup has brought the old request back. It is not deleted. An owner opens it again with "Keep the workspace" in My workspaces.')];
            }
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-purge] the kept workspaces, for workspace ' . $tenantId, $e);

            return [new DeletionWait(DeletionWait::STORAGE, 'Whether an owner kept this workspace can not be read from the file storage.')];
        }
        $looked = DeletionProgress::of($this->db, $tenantId)->lookedAt ?? time();
        $late = $row['deletion_purge_at'] === null ? 0 : $looked - (int) strtotime($row['deletion_purge_at'] . ' UTC');

        return $late <= self::LATE ? [] : [
            new DeletionWait(DeletionWait::LATE, 'Its date had passed ' . intdiv($late, 86400) . ' days before anybody looked, as after a restored backup or a worker that stood still. If it should still go, delete it again on the Tenants page.'),
        ];
    }

    /**
     * What a purge would delete, for `--dry-run`. Reads only.
     *
     * @return array{rows: array<string, int>, kept: array<string, int>, files: int}
     */
    public function preview(int $tenantId): array
    {
        $this->row($tenantId);
        $rows = [];
        $kept = [];
        foreach ($this->tables->withTenantId() as $table) {
            $count = $this->tables->count($table, 'tenant_id', $tenantId);
            if ($count > 0) {
                isset(WorkspaceData::kept()[$table]) ? $kept[$table] = $count : $rows[$table] = $count;
            }
        }
        foreach ($this->tables->namedElsewhere() as [$table, $column]) {
            $count = $this->tables->count($table, $column, $tenantId);
            if ($count > 0) {
                $what = "{$table}.{$column}";
                in_array(self::answerFor($table, $column), ['delete', 'clear'], true) ? $rows[$what] = $count : $kept[$what] = $count;
            }
        }

        return ['rows' => $rows, 'kept' => $kept, 'files' => count($this->filesOf($tenantId))];
    }

    /**
     * For the operator, when the job was cut off (WHIT-2033): of each workspace
     * whose turn it is, what is deleted and what is left. Reads only, and
     * within a few seconds however large they are: what can't be counted by then
     * is null, and the files are as the deletion itself noted them.
     *
     * @return list<array{name: string, begun: bool, rows: int, files: int, rows_left: ?int, files_left: ?int}>
     */
    public function soFar(int $milliseconds = self::COUNT_MS): array
    {
        $out = [];
        $until = microtime(true) + $milliseconds / 1000;
        foreach ($this->due() as $tenantId) {
            $row = $this->row($tenantId);
            $progress = DeletionProgress::of($this->db, $tenantId);
            $begun = $row['lifecycle'] === WorkspaceLifecycle::PURGING;
            $out[] = [
                'name' => (string) $row['name'],
                'begun' => $begun,
                'rows' => array_sum($progress->rows),
                'files' => $progress->files,
                // Before it begins nothing is counted: the line says that nothing is deleted.
                'rows_left' => $begun && count($out) < StoppedJobWords::MOST_NAMED ? $this->rowsLeft($tenantId, $until) : null,
                'files_left' => $progress->filesLeft,
            ];
        }

        return $out;
    }

    /** Null when they can't all be counted until then. */
    private function rowsLeft(int $tenantId, float $until): ?int
    {
        $postgres = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        $columns = array_map(static fn (string $table): array => [$table, 'tenant_id'], array_filter(
            $this->tables->withTenantId(),
            static fn (string $table): bool => !isset(WorkspaceData::kept()[$table]),
        ));
        foreach ($this->tables->namedElsewhere() as [$table, $column]) {
            if (in_array(self::answerFor($table, $column), ['delete', 'clear'], true)) {
                $columns[] = [$table, $column];
            }
        }
        $sum = 0;
        $this->db->beginTransaction();
        try {
            foreach ($columns as [$table, $column]) {
                $left = (int) floor(($until - microtime(true)) * 1000);
                if ($left <= 0) {
                    return null;
                }
                if ($postgres) {
                    $this->db->exec("SET LOCAL statement_timeout = {$left}");
                }
                $sum += $this->tables->count($table, $column, $tenantId);
            }

            return $sum;
        } catch (\PDOException $e) {
            // 57014: the database stopped a count that took too long.
            return $e->getCode() === '57014' ? null : throw $e;
        } finally {
            $this->db->rollBack();
        }
    }

    /** From here on there is no way back, and nobody sees the workspace again. */
    private function begin(int $tenantId): void
    {
        $this->db->beginTransaction();
        try {
            $this->hooks->dispatch(Events::TENANT_DELETING, ['id' => $tenantId]);
            $progress = new DeletionProgress();
            $progress->owners = array_column((new WorkspaceOwners($this->db))->list($tenantId), 'profile_id');
            $progress->language = $this->notifier?->language($tenantId) === 'ar' ? 'ar' : 'en';
            $stmt = $this->db->prepare("UPDATE tenants SET lifecycle = 'purging' WHERE id = :t AND lifecycle = 'closing'");
            $stmt->execute([':t' => $tenantId]);
            if ($stmt->rowCount() !== 1) {
                throw new PurgeRefused('This workspace was kept a moment ago.');
            }
            $progress->save($this->db, $tenantId);
            $this->endSessions($tenantId);
            $this->remove('memberships', 'tenant_id', $tenantId, true);
            $this->hooks->dispatch(Events::TENANT_DELETED, ['id' => $tenantId]);
            // In the same transaction, so a worker that is gone right after leaves no deletion nobody can look up.
            $this->audit?->record('workspace.purge_started', $this->about($tenantId));
            $this->commitWhole();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * The activity log and plugins' listeners keep their own failures to themselves. In PostgreSQL
     * such a failure has ended the transaction all the same, and its COMMIT then rolls everything
     * back without an error. Asking once more brings that out, so the step stops instead of going
     * on as if it had been kept.
     */
    private function commitWhole(): void
    {
        $this->db->prepare('SELECT 1')->execute();
        $this->db->commit();
    }

    /** A token somebody still holds must not work once its session's row is gone (#2584). */
    private function endSessions(int $tenantId): void
    {
        $sessions = $this->db->prepare('SELECT access_jti, refresh_jti, expires_at FROM sessions WHERE tenant_id = :t AND revoked_at IS NULL');
        $sessions->execute([':t' => $tenantId]);
        $revoke = $this->db->prepare('INSERT INTO revoked_tokens (jti, expires_at) VALUES (:jti, :until) ON CONFLICT (jti) DO NOTHING');
        foreach ($sessions->fetchAll(PDO::FETCH_ASSOC) as $session) {
            foreach (['access_jti', 'refresh_jti'] as $which) {
                if (is_string($session[$which]) && $session[$which] !== '') {
                    $revoke->execute([':jti' => $session[$which], ':until' => $session['expires_at'] ?? gmdate('Y-m-d H:i:s', time() + 86400)]);
                }
            }
        }
        $this->remove('sessions', 'tenant_id', $tenantId, true);
    }

    private function finish(int $tenantId): PurgeResult
    {
        $progress = DeletionProgress::of($this->db, $tenantId);
        if (!$this->tellCustomers($tenantId, $progress)) {
            return new PurgeResult(PurgeResult::WORKING);
        }
        $left = $this->left($tenantId);
        for ($round = 0; $left !== [] && $round < self::ROUNDS; $round++) {
            $progress->cleanAt = null;
            $failed = $this->empty($tenantId, $progress);
            $progress->save($this->db, $tenantId);
            if ($failed === null) {
                return new PurgeResult(PurgeResult::WORKING);
            }
            $left = [...$this->left($tenantId), ...$failed];
        }
        if ($left !== []) {
            return new PurgeResult(PurgeResult::STUCK, $left);
        }
        if ($progress->cleanAt === null) {
            $progress->cleanAt = time();
            $progress->save($this->db, $tenantId);
        }
        if (time() - $progress->cleanAt < $this->lookAgain) {
            return new PurgeResult(PurgeResult::CHECKING);
        }
        $this->leaveTombstone($tenantId, $progress);

        return new PurgeResult(PurgeResult::DELETED);
    }

    /** Those with a booking to come, while it still says when and to whom. */
    private function tellCustomers(int $tenantId, DeletionProgress $progress): bool
    {
        while (($next = $this->notifier?->nextCustomer($tenantId, $progress->told)) !== null) {
            // Noted before it is sent: rather one email too few than the same one twice.
            $progress->told = $next['id'];
            $progress->save($this->db, $tenantId);
            ($next['send'])();
            if ($this->timeIsUp()) {
                return false;
            }
        }

        return true;
    }

    /** The owners of a workspace that has three days left, once. */
    public function remind(): int
    {
        if ($this->notifier === null) {
            return 0;
        }
        $stmt = $this->db->prepare("SELECT id FROM tenants WHERE id > 0 AND lifecycle = 'closing' AND deletion_purge_at > :now AND deletion_purge_at <= :soon ORDER BY id");
        $stmt->execute([':now' => gmdate('Y-m-d H:i:s'), ':soon' => gmdate('Y-m-d H:i:s', time() + self::REMIND_BEFORE * 86400)]);
        $told = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $progress = DeletionProgress::of($this->db, (int) $id);
            if (!$progress->reminded) {
                $progress->reminded = true;
                $progress->save($this->db, (int) $id);
                $this->notifier->reminder((int) $id);
                $told++;
            }
        }

        return $told;
    }

    /**
     * For those whose 14 days are not over: tables they would wait for then, so
     * the operator has the days to see to them.
     */
    public function lookAhead(): void
    {
        $stmt = $this->db->prepare("SELECT id FROM tenants WHERE id > 0 AND lifecycle = 'closing' AND deletion_purge_at > :now ORDER BY id");
        $stmt->execute([':now' => gmdate('Y-m-d H:i:s')]);
        $described = null;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $described ??= ($this->described)();
                $progress = DeletionProgress::of($this->db, (int) $id);
                if ($progress->waitsFor($this->tables->nobodyDescribed((int) $id, $described), true)) {
                    $progress->save($this->db, (int) $id);
                }
            } catch (\Throwable $e) {
                // Only a warning ahead of time: it never holds up the deletions that are due.
                ScrubbedErrorLog::failure('[workspace-purge] looking ahead for workspace ' . $id, $e);
            }
        }
    }

    /**
     * Delete what is still there. A file or a table that refuses doesn't keep
     * the rest; the workspace isn't deleted until it is gone too.
     *
     * @return ?list<DeletionWait> what refused to go; null when the time is up
     */
    private function empty(int $tenantId, DeletionProgress $progress): ?array
    {
        $failed = [];
        $stuck = [];
        $inARow = 0;
        $files = $this->filesOf($tenantId);
        // Kept for whoever asks how far it is: listing them all again takes long.
        $left = count($files);
        $progress->filesLeft = $left;
        $progress->save($this->db, $tenantId);
        foreach ($files as $key) {
            try {
                $this->files->delete($key);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure("[workspace-purge] a file of workspace {$tenantId}", $e);
                $stuck[] = $key;
                $failed = [new DeletionWait(DeletionWait::FILES, "Files can't be deleted from the file storage.", $stuck)];
                if (++$inARow === self::GIVE_UP || $this->timeIsUp()) {
                    break;
                }
                continue;
            }
            $inARow = 0;
            $progress->files++;
            $progress->filesLeft = --$left;
            if ($progress->files % self::NOTE_FILES === 0) {
                $progress->save($this->db, $tenantId);
            }
            if ($this->timeIsUp()) {
                return null;
            }
        }

        $steps = [];
        foreach ($this->tables->namedElsewhere() as [$table, $column]) {
            $steps[] = [$table, $column, self::answerFor($table, $column)];
        }
        foreach ($this->tables->toEmpty() as $table) {
            $steps[] = [$table, 'tenant_id', 'delete'];
        }
        foreach ($steps as [$table, $column, $do]) {
            try {
                $gone = match ($do) {
                    'keep', self::WAIT => 0,
                    'clear' => $this->noted($table, $tenantId, $progress, fn (): int => $this->clear($table, $column, $tenantId)),
                    default => $this->remove($table, $column, $tenantId, progress: $progress),
                };
            } catch (\PDOException $e) {
                // Another round may do: what held it may go in this one.
                ScrubbedErrorLog::failure("[workspace-purge] {$table} of workspace {$tenantId}", $e);
                $failed[] = new DeletionWait(DeletionWait::ROWS, "The rows in {$table} can't be deleted.", [$table]);
                continue;
            }
            // Only once something went, so every run gets further.
            if ($gone > 0 && $this->timeIsUp()) {
                return null;
            }
        }
        return $failed;
    }

    /**
     * What is still there, from the database and the storage themselves.
     *
     * @return list<DeletionWait>
     */
    private function left(int $tenantId): array
    {
        $left = [];
        foreach (array_diff($this->tables->withTenantId(), array_keys(WorkspaceData::kept())) as $table) {
            if (($count = $this->tables->count($table, 'tenant_id', $tenantId)) > 0) {
                $left[] = new DeletionWait(DeletionWait::ROWS, "{$count} rows in {$table}", ["{$table} ({$count})"]);
            }
        }
        foreach ($this->tables->namedElsewhere() as [$table, $column]) {
            $count = match (self::answerFor($table, $column)) {
                'keep' => 0,
                self::WAIT => $this->tables->countOfOthers($table, $column, $tenantId),
                default => $this->tables->count($table, $column, $tenantId),
            };
            if ($count > 0) {
                $left[] = new DeletionWait(DeletionWait::ROWS, "{$count} rows in {$table} ({$column})", ["{$table}.{$column} ({$count})"]);
            }
        }
        foreach (array_keys(IndirectlyScopedTables::through()) as $table) {
            $owner = IndirectlyScopedTables::ownerSql($table);
            if ($owner === null || isset(WorkspaceData::kept()[$table])) {
                continue;
            }
            $stmt = $this->db->prepare('SELECT COUNT(*) FROM ' . PurgeTables::name($table) . " t WHERE {$owner} = :t");
            $stmt->execute([':t' => $tenantId]);
            if (($count = (int) $stmt->fetchColumn()) > 0) {
                $left[] = new DeletionWait(DeletionWait::ROWS, "{$count} rows in {$table}", ["{$table} ({$count})"]);
            }
        }
        if (($count = count($this->filesOf($tenantId))) > 0) {
            $left[] = new DeletionWait(DeletionWait::FILES, "{$count} files");
        }

        return $left;
    }

    /** @return array<string, string> `child.column` as in {@see PurgeTables::linksBetweenWorkspaces()} => what is meant to happen */
    public static function linksFromOthers(): array
    {
        $out = [];
        foreach (self::LINKS_FROM_OTHERS as $table => $columns) {
            foreach ($columns as $column => $says) {
                $out["{$table}.{$column}"] = $says;
            }
        }

        return $out;
    }

    /** The one place that says what happens to a column that names a workspace: delete, clear, keep or wait. */
    private static function answerFor(string $table, string $column): string
    {
        return self::NAMED_ELSEWHERE["{$table}.{$column}"] ?? self::WAIT;
    }

    /**
     * THE delete. It names the workspace, and the database checks in the same
     * statement that it is being purged; for any other it deletes nothing.
     */
    private function remove(string $table, string $column, int $tenantId, bool $atOnce = false, ?DeletionProgress $progress = null): int
    {
        $name = PurgeTables::name($table);
        $its = PurgeTables::name($column) . " = {$tenantId} AND {$tenantId} > 0
            AND EXISTS (SELECT 1 FROM tenants purged WHERE purged.id = {$tenantId} AND purged.lifecycle = 'purging')";
        if ($atOnce || $this->tables->pointsAtItself($table)) {
            return $this->noted($table, $tenantId, $progress, fn (): int => (int) $this->db->exec("DELETE FROM {$name} WHERE {$its}"));
        }
        $some = $this->tables->isPostgres()
            ? "ctid = ANY(ARRAY(SELECT ctid FROM {$name} WHERE {$its} LIMIT " . self::BATCH . '))'
            : "rowid IN (SELECT rowid FROM {$name} WHERE {$its} LIMIT " . self::BATCH . ')';
        $gone = 0;
        do {
            $now = $this->noted($table, $tenantId, $progress, fn (): int => (int) $this->db->exec("DELETE FROM {$name} WHERE {$some} AND {$its}"));
            $gone += $now;
        } while ($now > 0 && !$this->timeIsUp());

        return $gone;
    }

    /**
     * Change some rows and note how many, both or neither: when the worker is
     * gone in the middle, the note still says what is deleted (WHIT-2033).
     *
     * @param \Closure(): int $change
     */
    private function noted(string $table, int $tenantId, ?DeletionProgress $progress, \Closure $change): int
    {
        if ($progress === null) {
            return $change();
        }
        $before = $progress->rows;
        $this->db->beginTransaction();
        try {
            $gone = $change();
            if ($gone > 0) {
                $progress->rows[$table] = ($progress->rows[$table] ?? 0) + $gone;
                $progress->save($this->db, $tenantId);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $progress->rows = $before;
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $gone;
    }

    /** The other workspace keeps its row and loses the link. */
    private function clear(string $table, string $column, int $tenantId): int
    {
        $column = PurgeTables::name($column);

        return (int) $this->db->exec('UPDATE ' . PurgeTables::name($table) . " SET {$column} = NULL WHERE {$column} = {$tenantId} AND {$tenantId} > 0
            AND EXISTS (SELECT 1 FROM tenants purged WHERE purged.id = {$tenantId} AND purged.lifecycle = 'purging')");
    }

    /** @return list<string> */
    private function filesOf(int $tenantId): array
    {
        // With its closing slash, so workspace 4 never means 42.
        $prefix = "tenants/{$tenantId}/";
        $keys = $this->files->list($prefix);
        foreach ($keys as $key) {
            if (!str_starts_with($key, $prefix) || str_contains($key, '..')) {
                throw new \UnexpectedValueException('The storage listed a file outside ' . $prefix);
            }
        }

        return $keys;
    }

    private function leaveTombstone(int $tenantId, DeletionProgress $progress): void
    {
        $row = $this->row($tenantId);
        $was = (string) $row['name'];
        $handle = is_string($row['slug']) && $row['slug'] !== '' ? $row['slug'] : null;
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->db->beginTransaction();
        try {
            // What was sold stays; what the workspace called it doesn't.
            $this->db->prepare('UPDATE licensed_devices SET label = NULL WHERE tenant_id = :t AND label IS NOT NULL')->execute([':t' => $tenantId]);
            $name = "Deleted workspace {$tenantId}";
            $taken = $this->db->prepare('SELECT 1 FROM tenants WHERE name = :n AND id <> :t');
            $taken->execute([':n' => $name, ':t' => $tenantId]);
            if ($taken->fetchColumn() !== false) {
                $name .= ' ' . bin2hex(random_bytes(4));
            }
            $this->db->prepare("UPDATE tenants SET lifecycle = 'deleted', name = :n, name_language = 'en', slug = NULL, branding_host = NULL,
                deletion_progress = NULL WHERE id = :t AND lifecycle = 'purging'")->execute([':n' => $name, ':t' => $tenantId]);
            if ($handle !== null && !HandleRules::isGenerated($handle)) {
                $this->db->prepare(
                    'INSERT INTO tenant_handle_history (tenant_id, handle, changed_at, changed_by_profile_id, held_until, source)
                     VALUES (:t, :h, :at, NULL, :until, :src)'
                )->execute([
                    ':t' => $tenantId,
                    ':h' => $handle,
                    ':at' => $now->format('Y-m-d H:i:s'),
                    ':until' => $now->modify('+' . Handles::HOLD_DAYS . ' days')->format('Y-m-d H:i:s'),
                    ':src' => Handles::SOURCE_OPERATOR,
                ]);
            }
            // Rows of the same transaction: once it is deleted, nothing comes back to say so.
            $this->audit?->record('workspace.deleted', $this->about($tenantId, ['files' => $progress->files, 'rows' => $progress->rows]));
            // The number only: there is nothing else left to say.
            $this->hooks->dispatchAsync(Events::TENANT_DELETED_ASYNC, ['id' => $tenantId]);
            $this->commitWhole();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        $this->notifier?->deleted($progress->owners, $was, $progress->language);
    }

    /** Old handles of deleted workspaces are free again after their 90 days. */
    public function forgetOldHandles(): int
    {
        // @tenant-guard-ignore: the installation frees the old handles of every workspace that is already deleted, and of no other.
        $stmt = $this->db->prepare("DELETE FROM tenant_handle_history WHERE held_until < :now
            AND EXISTS (SELECT 1 FROM tenants gone WHERE gone.id = tenant_handle_history.tenant_id AND gone.lifecycle = 'deleted')");
        $stmt->execute([':now' => gmdate('Y-m-d H:i:s')]);

        return $stmt->rowCount();
    }

    /** Tell the operator once about each new reason, not every hour. */
    private function say(int $tenantId, PurgeResult $result): void
    {
        if ($result->state === PurgeResult::DELETED) {
            return;
        }
        $waits = in_array($result->state, [PurgeResult::HELD, PurgeResult::STUCK], true);
        $progress = DeletionProgress::of($this->db, $tenantId);
        $says = $waits ? hash('sha256', $result->state . implode('|', $result->reasons)) : null;
        $changed = $progress->waitsFor($waits ? $result->reasons : []);
        if ($says === $progress->said) {
            if ($changed) {
                $progress->save($this->db, $tenantId);
            }

            return;
        }
        $progress->said = $says;
        $progress->save($this->db, $tenantId);
        if ($waits) {
            $this->audit?->record('workspace.purge_waiting', $this->about($tenantId, ['state' => $result->state, 'reasons' => array_map(static fn (DeletionWait $r): string => (string) $r, $result->reasons)]));
            if ($this->alert !== null) {
                ($this->alert)($tenantId, $result);
            }
        }
    }

    /**
     * In the operator's own log: the workspace's has nobody left to read it.
     *
     * @param array<string, mixed> $metadata
     * @return array{tenant_id: int, target_type: string, target_id: int, metadata: array<string, mixed>}
     */
    private function about(int $tenantId, array $metadata = []): array
    {
        return ['tenant_id' => 0, 'target_type' => 'tenant', 'target_id' => $tenantId, 'metadata' => $metadata];
    }

    /** @return array<string, mixed> */
    private function row(int $tenantId): array
    {
        if ($tenantId <= 0) {
            throw new PurgeRefused('The System workspace holds the installation and is never deleted.');
        }
        $stmt = $this->db->prepare('SELECT name, slug, created_at, lifecycle, deletion_requested_at, deletion_purge_at FROM tenants WHERE id = :t');
        $stmt->execute([':t' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : throw new PurgeRefused('There is no such workspace.');
    }

    private function timeIsUp(): bool
    {
        return $this->until !== null && microtime(true) >= $this->until;
    }

    /** One workspace at a time, on the whole installation. PostgreSQL lets go when the connection ends. */
    private function lock(): bool
    {
        if (!$this->tables->isPostgres()) {
            return true;
        }
        $stmt = $this->db->query('SELECT pg_try_advisory_lock(' . self::LOCK . ')');

        return $stmt !== false && DbBool::of($stmt->fetchColumn());
    }

    private function unlock(): void
    {
        if ($this->tables->isPostgres()) {
            $this->db->query('SELECT pg_advisory_unlock(' . self::LOCK . ')');
        }
    }
}
