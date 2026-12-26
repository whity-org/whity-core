<?php

declare(strict_types=1);

namespace Whity\Core\Calendar;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Db\DbBool;

/**
 * Who let which plugin sync their calendar (SDK 1.285), and what becomes of the
 * outside events while that plugin is off.
 *
 * `$plugin` is always the slug the loader gave the plugin. Its events are the
 * ones whose reference starts with it ({@see self::prefix()}).
 */
final class OutsideSyncs
{
    public function __construct(private readonly PDO $db, private readonly ?AuditLoggerInterface $audit = null)
    {
    }

    public static function prefix(string $plugin): string
    {
        return $plugin . ':';
    }

    /**
     * Whether this person switched it on. Only a plugin that runs here asks, so
     * if it is still marked as off, its events come back first: a sync that read
     * "not switched on" right after its return would end itself.
     */
    public function on(int $tenantId, int $profileId, string $plugin): bool
    {
        $stmt = $this->db->prepare('SELECT paused FROM calendar_outside_syncs WHERE tenant_id = ? AND profile_id = ? AND plugin = ?');
        $stmt->execute([$tenantId, $profileId, $plugin]);
        // The row, not the column: PostgreSQL answers a real false, which fetchColumn() also gives for no row.
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($row) && DbBool::of($row['paused'])) {
            $this->pause($tenantId, $plugin, false);
        }

        return is_array($row);
    }

    /** The caller has made sure that the person themself asks. */
    public function switchOn(int $tenantId, int $profileId, string $plugin): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO calendar_outside_syncs (tenant_id, profile_id, plugin) VALUES (?, ?, ?)
             ON CONFLICT (tenant_id, profile_id, plugin) DO NOTHING'
        );
        $stmt->execute([$tenantId, $profileId, $plugin]);
        if ($stmt->rowCount() > 0) {
            $this->note('calendar.sync.on', $tenantId, $profileId, $plugin, [], $profileId);
        }
    }

    /** Ends it, and takes whatever outside events are left off the calendar. */
    public function switchOff(int $tenantId, int $profileId, string $plugin): void
    {
        $stmt = $this->db->prepare('DELETE FROM calendar_outside_syncs WHERE tenant_id = ? AND profile_id = ? AND plugin = ?');
        $stmt->execute([$tenantId, $profileId, $plugin]);
        $was = $stmt->rowCount() > 0;
        $prefix = self::prefix($plugin);
        $events = $this->db->prepare(
            "UPDATE calendar_events SET status = 'cancelled', updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = ? AND profile_id = ? AND kind = 'external' AND status IN ('confirmed', 'paused')
                AND SUBSTR(external_ref, 1, " . strlen($prefix) . ') = ?'
        );
        $events->execute([$tenantId, $profileId, $prefix]);
        if ($was || $events->rowCount() > 0) {
            $this->note('calendar.sync.off', $tenantId, $profileId, $plugin, ['events' => $events->rowCount()]);
        }
    }

    /**
     * Hide the outside events of plugins that are not on where they were
     * written, and bring back those of plugins that are again.
     *
     * @param \Closure(string $plugin, int $tenantId): bool $isOn
     * @return int how many plugins changed, counted once for each workspace
     */
    public function settle(\Closure $isOn, ?int $onlyTenant = null): int
    {
        $rows = $this->db->prepare('SELECT DISTINCT tenant_id, plugin, paused FROM calendar_outside_syncs' . ($onlyTenant !== null ? ' WHERE tenant_id = ?' : ''));
        $rows->execute($onlyTenant !== null ? [$onlyTenant] : []);
        $changed = 0;
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            [$tenantId, $plugin, $paused] = [(int) $row['tenant_id'], (string) $row['plugin'], DbBool::of($row['paused'])];
            if ($isOn($plugin, $tenantId) !== $paused) {
                continue;
            }
            $this->pause($tenantId, $plugin, !$paused);
            $changed++;
        }

        return $changed;
    }

    private function pause(int $tenantId, string $plugin, bool $pause): void
    {
        $prefix = self::prefix($plugin);
        // Cut off half way, the switch must still say what is left to do: it changes first when
        // the events go, and last when they come back.
        $steps = [
            function () use ($tenantId, $plugin, $pause): void {
                $stmt = $this->db->prepare('UPDATE calendar_outside_syncs SET paused = :paused WHERE tenant_id = :tenant AND plugin = :plugin');
                $stmt->bindValue(':paused', $pause, PDO::PARAM_BOOL);
                $stmt->bindValue(':tenant', $tenantId, PDO::PARAM_INT);
                $stmt->bindValue(':plugin', $plugin);
                $stmt->execute();
            },
            function () use ($tenantId, $prefix, $pause): void {
                $this->db->prepare(
                    "UPDATE calendar_events SET status = ? WHERE tenant_id = ? AND kind = 'external' AND status = ?
                        AND SUBSTR(external_ref, 1, " . strlen($prefix) . ') = ?'
                )->execute([$pause ? 'paused' : 'confirmed', $tenantId, $pause ? 'confirmed' : 'paused', $prefix]);
            },
        ];
        foreach ($pause ? $steps : array_reverse($steps) as $step) {
            $step();
        }
    }

    /**
     * One line in the activity log about a person's sync. Ids only: never what
     * an event says.
     *
     * @param array<string, int> $more
     */
    public function note(string $action, int $tenantId, int $profileId, string $plugin, array $more = [], ?int $actor = null): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId,
            'actor_user_id' => $actor,
            'target_type' => 'profile',
            'target_id' => $profileId,
            'metadata' => ['plugin' => $plugin, 'source' => 'calendar_sync'] + $more,
        ]);
    }
}
