<?php

declare(strict_types=1);

namespace Whity\Core\Splash;

use PDO;
use Whity\Core\Privacy\PrivatePeople;

/**
 * The one splash waiting for a person, and what they did with it (WHIT-1802,
 * design section 52 §1 to §3).
 *
 * WHO: staff of the workspace they are in: an active `member`, never a customer
 * and never somebody private. WHAT: the workspace's own and the operator's (0).
 *
 * WHEN it may open is not decided here: the web app's queue after sign-in does
 * that (WHIT-1798).
 */
final class SplashForPerson
{
    /** @var list<string> `not_now` is easy mode's: the second one dismisses, but never a required notice. */
    public const ANSWERS = ['shown', 'opened', 'dismissed', 'later', 'not_now'];

    /**
     * @param \Closure(int): string $today the day it is in that workspace, Y-m-d
     * @param \Closure(int, int): bool $runsWorkspace whether the profile runs the workspace: (tenant, profile)
     */
    public function __construct(
        private readonly PDO $db,
        private readonly \Closure $today,
        private readonly \Closure $runsWorkspace,
        private readonly OperatorKinds $kinds,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function waiting(int $tenantId, int $profileId): ?array
    {
        $rows = array_values(array_filter(
            $this->addressed($tenantId, $profileId),
            static fn (array $row): bool => !in_array($row['outcome'], ['opened', 'dismissed'], true)
        ));
        // The operator's kinds this workspace turned off. Its own have none, and a required notice has no switch.
        if (array_intersect(array_map(self::operatorKind(...), $rows), array_keys(OperatorKinds::SWITCHES)) !== []) {
            $shows = $this->kinds->shows($tenantId);
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $shows[(string) self::operatorKind($row)] ?? true));
        }
        // A required notice, then the author's order, then one not seen yet, then the workspace's own, then the newest.
        usort($rows, static fn (array $a, array $b): int => [self::operatorKind($a) !== OperatorKinds::REQUIRED, (int) $a['place'], $a['shown_at'] !== null, (int) $a['tenant_id'] === Splashes::OPERATOR, -(int) $a['id']]
            <=> [self::operatorKind($b) !== OperatorKinds::REQUIRED, (int) $b['place'], $b['shown_at'] !== null, (int) $b['tenant_id'] === Splashes::OPERATOR, -(int) $b['id']]);
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'from' => (int) $row['tenant_id'] === Splashes::OPERATOR ? 'operator' : 'workspace',
            'required' => self::operatorKind($row) === OperatorKinds::REQUIRED,
            'texts' => array_filter(Splashes::textsOf($row['texts']), static fn (array $texts): bool => $texts['heading'] !== ''),
            'link' => (string) $row['link'],
            'picture_url' => Splashes::pictureUrl((int) $row['tenant_id'], (string) $row['picture']),
        ];
    }

    /** Keeps an answer. One that ended while it was open still counts. */
    public function answer(int $tenantId, int $profileId, int $splashId, string $answer): void
    {
        if (!in_array($answer, self::ANSWERS, true)) {
            throw new SplashRefused('Use one of: ' . implode(', ', self::ANSWERS) . '.', 422);
        }
        $owner = null;
        $required = false;
        foreach ($this->addressed($tenantId, $profileId) as $row) {
            if ((int) $row['id'] === $splashId) {
                $owner = (int) $row['tenant_id'];
                $required = self::operatorKind($row) === OperatorKinds::REQUIRED;
            }
        }
        if ($owner !== null) {
            $this->db->prepare(
                'INSERT INTO splash_answers (splash_id, profile_id, tenant_id) VALUES (:id, :pid, :tid) ON CONFLICT (splash_id, profile_id) DO NOTHING'
            )->execute([':id' => $splashId, ':pid' => $profileId, ':tid' => $owner]);
        }
        if ($answer === 'shown') {
            if ($owner === null) {
                throw SplashRefused::notFound();
            }

            return;
        }

        $outcome = match ($answer) {
            'opened' => "'opened'",
            'dismissed' => "'dismissed'",
            'later' => "'later'",
            'not_now' => $required ? "'later'" : "CASE WHEN put_off >= 1 THEN 'dismissed' ELSE 'later' END",
        };
        $putOff = in_array($answer, ['later', 'not_now'], true) ? 'put_off + 1' : 'put_off';
        // Final stays final: "later" on one device never undoes a dismissal on another.
        $stmt = $this->db->prepare(
            "UPDATE splash_answers SET outcome = {$outcome}, put_off = {$putOff}, answered_at = CURRENT_TIMESTAMP
              WHERE splash_id = :id AND profile_id = :pid AND tenant_id IN (:tid, " . Splashes::OPERATOR . ")
                AND (outcome IS NULL OR outcome = 'later')"
        );
        $stmt->execute([':id' => $splashId, ':pid' => $profileId, ':tid' => $tenantId]);
        if ($stmt->rowCount() === 0 && $owner === null) {
            throw SplashRefused::notFound();
        }
    }

    /**
     * The published splashes meant for this person today, answered or not.
     *
     * @return list<array<string, mixed>>
     */
    private function addressed(int $tenantId, int $profileId): array
    {
        $roles = $this->rolesOf($tenantId, $profileId);
        if ($roles === []) {
            return [];
        }
        $today = ($this->today)($tenantId);
        $stmt = $this->db->prepare(
            "SELECT s.id, s.tenant_id, s.kind, s.reach, s.place, s.texts, s.link, s.picture, a.outcome, a.shown_at
               FROM splashes s
               LEFT JOIN splash_answers a ON a.splash_id = s.id AND a.profile_id = :pid AND a.tenant_id = s.tenant_id
              WHERE s.tenant_id IN (:tid, " . Splashes::OPERATOR . ") AND s.status = 'published' AND s.audience = 'staff'
                AND (s.starts_on IS NULL OR s.starts_on <= :today) AND (s.ends_on IS NULL OR s.ends_on >= :today2)"
        );
        $stmt->execute([':pid' => $profileId, ':tid' => $tenantId, ':today' => $today, ':today2' => $today]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $chosen = [];
        if (in_array('roles', array_column($rows, 'reach'), true)) {
            $stmt = $this->db->prepare('SELECT splash_id, role_id FROM splash_roles WHERE tenant_id = :tid');
            $stmt->execute([':tid' => $tenantId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $chosen[(int) $row['splash_id']][] = (int) $row['role_id'];
            }
        }
        $runs = null;

        return array_values(array_filter($rows, function (array $row) use ($chosen, $roles, $tenantId, $profileId, &$runs): bool {
            return match ($row['reach']) {
                'all' => true,
                'roles' => array_intersect($chosen[(int) $row['id']] ?? [], $roles) !== [],
                'admins' => $runs ??= ($this->runsWorkspace)($tenantId, $profileId),
                default => false,
            };
        }));
    }

    /**
     * The kind of an operator's splash; null for a workspace's own.
     *
     * @param array<string, mixed> $row
     */
    private static function operatorKind(array $row): ?string
    {
        return (int) $row['tenant_id'] === Splashes::OPERATOR && is_string($row['kind']) ? $row['kind'] : null;
    }

    /** @return list<int> the staff roles they hold here; none for a customer or somebody private */
    private function rolesOf(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            "SELECT m.role_id FROM memberships m
              WHERE m.tenant_id = :tid AND m.profile_id = :pid AND m.kind = 'member' AND m.status = 'active' AND m.role_id IS NOT NULL
                AND NOT " . PrivatePeople::condition('m.profile_id', 'm.tenant_id')
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
