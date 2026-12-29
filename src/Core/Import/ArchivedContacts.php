<?php

declare(strict_types=1);

namespace Whity\Core\Import;

use PDO;
use Whity\Core\Contacts\ContactRepository;

/**
 * The archived contacts an import's rows are about, one of these for one plan
 * (WHIT-2040). A row meets one by its number in the tool it came from, its
 * email, tax number or phone, or by name where the import goes by names.
 *
 * One that undoing an import archived comes back with the row, unless the
 * person asks for new contacts instead. One that somebody archived is only
 * named: that was a decision. Each comes back for one row at most.
 */
final class ArchivedContacts
{
    public const BY_UNDO = 'by_undo';
    public const BY_HAND = 'by_hand';
    private const MAX_NAMED = 200;

    /** @var array<int, string|null>|null contacts an undo archived => their number in this kind's tool */
    private ?array $byUndo = null;

    /** @var array<int, true> */
    private array $taken = [];

    /** @param string $kind the import's kind; numbers are only the same within one */
    public function __construct(
        private readonly PDO $db,
        private readonly ContactRepository $contacts,
        private readonly int $tenantId,
        private readonly string $kind,
    ) {
    }

    /**
     * @param array<string, mixed> $fields the row's contact fields
     * @param bool $byName whether this import finds the row's contact by its name
     * @param string|null $number the row's number in the tool it came from
     * @return array{contact: array<string, mixed>, result: self::BY_UNDO|self::BY_HAND}|null
     */
    public function find(array $fields, bool $byName, ?string $number = null): ?array
    {
        $byUndo = $this->byUndo ??= $this->archivedByUndo();
        if ($number !== null) {
            foreach ($byUndo as $id => $its) {
                if ($its === $number && !isset($this->taken[$id])) {
                    $contact = $this->contacts->find($this->tenantId, $id);
                    if ($contact !== null) {
                        $this->taken[$id] = true;

                        return ['contact' => $contact, 'result' => self::BY_UNDO];
                    }
                }
            }
        }

        $best = null;
        $bestScore = [0, 0, 0];
        foreach ($this->contacts->archivedLike($this->tenantId, $fields, $byName) as $contact) {
            $id = (int) $contact['id'];
            $its = $byUndo[$id] ?? null;
            if (isset($this->taken[$id]) || ($number !== null && $its !== null && $its !== $number)) {
                continue;
            }
            $score = [array_key_exists($id, $byUndo) ? 1 : 0, self::strength($contact, $fields, $byName), self::same($contact, $fields, 'name') ? 1 : 0];
            if ($score[1] > 0 && $score > $bestScore) {
                $best = $contact;
                $bestScore = $score;
            }
        }
        if ($best === null) {
            return null;
        }
        if ($bestScore[0] === 0) {
            return ['contact' => $best, 'result' => self::BY_HAND];
        }
        $this->taken[(int) $best['id']] = true;

        return ['contact' => $best, 'result' => self::BY_UNDO];
    }

    /**
     * What a plan says about the archived contacts its rows met, or null when they met none.
     *
     * @param list<array<string, mixed>> $plan rows, one that met an archived contact with it under `archived`
     * @return array{by_undo: int, by_hand: int, rows: list<array{row: int, name: string, contact_id: int, result: string}>}|null
     */
    public static function summary(array $plan): ?array
    {
        $counts = [self::BY_UNDO => 0, self::BY_HAND => 0];
        $rows = [];
        foreach ($plan as $row) {
            $archived = $row['archived'] ?? null;
            if (!is_array($archived)) {
                continue;
            }
            $result = $archived['result'] === self::BY_UNDO ? self::BY_UNDO : self::BY_HAND;
            $counts[$result]++;
            if (count($rows) < self::MAX_NAMED) {
                $rows[] = ['row' => (int) $row['row'], 'name' => (string) $archived['contact']['name'], 'contact_id' => (int) $archived['contact']['id'], 'result' => $result];
            }
        }

        return $rows === [] ? null : $counts + ['rows' => $rows];
    }

    /**
     * How surely the row is about this contact: 0 when it isn't. People share
     * phones, so two different emails say they are two people, and a landline
     * counts only with the same name.
     *
     * @param array<string, mixed> $contact
     * @param array<string, mixed> $fields
     */
    private static function strength(array $contact, array $fields, bool $byName): int
    {
        if (self::same($contact, $fields, 'email')) {
            return 4;
        }
        if (self::same($contact, $fields, 'tax_number')) {
            return 3;
        }
        $sameName = self::same($contact, $fields, 'name');
        if (self::text($contact, 'email') === '' || self::text($fields, 'email') === '') {
            $mobile = self::text($contact, 'mobile');
            $isMobile = ($mobile !== '' && in_array($mobile, [self::text($fields, 'mobile'), self::text($fields, 'phone')], true))
                || (self::text($fields, 'mobile') !== '' && self::text($fields, 'mobile') === self::text($contact, 'phone'));
            if ($isMobile || ($sameName && self::same($contact, $fields, 'phone'))) {
                return 2;
            }
        }

        return $byName && $sameName ? 1 : 0;
    }

    /**
     * @param array<string, mixed> $contact
     * @param array<string, mixed> $fields
     */
    private static function same(array $contact, array $fields, string $field): bool
    {
        return self::text($fields, $field) !== '' && self::text($contact, $field) === self::text($fields, $field);
    }

    /** @param array<string, mixed> $values */
    private static function text(array $values, string $field): string
    {
        return mb_strtolower(trim((string) ($values[$field] ?? '')));
    }

    /**
     * The contacts still archived by an undo. One brought back and archived
     * again since was archived by somebody, after the undo.
     *
     * @return array<int, string|null>
     */
    private function archivedByUndo(): array
    {
        $stmt = $this->db->prepare(
            "SELECT i.entity_id, i.extra_json, j.kind
               FROM import_job_changes i
               JOIN import_jobs j ON j.id = i.job_id AND j.tenant_id = i.tenant_id
               JOIN contacts c ON c.id = i.entity_id AND c.tenant_id = i.tenant_id
              WHERE i.tenant_id = :tenant_id AND i.entity_type = 'contact' AND i.action = :archived AND j.status = 'undone'
                AND c.archived_at IS NOT NULL AND c.archived_at <= j.undone_at
              ORDER BY i.id"
        );
        $stmt->execute([':tenant_id' => $this->tenantId, ':archived' => ImportJobRepository::ARCHIVED]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['entity_id'];
            $extra = $row['kind'] === $this->kind ? json_decode((string) $row['extra_json'], true) : null;
            $number = is_array($extra) ? ($extra['external_id'] ?? null) : null;
            $out[$id] = is_string($number) ? $number : ($out[$id] ?? null);
        }

        return $out;
    }
}
