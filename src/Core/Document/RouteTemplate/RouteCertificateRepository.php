<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use PDO;
use Whity\Core\Document\Routing\RouteFinaliser;
use Whity\Core\Form\FormSubmissionRouteSubject;

/**
 * The certificates signed by hand (WHIT-1866): which routes end with one, and
 * when the applicant was told that theirs is ready.
 *
 * Until then nothing tells the applicant that it was approved. Every read of
 * theirs asks {@see waitingFor()}, and every email about an approval {@see find()}.
 */
final class RouteCertificateRepository
{
    /** Why it isn't printed or signed yet. `other` comes with their own words. */
    public const REASONS = ['printing', 'away', self::OTHER];
    public const OTHER = 'other';

    public function __construct(private readonly PDO $db)
    {
    }

    /** A route starts: whether it ends with one is settled now, from its design. */
    public function start(int $tenantId, int $routeId, int $templateId): void
    {
        $this->db->prepare(
            'INSERT INTO route_certificates (route_id, tenant_id)
             SELECT r.id, r.tenant_id
               FROM document_routes r
               JOIN document_route_templates t ON t.id = r.template_id AND t.tenant_id = r.tenant_id
              WHERE r.id = :route_id AND r.tenant_id = :tenant_id AND t.id = :template_id AND r.subject_type = :type
                AND t.guided_review = TRUE AND t.certificate_by_hand = TRUE'
        )->execute([':route_id' => $routeId, ':tenant_id' => $tenantId, ':template_id' => $templateId, ':type' => FormSubmissionRouteSubject::TYPE]);
    }

    /** @return array{told_at: string|null, told_by: int|null, place: string|null}|null null when the route has none */
    public function find(int $tenantId, int $routeId): ?array
    {
        $stmt = $this->db->prepare('SELECT told_at, told_by, place FROM route_certificates WHERE tenant_id = :tenant_id AND route_id = :route_id');
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? [
            'told_at' => $row['told_at'] !== null ? substr((string) $row['told_at'], 0, 19) : null,
            'told_by' => $row['told_by'] !== null ? (int) $row['told_by'] : null,
            'place' => $row['place'] !== null ? (string) $row['place'] : null,
        ] : null;
    }

    /**
     * The dates the issued document shows instead of the ones the applicant
     * wrote, from the activity history (WHIT-2345). Null when it shows theirs.
     *
     * @return array{start: array{wrote: string, printed: string}|null, end: array{wrote: string, printed: string}|null}|null
     */
    public function datesSet(int $tenantId, int $submissionId, int $routeId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT metadata FROM audit_log
              WHERE tenant_id = :tenant_id AND action = :action AND target_type = :type AND target_id = :id
              ORDER BY id DESC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':action' => RouteFinaliser::DATES_SET, ':type' => FormSubmissionRouteSubject::TYPE, ':id' => $submissionId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $set = json_decode((string) $json, true);
            if (!is_array($set) || (int) ($set['route_id'] ?? 0) !== $routeId) {
                continue;
            }
            $day = static fn (string $which): ?array => isset($set[$which . '_wrote'], $set[$which . '_printed'])
                ? ['wrote' => (string) $set[$which . '_wrote'], 'printed' => (string) $set[$which . '_printed']]
                : null;

            return ['start' => $day('start'), 'end' => $day('end')];
        }

        return null;
    }

    /**
     * Of these submissions, the ones whose applicant has not been told.
     *
     * @param list<int> $submissionIds
     * @return array<int, true> by submission
     */
    public function waitingFor(int $tenantId, array $submissionIds): array
    {
        if ($submissionIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($submissionIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT r.subject_id FROM route_certificates c
               JOIN document_routes r ON r.id = c.route_id AND r.tenant_id = c.tenant_id
              WHERE c.tenant_id = ? AND c.told_at IS NULL AND r.superseded_by_route_id IS NULL
                AND r.subject_type = ? AND r.subject_id IN ({$marks})"
        );
        $stmt->execute([$tenantId, FormSubmissionRouteSubject::TYPE, ...$submissionIds]);

        return array_fill_keys(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** Only the first one does it: false when somebody already told the applicant. */
    public function tell(int $tenantId, int $routeId, int $profileId, string $place): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route_certificates SET told_at = NOW(), told_by = :told_by, place = :place,
                    -- Saying it is ready says it is signed.
                    paper_by = CASE WHEN signed_at IS NULL THEN CAST(:told_by_too AS INTEGER) ELSE paper_by END,
                    paper_at = CASE WHEN signed_at IS NULL THEN NOW() ELSE paper_at END,
                    printed_at = COALESCE(printed_at, NOW()), signed_at = COALESCE(signed_at, NOW()), paper_reason = NULL, paper_note = NULL
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND told_at IS NULL'
        );
        $stmt->execute([':told_by' => $profileId, ':told_by_too' => $profileId, ':place' => $place, ':tenant_id' => $tenantId, ':route_id' => $routeId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Where the paper stands: `at` is null until somebody answered.
     *
     * @return array{printed: bool, signed: bool, reason: string|null, note: string|null, at: string|null, by: int|null}|null null when the route has none
     */
    public function paper(int $tenantId, int $routeId): ?array
    {
        $stmt = $this->db->prepare('SELECT printed_at, signed_at, paper_reason, paper_note, paper_at, paper_by FROM route_certificates WHERE tenant_id = :tenant_id AND route_id = :route_id');
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? self::paperOf($row) : null;
    }

    /**
     * @param array<string, mixed> $row the certificate's columns
     * @return array{printed: bool, signed: bool, reason: string|null, note: string|null, at: string|null, by: int|null}
     */
    public static function paperOf(array $row): array
    {
        return [
            'printed' => $row['printed_at'] !== null,
            'signed' => $row['signed_at'] !== null,
            'reason' => $row['paper_reason'] !== null ? (string) $row['paper_reason'] : null,
            'note' => $row['paper_note'] !== null ? (string) $row['paper_note'] : null,
            'at' => $row['paper_at'] !== null ? substr((string) $row['paper_at'], 0, 19) : null,
            'by' => $row['paper_by'] !== null ? (int) $row['paper_by'] : null,
        ];
    }

    /**
     * What they answered about the paper. The time it was printed or signed is
     * the first time somebody said so. False once the applicant was told.
     */
    public function answerPaper(int $tenantId, int $routeId, int $profileId, bool $printed, bool $signed, ?string $reason, ?string $note): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route_certificates
                SET printed_at = ' . ($printed ? 'COALESCE(printed_at, NOW())' : 'NULL') . ',
                    signed_at = ' . ($signed ? 'COALESCE(signed_at, NOW())' : 'NULL') . ',
                    paper_reason = :reason, paper_note = :note, paper_at = NOW(), paper_by = :profile_id
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND told_at IS NULL'
        );
        $stmt->execute([':reason' => $reason, ':note' => $note, ':profile_id' => $profileId, ':tenant_id' => $tenantId, ':route_id' => $routeId]);

        return $stmt->rowCount() === 1;
    }

    /** Where the last one from the same design was collected, to start from. */
    public function lastPlace(int $tenantId, ?int $templateId): string
    {
        $stmt = $this->db->prepare(
            'SELECT c.place FROM route_certificates c
               JOIN document_routes r ON r.id = c.route_id AND r.tenant_id = c.tenant_id
              WHERE c.tenant_id = :tenant_id AND r.template_id = :template_id AND c.told_at IS NOT NULL
              ORDER BY c.told_at DESC, c.route_id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':template_id' => $templateId ?? 0]);

        return (string) $stmt->fetchColumn();
    }

    /**
     * The stages that decide where one of these people had this.
     *
     * @param list<int> $profileIds
     * @return list<int>
     */
    public function decidingSteps(int $tenantId, int $routeId, array $profileIds): array
    {
        if ($profileIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($profileIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT DISTINCT i.step_id FROM document_route_recipients i
               JOIN document_route_steps s ON s.id = i.step_id AND s.tenant_id = i.tenant_id
              WHERE i.tenant_id = ? AND i.route_id = ? AND i.role = 'step' AND s.decision = TRUE AND i.profile_id IN ({$marks})"
        );
        $stmt->execute([$tenantId, $routeId, ...$profileIds]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
