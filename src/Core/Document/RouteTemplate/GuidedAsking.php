<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepOpinions;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Privacy\PrivatePeople;

/**
 * Asking for opinions on the easy review pages (WHIT-1863): whom, the email
 * before it is sent, and who was invited to be asked but has not joined yet.
 *
 * REMINDING. Whoever holds a stage that asks a role may have the invitation of
 * somebody invited to that role sent again, once a day. That is all they can do
 * with it, and they read no more of the address than they need to know whose it
 * is: managing invitations stays with those who hold the permission.
 *
 * Asking itself is {@see RouteOpinions::ask()}, with its own rules.
 */
final class GuidedAsking
{
    /** Between two emails to the same person, the invitation itself included. */
    private const REMIND_AFTER_HOURS = 24;

    /** People listed; a committee is far smaller. */
    private const MOST = 50;

    /** @var \Closure(): DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly PDO $db,
        private readonly GuidedReview $guided,
        private readonly RouteOpinions $opinions,
        private readonly RouteRepository $routes,
        private readonly RouteStepRepository $steps,
        private readonly RouteEdgeRepository $edges,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now');
    }

    /**
     * Null when the caller can't ask anybody here on the easy pages.
     *
     * @param bool $seesInvitations whether they may read who was invited anyway
     * @return array<string, mixed>|null
     */
    public function page(int $tenantId, int $callerId, int $routeId, ?int $days, bool $seesInvitations): ?array
    {
        $askable = $this->askable($tenantId, $callerId, $routeId);
        if ($askable === null) {
            return null;
        }
        $days ??= $askable['days'];
        RouteStepOpinions::assertDays($days);
        $names = PrivatePeople::names($this->db, $askable['people'], $tenantId);
        $reading = $this->reading($tenantId, $routeId, array_keys($names));

        $people = [];
        /** @var array<string, array{language: string, subject: string, body: string, button: string}> $emails */
        $emails = [];
        foreach ($names as $id => $name) {
            $email = $this->opinions->requestEmail($tenantId, $callerId, $routeId, $days, $id);
            if ($email !== null) {
                $emails[$email['language']] = $email;
            }
            $people[] = [
                'profile_id' => $id,
                'name' => $name,
                'asked' => in_array($id, $askable['asked'], true),
                'reading' => $reading[$id] ?? 0,
                'emailed' => $email !== null,
                'language' => $email['language'] ?? null,
            ];
        }

        return [
            'days' => $days,
            'default_days' => $askable['days'],
            'due_at' => $this->now()->modify("+{$days} days")->format('Y-m-d H:i:s'),
            'people' => $people,
            'invited' => array_map(fn (array $row): array => [
                'id' => $row['id'],
                'address' => $seesInvitations ? $row['email'] : self::hint($row['email']),
                'sent_at' => $row['sent_at'],
                'can_remind' => $row['sent_at'] <= $this->remindableBefore(),
            ], $this->invited($tenantId, $askable['role_id'])),
            'emails' => array_values($emails),
        ];
    }

    /** Whether this is an invitation to the role the caller's stage asks, still waiting. */
    public function mayRemind(int $tenantId, int $callerId, int $routeId, int $invitationId): bool
    {
        $askable = $this->askable($tenantId, $callerId, $routeId);

        return $askable !== null && in_array($invitationId, array_column($this->invited($tenantId, $askable['role_id']), 'id'), true);
    }

    /**
     * Claim the one reminder an invited person may be sent today, for a caller
     * who {@see mayRemind()}. True for exactly one, who then sends it.
     */
    public function claimReminder(int $tenantId, int $invitationId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE invitations SET updated_at = :now
              WHERE id = :id AND tenant_id = :tid AND status = :pending AND updated_at <= :before'
        );
        $stmt->execute([
            ':now' => $this->now()->format('Y-m-d H:i:s'),
            ':id' => $invitationId,
            ':tid' => $tenantId,
            ':pending' => InvitationService::STATUS_PENDING,
            ':before' => $this->remindableBefore(),
        ]);

        return $stmt->rowCount() === 1;
    }

    /** @return array{role_id: int, days: int, people: array<int, string>, asked: list<int>}|null */
    private function askable(int $tenantId, int $callerId, int $routeId): ?array
    {
        $route = $this->routes->findById($routeId, $tenantId);

        return $route !== null && $this->guided->appliesTo($tenantId, $route, $this->steps->listForRoute($routeId, $tenantId), $this->edges->listForRoute($routeId, $tenantId))
            ? $this->opinions->askable($tenantId, $callerId, $routeId)
            : null;
    }

    /**
     * How many other applications each has open to give an opinion on.
     *
     * @param list<int> $ids
     * @return array<int, int>
     */
    private function reading(int $tenantId, int $routeId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT reviewer_profile_id, COUNT(*) FROM route_opinions
              WHERE tenant_id = ? AND route_id <> ? AND closed_at IS NULL AND reviewer_profile_id IN ({$marks})
              GROUP BY reviewer_profile_id"
        );
        $stmt->execute([$tenantId, $routeId, ...$ids]);

        return array_map(intval(...), $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Staff invitations to a role that nobody accepted, an expired one too:
     * reminding gives it a new link.
     *
     * @return list<array{id: int, email: string, sent_at: string}>
     */
    private function invited(int $tenantId, int $roleId): array
    {
        // An invited private person is an address and a role: a connected AI app reads neither.
        $stmt = $this->db->prepare(
            'SELECT i.id, i.email, i.updated_at FROM invitations i
               JOIN roles r ON r.id = i.role_id AND (r.tenant_id IS NULL OR r.tenant_id = i.tenant_id)
              WHERE i.tenant_id = :tid AND i.role_id = :role AND i.status = :pending AND i.kind = :kind AND i.chat_list_id IS NULL'
            . (PrivatePeople::areLeftOut() ? ' AND r.private_set_by IS NULL' : '') . '
              ORDER BY i.email ASC, i.id ASC LIMIT ' . self::MOST
        );
        $stmt->execute([':tid' => $tenantId, ':role' => $roleId, ':pending' => InvitationService::STATUS_PENDING, ':kind' => InvitationService::KIND_MEMBER]);

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'sent_at' => substr((string) $row['updated_at'], 0, 19),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** `da•••@example.edu`: enough to know whose it is, for somebody who knows them. */
    private static function hint(string $email): string
    {
        [$name, $domain] = explode('@', $email, 2) + ['', ''];

        return mb_substr($name, 0, mb_strlen($name) > 3 ? 2 : 1) . '•••@' . $domain;
    }

    private function remindableBefore(): string
    {
        return $this->now()->modify('-' . self::REMIND_AFTER_HOURS . ' hours')->format('Y-m-d H:i:s');
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
    }
}
