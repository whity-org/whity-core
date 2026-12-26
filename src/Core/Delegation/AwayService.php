<?php

declare(strict_types=1);

namespace Whity\Core\Delegation;

use PDO;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\i18n\WorkspaceTimeZone;

/**
 * "I'm away" (OR.1, `TplAway`): while a person is away, someone they trust
 * decides for them.
 *
 * A person sets it from their own account: the day it starts, the day they are
 * back, who decides for them, and what goes to that person:
 *  - `flows`: approvals in flows (purchases, leave, expense claims);
 *  - `proposals`: their agents' proposals;
 *  - `documents`: documents to sign;
 *  - `plugins`: a plugin's own approvals, which plugins read through the
 *    SDK's {@see \Whity\Sdk\Delegation\Away} (SDK 1.120, WHIT-1210).
 * A message tells people who write to them. Coming back early ends it at once.
 *
 * It is in force from the start day up to (not including) the day they are
 * back, by the calendar where the workspace is ({@see dayIn()}). Whatever the delegate decides is recorded as theirs, on the away
 * person's behalf; anything above what the delegate may approve still waits
 * for the person (the callers check the delegate's own permissions).
 *
 * One open period per person: setting a new one replaces the one before.
 */
final class AwayService
{
    public const FLOWS = 'flows';
    public const PROPOSALS = 'proposals';
    public const DOCUMENTS = 'documents';
    public const PLUGINS = 'plugins';
    public const COVERS = [self::FLOWS, self::PROPOSALS, self::DOCUMENTS, self::PLUGINS];

    public const STARTING = 'starting';
    public const IN_FORCE = 'in_force';
    public const ENDED = 'ended';

    /** Longest an away period may run, in days. */
    public const MAX_DAYS = 366;

    public function __construct(private readonly PDO $db)
    {
    }

    /** Which day it is where the workspace is (WHIT-2104): "away from Sunday" starts at its own midnight. */
    public function dayIn(int $tenantId, ?int $at = null): string
    {
        $zone = (new WorkspaceTimeZone(new SettingsService(
            new GlobalSettingsRepository($this->db),
            new TenantSettingsRepository($this->db),
        )))->name($tenantId);

        return (new \DateTimeImmutable('@' . ($at ?? time())))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d');
    }

    /**
     * The person's open period (not ended, not yet back), or null.
     *
     * @return array<string, mixed>|null
     */
    public function current(int $tenantId, int $profileId, ?string $today = null): ?array
    {
        $today ??= $this->dayIn($tenantId);
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . '
               FROM away_periods a
               JOIN profiles d ON d.id = a.delegate_profile_id
              WHERE a.tenant_id = :tenant_id AND a.profile_id = :profile_id
                AND a.ended_at IS NULL AND a.back_on > :today
              ORDER BY a.id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':today' => $today]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $this->present($row, $today) : null;
    }

    /**
     * The person's period in force on `$day` (from its start day up to, not
     * including, the day they are back; not ended), or null.
     *
     * @return array<string, mixed>|null
     */
    public function inForceOn(int $tenantId, int $profileId, string $day): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . '
               FROM away_periods a
               JOIN profiles d ON d.id = a.delegate_profile_id
              WHERE a.tenant_id = :tenant_id AND a.profile_id = :profile_id
                AND a.ended_at IS NULL AND a.starts_on <= :day AND a.back_on > :day
              ORDER BY a.id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':day' => $day]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $this->present($row, $day) : null;
    }

    /**
     * Who in the workspace is away on `$day`: when they are back and what they
     * left for people who write to them.
     *
     * @return array<int, array{back_on: string, message: string|null}> by profile id
     */
    public function inForce(int $tenantId, string $day): array
    {
        $stmt = $this->db->prepare(
            "SELECT a.profile_id, a.back_on, a.message FROM away_periods a
              WHERE a.tenant_id = :tenant_id AND a.ended_at IS NULL AND a.starts_on <= :day AND a.back_on > :day2
                AND EXISTS (SELECT 1 FROM memberships m
                             WHERE m.tenant_id = a.tenant_id AND m.profile_id = a.profile_id AND m.status = 'active' AND m.kind <> 'customer')
              ORDER BY a.id"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':day' => $day, ':day2' => $day]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['profile_id']] = [
                'back_on' => substr((string) $row['back_on'], 0, 10),
                'message' => $row['message'] !== null ? (string) $row['message'] : null,
            ];
        }

        return $out;
    }

    /**
     * Hand over: replaces any open period of the person's.
     *
     * @param list<string> $covers
     * @return array<string, mixed>|string the period, or why it was refused:
     *   'self', 'delegate', 'dates', 'covers'
     */
    public function start(
        int $tenantId,
        int $profileId,
        int $delegateProfileId,
        string $startsOn,
        string $backOn,
        array $covers,
        ?string $message,
        ?string $today = null,
    ): array|string {
        $today ??= $this->dayIn($tenantId);
        if ($delegateProfileId === $profileId) {
            return 'self';
        }
        if (!$this->isActiveStaff($tenantId, $delegateProfileId)) {
            return 'delegate';
        }
        if (!self::isDate($startsOn) || !self::isDate($backOn) || $backOn <= $startsOn || $backOn <= $today
            || (strtotime($backOn) - strtotime($startsOn)) / 86400 > self::MAX_DAYS
        ) {
            return 'dates';
        }
        $covers = array_values(array_intersect(self::COVERS, $covers));
        if ($covers === []) {
            return 'covers';
        }
        $message = $message !== null && trim($message) !== '' ? mb_substr(trim($message), 0, 500) : null;

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }
        try {
            $this->endOpen($tenantId, $profileId);
            $this->db->prepare(
                'INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers, message, created_at, updated_at)
                 VALUES (:tenant_id, :profile_id, :delegate, :starts_on, :back_on, :covers, :message, NOW(), NOW())'
            )->execute([
                ':tenant_id'  => $tenantId,
                ':profile_id' => $profileId,
                ':delegate'   => $delegateProfileId,
                ':starts_on'  => $startsOn,
                ':back_on'    => $backOn,
                ':covers'     => json_encode($covers, JSON_THROW_ON_ERROR),
                ':message'    => $message,
            ]);
            if ($ownTx) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $this->current($tenantId, $profileId, $today) ?? 'dates';
    }

    /** Back early: ends the person's open period at once. True when there was one. */
    public function end(int $tenantId, int $profileId): bool
    {
        return $this->endOpen($tenantId, $profileId) > 0;
    }

    /**
     * Who the delegate decides for today, for one kind of decision.
     *
     * #2221: only while BOTH people are still active staff here. A period can
     * run for a year; a person suspended or removed in the meantime must stop
     * having their approvals made for them, and a delegate who has gone, or
     * whose account was switched off, must stop making them, without anybody remembering to end the period.
     *
     * @return list<int> profile ids of the people away
     */
    public function coveredBy(int $tenantId, int $delegateProfileId, string $cover, ?string $today = null): array
    {
        // Asked on nearly every page. The workspace's day is read only when somebody's period
        // is near it: no zone is more than a day from UTC.
        $from = $today ?? gmdate('Y-m-d', time() + 86400);
        $until = $today ?? gmdate('Y-m-d', time() - 86400);
        $stmt = $this->db->prepare(
            "SELECT a.profile_id, a.covers, a.starts_on, a.back_on FROM away_periods a
              WHERE a.tenant_id = :tenant_id AND a.delegate_profile_id = :delegate
                AND a.ended_at IS NULL AND a.starts_on <= :today AND a.back_on > :today2
                AND EXISTS (
                    SELECT 1 FROM memberships m
                     WHERE m.tenant_id = :tenant_away AND m.profile_id = a.profile_id
                       AND m.status = 'active' AND m.kind <> 'customer'
                )
                AND EXISTS (
                    SELECT 1 FROM memberships m
                      JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                     WHERE m.tenant_id = :tenant_delegate AND m.profile_id = a.delegate_profile_id
                       AND m.status = 'active' AND m.kind <> 'customer'
                )"
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':delegate' => $delegateProfileId,
            ':today' => $from,
            ':today2' => $until,
            ':tenant_away' => $tenantId,
            ':tenant_delegate' => $tenantId,
        ]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $today ??= $this->dayIn($tenantId);
            if (substr((string) $row['starts_on'], 0, 10) <= $today && substr((string) $row['back_on'], 0, 10) > $today
                && in_array($cover, self::decodeCovers($row['covers']), true)) {
                $ids[] = (int) $row['profile_id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Whether $delegateProfileId decides $profileId's $cover today.
     */
    public function decidesFor(int $tenantId, int $delegateProfileId, int $profileId, string $cover, ?string $today = null): bool
    {
        return in_array($profileId, $this->coveredBy($tenantId, $delegateProfileId, $cover, $today), true);
    }

    /** Who decides $profileId's $cover today while they are away, or null: {@see coveredBy()} from the other side. */
    public function standInFor(int $tenantId, int $profileId, string $cover): ?int
    {
        $day = $this->dayIn($tenantId);
        $standIn = (int) ($this->inForceOn($tenantId, $profileId, $day)['delegate']['id'] ?? 0);

        return $standIn > 0 && $this->decidesFor($tenantId, $standIn, $profileId, $cover, $day) ? $standIn : null;
    }

    /**
     * Which of these people may be away: asked once for a whole page, so that who stands
     * in ({@see standInFor()}) is asked only for them.
     *
     * @param list<int> $profileIds
     * @return array<int, true>
     */
    public function maybeAway(int $tenantId, array $profileIds): array
    {
        if ($profileIds === []) {
            return [];
        }
        $ids = array_values(array_unique($profileIds));
        $stmt = $this->db->prepare(
            'SELECT DISTINCT profile_id FROM away_periods
              WHERE tenant_id = ? AND ended_at IS NULL AND starts_on <= ? AND back_on > ?
                AND profile_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
        );
        // No zone is more than a day from UTC.
        $stmt->execute([$tenantId, gmdate('Y-m-d', time() + 86400), gmdate('Y-m-d', time() - 86400), ...$ids]);

        return array_fill_keys(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * Every away period in the workspace, newest first, for the Delegations list.
     *
     * @return list<array<string, mixed>>
     */
    public function listForTenant(int $tenantId, int $limit = 100, ?string $today = null): array
    {
        $today ??= $this->dayIn($tenantId);
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ', p.display_name AS profile_name
               FROM away_periods a
               JOIN profiles d ON d.id = a.delegate_profile_id
               JOIN profiles p ON p.id = a.profile_id
              WHERE a.tenant_id = :tenant_id
              ORDER BY a.id DESC LIMIT :limit'
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', max(1, min($limit, 200)), PDO::PARAM_INT);
        $stmt->execute();

        return array_map(fn (array $row): array => $this->present($row, $today), PrivatePeople::onRecords(
            $this->db,
            array_values($stmt->fetchAll(PDO::FETCH_ASSOC)),
            $tenantId,
            ['profile_name' => 'profile_id', 'delegate_name' => 'delegate_profile_id'],
        ));
    }

    private const COLUMNS = 'a.id, a.profile_id, a.delegate_profile_id, a.starts_on, a.back_on, a.covers, a.message,
                             a.ended_at, a.created_at, d.display_name AS delegate_name';

    private function endOpen(int $tenantId, int $profileId): int
    {
        $stmt = $this->db->prepare(
            'UPDATE away_periods SET ended_at = NOW(), updated_at = NOW()
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND ended_at IS NULL'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return $stmt->rowCount();
    }

    /** Whether this person may name a stand-in: not a private person. */
    public function mayHandOver(int $tenantId, int $profileId): bool
    {
        return !PrivatePeople::includes($this->db, $profileId, $tenantId);
    }

    /**
     * #2221: an active STAFF membership, and an account that isn't switched off. A customer is never a delegate: the
     * delegate sees and acts on the absent person's internal approvals.
     */
    public function isActiveStaff(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
              WHERE m.tenant_id = :tenant_id AND m.profile_id = :profile_id AND m.status = 'active' AND m.kind <> 'customer'
              LIMIT 1"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row, string $today): array
    {
        $startsOn = substr((string) $row['starts_on'], 0, 10);
        $backOn = substr((string) $row['back_on'], 0, 10);
        $status = match (true) {
            $row['ended_at'] !== null || $backOn <= $today => self::ENDED,
            $startsOn > $today => self::STARTING,
            default => self::IN_FORCE,
        };

        return [
            'id'          => (int) $row['id'],
            'profile'     => ['id' => (int) $row['profile_id'], 'name' => isset($row['profile_name']) ? (string) $row['profile_name'] : null],
            'delegate'    => ['id' => (int) $row['delegate_profile_id'], 'name' => (string) $row['delegate_name']],
            'startsOn'    => $startsOn,
            'backOn'      => $backOn,
            'covers'      => self::decodeCovers($row['covers']),
            'message'     => $row['message'] !== null ? (string) $row['message'] : null,
            'status'      => $status,
            'endedAt'     => $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
            'createdAt'   => (string) $row['created_at'],
        ];
    }

    /** @return list<string> */
    private static function decodeCovers(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? array_values(array_intersect(self::COVERS, $decoded)) : [];
    }

    private static function isDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value;
    }
}
