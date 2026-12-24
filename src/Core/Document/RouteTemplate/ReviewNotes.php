<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * What a person writes beside the answers while they read an application on the
 * easy review pages (WHIT-1862).
 *
 * A note is its writer's alone: every read and write names one person, and
 * nothing here lists anybody else's. It can be written while they have the
 * application to review, or were asked for an opinion on it. Once it was sent,
 * to the applicant or as an opinion, it no longer shows on the page.
 */
final class ReviewNotes
{
    public const MAX = 4000;

    /** @var \Closure(): DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly PDO $db,
        private readonly GuidedReview $guided,
        private readonly RouteRepository $routes,
        private readonly RouteStepRepository $steps,
        private readonly RouteEdgeRepository $edges,
        private readonly RouteRecipientRepository $recipients,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** An application sent back took its sender's notes with it. */
    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(Events::DOCUMENT_ROUTE_ACTED, function (array $data, array $context = []): array {
            try {
                if (($data['action'] ?? null) === RouteAction::SENT_BACK) {
                    $this->markUsed((int) ($data['tenant_id'] ?? 0), (int) ($data['route_id'] ?? 0), (int) ($data['actor_profile_id'] ?? 0));
                }
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[reviews] notes could not be put away', $e);
            }

            return $data;
        });
    }

    /**
     * The caller's own notes by question, or null when they have nothing to review here.
     *
     * @return array<string, string>|null
     */
    public function mine(int $tenantId, int $callerId, int $routeId): ?array
    {
        return $this->reviewed($tenantId, $callerId, $routeId) === null ? null : $this->open($tenantId, $callerId, $routeId);
    }

    /**
     * Write, change or (with nothing in it) take away the note on one question.
     *
     * @return bool False when they have nothing to review here, or the form has no such question.
     */
    public function write(int $tenantId, int $callerId, int $routeId, string $fieldKey, string $text): bool
    {
        $route = $this->reviewed($tenantId, $callerId, $routeId);
        if ($route === null || !$this->asks($tenantId, (int) $route['subject_id'], $fieldKey)) {
            return false;
        }
        $text = trim($text);
        $params = [':tid' => $tenantId, ':rid' => $routeId, ':pid' => $callerId, ':key' => $fieldKey];
        if ($text === '') {
            $this->db->prepare(
                'DELETE FROM review_notes
                  WHERE tenant_id = :tid AND route_id = :rid AND profile_id = :pid AND field_key = :key AND used_at IS NULL'
            )->execute($params);

            return true;
        }
        $this->db->prepare(
            'INSERT INTO review_notes (tenant_id, route_id, profile_id, field_key, body, updated_at)
             VALUES (:tid, :rid, :pid, :key, :body, :now)
             ON CONFLICT (tenant_id, route_id, profile_id, field_key) WHERE used_at IS NULL
             DO UPDATE SET body = excluded.body, updated_at = excluded.updated_at'
        )->execute($params + [':body' => $text, ':now' => $this->now()]);

        return true;
    }

    /** They were sent, so they don't fill the next round's page. */
    public function markUsed(int $tenantId, int $routeId, int $profileId): void
    {
        $this->db->prepare(
            'UPDATE review_notes SET used_at = :now
              WHERE tenant_id = :tid AND route_id = :rid AND profile_id = :pid AND used_at IS NULL'
        )->execute([':now' => $this->now(), ':tid' => $tenantId, ':rid' => $routeId, ':pid' => $profileId]);
    }

    /** @return array<string, string> */
    private function open(int $tenantId, int $profileId, int $routeId): array
    {
        $stmt = $this->db->prepare(
            'SELECT field_key, body FROM review_notes
              WHERE tenant_id = :tid AND route_id = :rid AND profile_id = :pid AND used_at IS NULL
              ORDER BY id ASC'
        );
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId, ':pid' => $profileId]);
        $notes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notes[(string) $row['field_key']] = (string) $row['body'];
        }

        return $notes;
    }

    /**
     * The route, when the easy pages show it to this person as something to
     * review: a stage of it that doesn't decide, their own or that of somebody
     * away, or an opinion they were asked for and haven't sent.
     *
     * @return array<string, mixed>|null
     */
    private function reviewed(int $tenantId, int $callerId, int $routeId): ?array
    {
        $route = $this->routes->findById($routeId, $tenantId);
        if ($route === null) {
            return null;
        }
        $steps = $this->steps->listForRoute($routeId, $tenantId);

        return $this->guided->appliesTo($tenantId, $route, $steps, $this->edges->listForRoute($routeId, $tenantId))
            && ($this->holdsReview($tenantId, $callerId, $routeId, $steps) || $this->isAsked($tenantId, $callerId, $routeId))
                ? $route
                : null;
    }

    /** @param list<array<string, mixed>> $steps */
    private function holdsReview(int $tenantId, int $callerId, int $routeId, array $steps): bool
    {
        $decides = array_column($steps, 'decision', 'id');
        foreach ([$callerId, ...$this->recipients->coveredBy($tenantId, $callerId)] as $holder) {
            $item = $this->recipients->findOpenForProfile($tenantId, $routeId, $holder);
            if ($item !== null && $item['role'] === RouteRecipientRepository::ROLE_STEP && ($decides[(int) $item['step_id']] ?? false) !== true) {
                return true;
            }
        }

        return false;
    }

    private function isAsked(int $tenantId, int $callerId, int $routeId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM route_opinions
              WHERE tenant_id = :tid AND route_id = :rid AND reviewer_profile_id = :pid AND closed_at IS NULL LIMIT 1'
        );
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId, ':pid' => $callerId]);

        return $stmt->fetchColumn() !== false;
    }

    private function asks(int $tenantId, int $submissionId, string $fieldKey): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM form_submissions s
               JOIN form_fields f ON f.form_id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tid AND s.id = :id AND f.field_key = :key LIMIT 1'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $submissionId, ':key' => $fieldKey]);

        return $stmt->fetchColumn() !== false;
    }

    private function now(): string
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
