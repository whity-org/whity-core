<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\i18n\LocalizedText;
use PDO;

/**
 * Data-access layer for `form_drafts` (migration 210). All SQL touching the table lives
 * here. Every statement binds the tenant and the profile, because a draft belongs to
 * one person and has no reader but them.
 *
 * Stateless apart from the injected handle — worker-safe.
 */
final class FormDraftRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @return array{form_id: int, data: array<string, mixed>|\stdClass, suggested: array<string, mixed>|\stdClass, step: int|null, version: string|null, updated_at: string}|null
     */
    public function find(int $tenantId, int $profileId, int $formId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT form_id, data, suggested, step, version, updated_at
               FROM form_drafts
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND form_id = :form_id
              LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':form_id' => $formId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::normalize($row);
    }

    /**
     * This person's drafts on forms that are still open, most recent first.
     *
     * @return list<array<string, mixed>>
     */
    public function listForProfile(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT d.form_id, d.step, d.updated_at, f.name AS form_name, f.open_to_members
               FROM form_drafts d
               JOIN forms f ON f.id = d.form_id AND f.tenant_id = d.tenant_id
              WHERE d.tenant_id = :tenant_id AND d.profile_id = :profile_id AND f.status = :status
              ORDER BY d.updated_at DESC, d.id DESC
              LIMIT 200'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':status' => FormStatus::PUBLISHED]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static fn (array $row): array => [
                'form_id' => (int) $row['form_id'],
                'form_name' => LocalizedText::decode(isset($row['form_name']) ? (string) $row['form_name'] : null, languages: LocalizedText::BILINGUAL),
                'step' => $row['step'] === null ? null : (int) $row['step'],
                'updated_at' => (string) $row['updated_at'],
                'open_to_members' => \Whity\Core\Db\DbBool::of($row['open_to_members'] ?? false),
            ],
            $rows,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $suggested What became of each suggested answer (WHIT-1710).
     * @param string|null $page Null for a page opened before drafts had versions: it saves as it always did.
     * @return string|false The version written, or false when another page saved since.
     */
    public function save(
        int $tenantId,
        int $profileId,
        int $formId,
        array $data,
        ?int $step,
        array $suggested,
        ?string $page,
        ?string $seen,
    ): string|false {
        $json = json_encode($data === [] ? new \stdClass() : $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $suggestedJson = $suggested === [] ? null : json_encode($suggested, JSON_THROW_ON_ERROR);
        $version = bin2hex(random_bytes(16));
        $values = [
            ':tenant_id' => $tenantId,
            ':form_id' => $formId,
            ':profile_id' => $profileId,
            ':data' => $json,
            ':suggested' => $suggestedJson,
            ':step' => $step,
            ':version' => $version,
            ':page' => $page,
        ];

        if ($seen !== null) {
            $stmt = $this->db->prepare(
                'UPDATE form_drafts
                    SET data = :data, suggested = :suggested, step = :step, version = :version, page = :page, updated_at = NOW()
                  WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND form_id = :form_id
                    AND (page = :page_match OR version = :seen)'
            );
            $stmt->execute($values + [':page_match' => $page, ':seen' => $seen]);

            return $stmt->rowCount() === 1 ? $version : false;
        }

        $unlessNewer = $page === null ? '' : ' AND (form_drafts.page = excluded.page OR form_drafts.version IS NULL)';
        $stmt = $this->db->prepare(
            'INSERT INTO form_drafts (tenant_id, form_id, profile_id, data, suggested, step, version, page, updated_at)
             VALUES (:tenant_id, :form_id, :profile_id, :data, :suggested, :step, :version, :page, NOW())
             ON CONFLICT (form_id, profile_id)
             DO UPDATE SET data = excluded.data, suggested = excluded.suggested, step = excluded.step,
                           version = excluded.version, page = excluded.page, updated_at = NOW()
              WHERE form_drafts.tenant_id = excluded.tenant_id' . $unlessNewer
        );
        $stmt->execute($values);

        return $stmt->rowCount() === 1 ? $version : false;
    }

    public function delete(int $tenantId, int $profileId, int $formId, ?string $page, ?string $seen): bool
    {
        $values = [':tenant_id' => $tenantId, ':profile_id' => $profileId, ':form_id' => $formId];
        $unlessNewer = '';
        if ($page !== null) {
            $values[':page'] = $page;
            $unlessNewer = ' AND (page = :page OR version ' . ($seen === null ? 'IS NULL' : '= :seen') . ')';
            if ($seen !== null) {
                $values[':seen'] = $seen;
            }
        }
        $stmt = $this->db->prepare(
            'DELETE FROM form_drafts
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND form_id = :form_id' . $unlessNewer
        );
        $stmt->execute($values);

        return $stmt->rowCount() === 1
            || $this->find($tenantId, $profileId, $formId) === null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{form_id: int, data: array<string, mixed>|\stdClass, suggested: array<string, mixed>|\stdClass, step: int|null, version: string|null, updated_at: string}
     */
    private static function normalize(array $row): array
    {
        $decoded = json_decode((string) ($row['data'] ?? '{}'), true);
        $suggested = json_decode((string) ($row['suggested'] ?? ''), true);

        return [
            'form_id' => (int) $row['form_id'],
            'data' => is_array($decoded) && $decoded !== [] ? $decoded : new \stdClass(),
            'suggested' => is_array($suggested) && $suggested !== [] ? $suggested : new \stdClass(),
            'step' => $row['step'] === null ? null : (int) $row['step'],
            'version' => $row['version'] === null ? null : (string) $row['version'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
