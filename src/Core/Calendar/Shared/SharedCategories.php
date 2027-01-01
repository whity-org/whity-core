<?php

declare(strict_types=1);

namespace Whity\Core\Calendar\Shared;

use Whity\Core\Calendar\CalendarRejectedException;
use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\Inventory\InventoryDb;

/**
 * A workspace's kinds of shared event (WHIT-1565, design section 49 §4, SH.7):
 * names in English and Arabic, a colour from the categorical series (1 to 6)
 * and whether the events close the day. Seven are made the first time the
 * workspace's categories are read. Archived, never deleted, so an event always
 * has its colour.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class SharedCategories
{
    public const MAX = 30;
    public const COLOURS = 6;

    /** @var list<array{key: string, en: string, ar: string, colour: int, closes: bool}> */
    public const DEFAULTS = [
        ['key' => 'holiday', 'en' => 'Holiday or closure', 'ar' => 'عطلة أو إغلاق', 'colour' => 2, 'closes' => true],
        ['key' => 'term', 'en' => 'Term or period', 'ar' => 'فصل أو فترة', 'colour' => 1, 'closes' => false],
        ['key' => 'exam', 'en' => 'Exam', 'ar' => 'امتحان', 'colour' => 4, 'closes' => false],
        ['key' => 'deadline', 'en' => 'Deadline', 'ar' => 'موعد نهائي', 'colour' => 6, 'closes' => false],
        ['key' => 'meeting', 'en' => 'Meeting', 'ar' => 'اجتماع', 'colour' => 3, 'closes' => false],
        ['key' => 'ceremony', 'en' => 'Ceremony', 'ar' => 'حفل', 'colour' => 5, 'closes' => false],
        ['key' => 'registration', 'en' => 'Registration window', 'ar' => 'فترة التسجيل', 'colour' => 1, 'closes' => false],
    ];

    private const COLUMNS = 'id, seed_key, names, colour, closes, position, archived_at';

    public function __construct(private readonly InventoryDb $db)
    {
    }

    /**
     * The workspace's categories in their order, archived last.
     *
     * @return list<array{id: int, key: ?string, names: array<string, string>, colour: int, closes: bool, position: int, archived: bool}>
     */
    public function list(int $tenantId, bool $withArchived = true): array
    {
        $this->ensureDefaults($tenantId);
        $rows = $this->db->all(
            'SELECT ' . self::COLUMNS . ' FROM calendar_shared_categories
              WHERE tenant_id = :tenant_id' . ($withArchived ? '' : ' AND archived_at IS NULL') . '
              ORDER BY CASE WHEN archived_at IS NULL THEN 0 ELSE 1 END, position, id',
            [':tenant_id' => $tenantId]
        );

        return array_map(self::present(...), $rows);
    }

    /** @return array{id: int, key: ?string, names: array<string, string>, colour: int, closes: bool, position: int, archived: bool} */
    public function get(int $tenantId, int $id): array
    {
        $row = $this->db->one(
            'SELECT ' . self::COLUMNS . ' FROM calendar_shared_categories WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        );
        if ($row === null) {
            throw CalendarRejectedException::notFound('Category');
        }

        return self::present($row);
    }

    /**
     * @param array<string, mixed> $input `names`, `colour`, `closes`
     * @return array{id: int, key: ?string, names: array<string, string>, colour: int, closes: bool, position: int, archived: bool}
     */
    public function create(int $tenantId, array $input): array
    {
        $this->ensureDefaults($tenantId);
        $open = (int) ($this->db->one(
            'SELECT COUNT(*) AS n FROM calendar_shared_categories WHERE tenant_id = :tenant_id AND archived_at IS NULL',
            [':tenant_id' => $tenantId]
        )['n'] ?? 0);
        if ($open >= self::MAX) {
            throw new CalendarRejectedException('A workspace can have at most ' . self::MAX . ' categories. Archive one first.', 409, ['code' => 'too_many_categories', 'max' => self::MAX]);
        }
        $last = (int) ($this->db->one('SELECT MAX(position) AS p FROM calendar_shared_categories WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId])['p'] ?? 0);
        $id = $this->db->insert(
            'INSERT INTO calendar_shared_categories (tenant_id, names, colour, closes, position)
             VALUES (:tenant_id, :names, :colour, :closes, :position)',
            [
                ':tenant_id' => $tenantId,
                ':names' => LocalizedText::encode(self::names($input['names'] ?? null)),
                ':colour' => self::colour($input['colour'] ?? 1),
                ':closes' => self::flag($input['closes'] ?? false, 'closes'),
                ':position' => $last + 1,
            ]
        );

        return $this->get($tenantId, $id);
    }

    /**
     * @param array<string, mixed> $input any of `names`, `colour`, `closes`, `position`, `archived`
     * @return array{id: int, key: ?string, names: array<string, string>, colour: int, closes: bool, position: int, archived: bool}
     */
    public function update(int $tenantId, int $id, array $input): array
    {
        $before = $this->get($tenantId, $id);
        $set = [];
        $params = [':tenant_id' => $tenantId, ':id' => $id];
        if (array_key_exists('names', $input)) {
            $set[] = 'names = :names';
            $params[':names'] = LocalizedText::encode(self::names($input['names']));
        }
        if (array_key_exists('colour', $input)) {
            $set[] = 'colour = :colour';
            $params[':colour'] = self::colour($input['colour']);
        }
        if (array_key_exists('closes', $input)) {
            $set[] = 'closes = :closes';
            $params[':closes'] = self::flag($input['closes'], 'closes');
        }
        if (array_key_exists('position', $input)) {
            if (!is_int($input['position']) || $input['position'] < 0 || $input['position'] > 1000) {
                throw CalendarRejectedException::field('position', 'position is a whole number from 0 to 1000');
            }
            $set[] = 'position = :position';
            $params[':position'] = $input['position'];
        }
        if (array_key_exists('archived', $input)) {
            $archive = self::flag($input['archived'], 'archived');
            if (!$archive && $before['archived']) {
                $open = (int) ($this->db->one(
                    'SELECT COUNT(*) AS n FROM calendar_shared_categories WHERE tenant_id = :tenant_id AND archived_at IS NULL',
                    [':tenant_id' => $tenantId]
                )['n'] ?? 0);
                if ($open >= self::MAX) {
                    throw new CalendarRejectedException('A workspace can have at most ' . self::MAX . ' categories. Archive one first.', 409, ['code' => 'too_many_categories', 'max' => self::MAX]);
                }
            }
            $set[] = $archive ? 'archived_at = COALESCE(archived_at, CURRENT_TIMESTAMP)' : 'archived_at = NULL';
        }
        if ($set === []) {
            return $before;
        }
        $this->db->run(
            'UPDATE calendar_shared_categories SET ' . implode(', ', $set) . ', updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id',
            $params
        );

        return $this->get($tenantId, $id);
    }

    /** Makes the seven a workspace starts with, once. */
    public function ensureDefaults(int $tenantId): void
    {
        if ($this->db->one('SELECT id FROM calendar_shared_categories WHERE tenant_id = :tenant_id LIMIT 1', [':tenant_id' => $tenantId]) !== null) {
            return;
        }
        try {
            $this->db->transaction(function () use ($tenantId): void {
                foreach (self::DEFAULTS as $i => $category) {
                    $this->db->run(
                        'INSERT INTO calendar_shared_categories (tenant_id, seed_key, names, colour, closes, position)
                         VALUES (:tenant_id, :seed_key, :names, :colour, :closes, :position)',
                        [
                            ':tenant_id' => $tenantId,
                            ':seed_key' => $category['key'],
                            ':names' => LocalizedText::encode(['en' => $category['en'], 'ar' => $category['ar']]),
                            ':colour' => $category['colour'],
                            ':closes' => $category['closes'],
                            ':position' => $i + 1,
                        ]
                    );
                }
            });
        } catch (\PDOException $e) {
            // Another request made them first.
            if (!InventoryDb::isUniqueViolation($e)) {
                throw $e;
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, key: ?string, names: array<string, string>, colour: int, closes: bool, position: int, archived: bool}
     */
    private static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'key' => $row['seed_key'] === null ? null : (string) $row['seed_key'],
            'names' => LocalizedText::decode($row['names'], 'en', LocalizedText::BILINGUAL),
            'colour' => (int) $row['colour'],
            'closes' => DbBool::of($row['closes']),
            'position' => (int) $row['position'],
            'archived' => $row['archived_at'] !== null,
        ];
    }

    /** @return array<string, string> */
    private static function names(mixed $raw): array
    {
        try {
            return LocalizedText::normalize($raw, 'names', 'en', LocalizedText::BILINGUAL, 60, true);
        } catch (LocalizedTextRejected $e) {
            throw CalendarRejectedException::field('names', $e->getMessage(), code: $e->details['code'] ?? null, values: array_diff_key($e->details, ['code' => 1]));
        }
    }

    private static function colour(mixed $value): int
    {
        if (!is_int($value) || $value < 1 || $value > self::COLOURS) {
            throw CalendarRejectedException::field('colour', 'colour is 1 to ' . self::COLOURS . ', a colour of the series');
        }

        return $value;
    }

    private static function flag(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            throw CalendarRejectedException::field($field, $field . ' is true or false');
        }

        return $value;
    }
}
