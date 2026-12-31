<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Db\DbBool;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * The option catalog (WHIT-1472, design section 44 §4, register PQ.3-PQ.5;
 * owner, 2 Dec 2026, "Accept all").
 *
 * - CATALOGS hold the pricing rules: the price step, the share shared work
 *   still costs, the credit cap and yearly care.
 * - GROUPS are phases (each its own contract) or headings.
 * - OPTIONS have a stable key and a place; their content is VERSIONED. Each
 *   option has at most one DRAFT, edited freely; PUBLISH freezes it (a
 *   trigger refuses any later change), makes it the option's current version
 *   and fires `proposals.option.published`. Publishing needs English and
 *   Arabic wherever there is text, because either can be the contract
 *   (section 44 §4.2), and refuses a needs-cycle.
 * - TEMPLATES are starting points: picks by option key, terms, payment terms,
 *   days valid. They point at options, not versions, so a new proposal always
 *   uses current versions. A template's questions add and take out options
 *   by key too ({@see GuidedQuestions}).
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Catalog
{
    public const PRICING = ['hours', 'fixed'];
    public const LINK_KINDS = ['requires', 'replaces'];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /**
     * @param \Closure(int): string $defaultCurrency the workspace's currency
     * @param (\Closure(): \DateTimeImmutable)|null $now UTC now
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $defaultCurrency,
        private readonly ?HookManager $hooks = null,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    // ── catalogs ─────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function catalogs(int $tenantId, bool $withArchived = false): array
    {
        $rows = $this->db->all(
            'SELECT c.*, (SELECT COUNT(*) FROM prop_options o WHERE o.tenant_id = c.tenant_id AND o.catalog_id = c.id AND o.archived_at IS NULL) AS option_count
               FROM prop_catalogs c
              WHERE c.tenant_id = :tenant_id' . ($withArchived ? '' : ' AND c.archived_at IS NULL') . '
              ORDER BY c.name, c.id',
            [':tenant_id' => $tenantId]
        );

        return array_map(static fn (array $r): array => self::presentCatalog($r) + ['option_count' => (int) $r['option_count']], $rows);
    }

    /**
     * A catalog with its groups, its options (each with its current version
     * and the draft that waits, if any) and its templates.
     *
     * @return array<string, mixed>
     */
    public function catalog(int $tenantId, int $id, bool $withArchived = false): array
    {
        $catalog = self::presentCatalog($this->catalogRow($tenantId, $id));
        $groups = $this->db->all(
            'SELECT * FROM prop_groups WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id' . ($withArchived ? '' : ' AND archived_at IS NULL') . ' ORDER BY position, id',
            [':tenant_id' => $tenantId, ':catalog_id' => $id]
        );
        $options = $this->db->all(
            'SELECT o.*, d.id AS draft_id, d.version AS draft_version
               FROM prop_options o
               LEFT JOIN prop_option_versions d ON d.tenant_id = o.tenant_id AND d.option_id = o.id AND d.published_at IS NULL
              WHERE o.tenant_id = :tenant_id AND o.catalog_id = :catalog_id' . ($withArchived ? '' : ' AND o.archived_at IS NULL') . '
              ORDER BY o.position, o.id',
            [':tenant_id' => $tenantId, ':catalog_id' => $id]
        );
        $versions = $this->versionsById($tenantId, array_values(array_filter(array_merge(
            array_map(static fn (array $o): ?int => InventoryDb::int($o['current_version_id']), $options),
            array_map(static fn (array $o): ?int => InventoryDb::int($o['draft_id']), $options),
        ))));

        $catalog['groups'] = array_map(static fn (array $g): array => self::presentGroup($g), $groups);
        $catalog['options'] = array_map(static fn (array $o): array => self::presentOption($o) + [
            'current' => $versions[(int) ($o['current_version_id'] ?? 0)] ?? null,
            'draft' => $versions[(int) ($o['draft_id'] ?? 0)] ?? null,
            'draft_version' => InventoryDb::int($o['draft_version']),
        ], $options);
        $catalog['templates'] = $this->templates($tenantId, $id);

        return $catalog;
    }

    /**
     * @param array<string, mixed> $data `name`, `currency`, `round_to_minor`, `reuse_share_bp`, `credit_cap_bp`, `care_bp`
     * @return array<string, mixed>
     */
    public function createCatalog(int $tenantId, array $data, ?int $actor): array
    {
        $name = ProposalText::required($data['name'] ?? null, 'name', 200);
        $currency = $data['currency'] ?? ($this->defaultCurrency)($tenantId);
        if (!is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw ProposalsRejectedException::field('currency', 'currency is three capital letters, such as JOD or USD');
        }
        $rules = $this->rules($data, ['round_to_minor' => 0, 'reuse_share_bp' => 4000, 'credit_cap_bp' => 6000, 'care_bp' => null]);
        $id = $this->db->insert(
            'INSERT INTO prop_catalogs (tenant_id, name, names, currency, round_to_minor, reuse_share_bp, credit_cap_bp, care_bp, created_by_profile_id)
             VALUES (:tenant_id, :name, :names, :currency, :round_to, :reuse, :cap, :care, :actor)',
            [
                ':tenant_id' => $tenantId, ':name' => $name['en'] ?? $name['ar'] ?? '', ':names' => ProposalText::encode($name), ':currency' => $currency,
                ':round_to' => $rules['round_to_minor'], ':reuse' => $rules['reuse_share_bp'], ':cap' => $rules['credit_cap_bp'], ':care' => $rules['care_bp'],
                ':actor' => $actor,
            ]
        );

        return $this->catalog($tenantId, $id);
    }

    /**
     * Renames a catalog or changes its rules. The currency stays: prices in
     * the catalog are in it.
     *
     * @param array<string, mixed> $changes `name`, `round_to_minor`, `reuse_share_bp`, `credit_cap_bp`, `care_bp`, `archived`
     * @return array<string, mixed>
     */
    public function updateCatalog(int $tenantId, int $id, array $changes): array
    {
        $row = $this->catalogRow($tenantId, $id);
        if (array_key_exists('currency', $changes) && $changes['currency'] !== $row['currency']) {
            throw ProposalsRejectedException::field('currency', 'A catalog keeps its currency; make a new catalog for another one', code: 'currency_kept');
        }
        $name = array_key_exists('name', $changes) ? ProposalText::required($changes['name'], 'name', 200) : ProposalText::decode($row['names']);
        $rules = $this->rules($changes, [
            'round_to_minor' => (int) $row['round_to_minor'], 'reuse_share_bp' => (int) $row['reuse_share_bp'],
            'credit_cap_bp' => (int) $row['credit_cap_bp'], 'care_bp' => InventoryDb::int($row['care_bp']),
        ]);
        $archived = $row['archived_at'];
        if (array_key_exists('archived', $changes)) {
            if (!is_bool($changes['archived'])) {
                throw ProposalsRejectedException::field('archived', 'archived is true or false');
            }
            $archived = $changes['archived'] ? ($archived ?? $this->stamp()) : null;
        }
        $this->db->run(
            'UPDATE prop_catalogs SET name = :name, names = :names, round_to_minor = :round_to, reuse_share_bp = :reuse, credit_cap_bp = :cap,
                    care_bp = :care, archived_at = :archived, updated_at = :now
              WHERE tenant_id = :tenant_id AND id = :id',
            [
                ':name' => $name['en'] ?? $name['ar'] ?? (string) $row['name'], ':names' => ProposalText::encode($name),
                ':round_to' => $rules['round_to_minor'], ':reuse' => $rules['reuse_share_bp'], ':cap' => $rules['credit_cap_bp'],
                ':care' => $rules['care_bp'], ':archived' => $archived, ':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id,
            ]
        );

        return $this->catalog($tenantId, $id);
    }

    // ── groups ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $data `key`, `name`, `description`, `is_phase`, `colour`
     * @return array<string, mixed>
     */
    public function createGroup(int $tenantId, int $catalogId, array $data): array
    {
        $this->catalogRow($tenantId, $catalogId);
        $key = self::key($data['key'] ?? null);
        if ($this->db->one('SELECT id FROM prop_groups WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND key = :key', [':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':key' => $key]) !== null) {
            throw new ProposalsRejectedException('There is already a group ' . $key . ' in this catalog', 409, ['field' => 'key', 'code' => 'exists']);
        }
        $name = ProposalText::required($data['name'] ?? null, 'name', 200);
        $description = ProposalText::optional($data['description'] ?? null, 'description', 1000);
        $position = (int) ($this->db->one('SELECT COALESCE(MAX(position), -1) + 1 AS n FROM prop_groups WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id', [':tenant_id' => $tenantId, ':catalog_id' => $catalogId])['n'] ?? 0);
        $id = $this->db->insert(
            'INSERT INTO prop_groups (tenant_id, catalog_id, key, name, names, description, position, is_phase, colour)
             VALUES (:tenant_id, :catalog_id, :key, :name, :names, :description, :position, :is_phase, :colour)',
            [
                ':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':key' => $key, ':name' => $name['en'] ?? $name['ar'] ?? '',
                ':names' => ProposalText::encode($name), ':description' => ProposalText::encode($description), ':position' => $position,
                ':is_phase' => self::bool($data['is_phase'] ?? false, 'is_phase') ? 1 : 0, ':colour' => self::colour($data['colour'] ?? null),
            ]
        );

        return self::presentGroup($this->groupRow($tenantId, $id));
    }

    /**
     * @param array<string, mixed> $changes `name`, `description`, `is_phase`, `colour`, `position`, `archived`
     * @return array<string, mixed>
     */
    public function updateGroup(int $tenantId, int $id, array $changes): array
    {
        $row = $this->groupRow($tenantId, $id);
        $name = array_key_exists('name', $changes) ? ProposalText::required($changes['name'], 'name', 200) : ProposalText::decode($row['names']);
        $description = array_key_exists('description', $changes) ? ProposalText::optional($changes['description'], 'description', 1000) : ProposalText::decode($row['description']);
        $archived = $row['archived_at'];
        if (array_key_exists('archived', $changes)) {
            if (self::bool($changes['archived'], 'archived')) {
                if ($this->db->one('SELECT id FROM prop_options WHERE tenant_id = :tenant_id AND group_id = :id AND archived_at IS NULL LIMIT 1', [':tenant_id' => $tenantId, ':id' => $id]) !== null) {
                    throw ProposalsRejectedException::conflict('Move or archive the options in this group first', 'in_use');
                }
                $archived ??= $this->stamp();
            } else {
                $archived = null;
            }
        }
        $position = array_key_exists('position', $changes) ? self::count($changes['position'], 'position') : (int) $row['position'];
        $this->db->run(
            'UPDATE prop_groups SET name = :name, names = :names, description = :description, is_phase = :is_phase, colour = :colour,
                    position = :position, archived_at = :archived, updated_at = :now
              WHERE tenant_id = :tenant_id AND id = :id',
            [
                ':name' => $name['en'] ?? $name['ar'] ?? (string) $row['name'], ':names' => ProposalText::encode($name),
                ':description' => ProposalText::encode($description),
                ':is_phase' => (array_key_exists('is_phase', $changes) ? self::bool($changes['is_phase'], 'is_phase') : DbBool::of($row['is_phase'])) ? 1 : 0,
                ':colour' => array_key_exists('colour', $changes) ? self::colour($changes['colour']) : $row['colour'],
                ':position' => $position, ':archived' => $archived, ':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id,
            ]
        );

        return self::presentGroup($this->groupRow($tenantId, $id));
    }

    // ── options and their versions ───────────────────────────────────────

    /**
     * Adds an option with its first draft.
     *
     * @param array<string, mixed> $data `key`, `group_id`, and the draft's content ({@see saveDraft()})
     * @return array<string, mixed>
     */
    public function createOption(int $tenantId, int $catalogId, array $data, ?int $actor, ?int $agentId = null): array
    {
        $this->catalogRow($tenantId, $catalogId);
        $key = self::key($data['key'] ?? null);
        $group = $this->groupIn($tenantId, $catalogId, $data['group_id'] ?? null);
        if ($this->db->one('SELECT id FROM prop_options WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND key = :key', [':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':key' => $key]) !== null) {
            throw new ProposalsRejectedException('There is already an option ' . $key . ' in this catalog', 409, ['field' => 'key', 'code' => 'exists']);
        }

        $id = $this->db->transaction(function () use ($tenantId, $catalogId, $key, $group, $data, $actor, $agentId): int {
            $position = (int) ($this->db->one('SELECT COALESCE(MAX(position), -1) + 1 AS n FROM prop_options WHERE tenant_id = :tenant_id AND group_id = :group_id', [':tenant_id' => $tenantId, ':group_id' => $group])['n'] ?? 0);
            $id = $this->db->insert(
                'INSERT INTO prop_options (tenant_id, catalog_id, key, group_id, position, created_by_profile_id)
                 VALUES (:tenant_id, :catalog_id, :key, :group_id, :position, :actor)',
                [':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':key' => $key, ':group_id' => $group, ':position' => $position, ':actor' => $actor]
            );
            $this->writeDraft($tenantId, $catalogId, $id, $data, $actor, $agentId);

            return $id;
        });

        return $this->option($tenantId, $id);
    }

    /**
     * An option with its draft (if any) and every published version, newest first.
     *
     * @return array<string, mixed>
     */
    public function option(int $tenantId, int $id): array
    {
        $option = self::presentOption($this->optionRow($tenantId, $id));
        $rows = $this->db->all(
            'SELECT * FROM prop_option_versions WHERE tenant_id = :tenant_id AND option_id = :id ORDER BY version DESC',
            [':tenant_id' => $tenantId, ':id' => $id]
        );
        $all = $this->presentVersions($tenantId, $rows);
        $option['draft'] = null;
        $option['versions'] = [];
        foreach ($all as $version) {
            if ($version['published_at'] === null) {
                $option['draft'] = $version;
            } else {
                $option['versions'][] = $version;
            }
        }
        $option['current'] = $option['versions'][0] ?? null;

        return $option;
    }

    /**
     * One version, published or not: what a proposal item points at.
     *
     * @return array<string, mixed>
     */
    public function version(int $tenantId, int $versionId): array
    {
        $row = $this->db->one('SELECT * FROM prop_option_versions WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $versionId])
            ?? throw ProposalsRejectedException::notFound('Option version');

        return $this->presentVersions($tenantId, [$row])[0];
    }

    /**
     * Moves an option to another group or place, or archives it.
     *
     * @param array<string, mixed> $changes `group_id`, `position`, `archived`
     * @return array<string, mixed>
     */
    public function updateOption(int $tenantId, int $id, array $changes): array
    {
        $row = $this->optionRow($tenantId, $id);
        $group = array_key_exists('group_id', $changes) ? $this->groupIn($tenantId, (int) $row['catalog_id'], $changes['group_id']) : (int) $row['group_id'];
        $position = array_key_exists('position', $changes) ? self::count($changes['position'], 'position') : (int) $row['position'];
        $archived = $row['archived_at'];
        if (array_key_exists('archived', $changes)) {
            $archived = self::bool($changes['archived'], 'archived') ? ($archived ?? $this->stamp()) : null;
        }
        $this->db->run(
            'UPDATE prop_options SET group_id = :group_id, position = :position, archived_at = :archived, updated_at = :now WHERE tenant_id = :tenant_id AND id = :id',
            [':group_id' => $group, ':position' => $position, ':archived' => $archived, ':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id]
        );

        return $this->option($tenantId, $id);
    }

    /**
     * Writes the option's draft: makes one (from the current version when
     * there is one, then the changes) or changes the one there is.
     *
     * @param array<string, mixed> $data `name`, `summary`, `includes`, `excludes`, `limits` (text or {en, ar}), `pricing` (`hours`, `fixed`), `default_minutes`, `fixed_price_minor`, `feature_key`, `always_included`, `requires` and `replaces` (option ids), `costs` ([{price_entry_id, quantity, quantity_note}])
     * @return array<string, mixed>
     */
    public function saveDraft(int $tenantId, int $optionId, array $data, ?int $actor, ?int $agentId = null): array
    {
        $option = $this->optionRow($tenantId, $optionId);
        $this->db->transaction(function () use ($tenantId, $option, $optionId, $data, $actor, $agentId): void {
            $this->writeDraft($tenantId, (int) $option['catalog_id'], $optionId, $data, $actor, $agentId);
        });

        return $this->option($tenantId, $optionId);
    }

    public function discardDraft(int $tenantId, int $optionId): void
    {
        $option = $this->optionRow($tenantId, $optionId);
        if ($option['current_version_id'] === null) {
            throw ProposalsRejectedException::conflict('This option has never been published; archive it instead', 'never_published');
        }
        $this->db->run('DELETE FROM prop_option_versions WHERE tenant_id = :tenant_id AND option_id = :id AND published_at IS NULL', [':tenant_id' => $tenantId, ':id' => $optionId]);
    }

    /**
     * Publishes the option's draft: it can never change again and becomes the
     * version new proposals use.
     *
     * @return array<string, mixed>
     */
    public function publish(int $tenantId, int $optionId, string $note, ?int $actor): array
    {
        $option = $this->optionRow($tenantId, $optionId);
        $draft = $this->db->one(
            'SELECT * FROM prop_option_versions WHERE tenant_id = :tenant_id AND option_id = :id AND published_at IS NULL',
            [':tenant_id' => $tenantId, ':id' => $optionId]
        ) ?? throw ProposalsRejectedException::conflict('There is no draft to publish', 'no_draft');
        if (mb_strlen($note) > 500) {
            throw ProposalsRejectedException::field('note', 'note is at most 500 characters', code: 'text_long', more: ['max' => 500]);
        }
        $missing = ProposalText::missingArabic([
            'name' => ProposalText::decode($draft['names']),
            'summary' => ProposalText::decode($draft['summary']),
            'includes' => ProposalText::decode($draft['includes']),
            'excludes' => ProposalText::decode($draft['excludes']),
            'limits' => ProposalText::decode($draft['limits']),
        ]);
        if ($missing !== []) {
            throw new ProposalsRejectedException(
                'Write ' . implode(', ', $missing) . ' in both English and Arabic before publishing: either can be the customer\'s contract',
                422,
                ['field' => $missing[0], 'code' => 'needs_both_languages', 'fields' => $missing]
            );
        }
        if ($draft['pricing'] === 'hours' && (int) $draft['default_minutes'] <= 0) {
            throw ProposalsRejectedException::field('default_minutes', 'An option priced by the hour needs its default hours', code: 'needs_hours');
        }
        if ($draft['pricing'] === 'fixed' && $draft['fixed_price_minor'] === null) {
            throw ProposalsRejectedException::field('fixed_price_minor', 'An option with a fixed price needs the price', code: 'needs_price');
        }
        $this->noNeedsCycle($tenantId, (int) $option['catalog_id'], $optionId, (int) $draft['id']);
        $this->needsArePublished($tenantId, (int) $draft['id']);

        $id = (int) $draft['id'];
        $this->db->transaction(function () use ($tenantId, $optionId, $id, $note, $actor): void {
            $now = $this->stamp();
            $this->db->run(
                'UPDATE prop_option_versions SET published_at = :now, published_by_profile_id = :actor, note = :note, updated_at = :now2
                  WHERE tenant_id = :tenant_id AND id = :id AND published_at IS NULL',
                [':now' => $now, ':actor' => $actor, ':note' => trim($note), ':now2' => $now, ':tenant_id' => $tenantId, ':id' => $id]
            );
            $this->db->run(
                'UPDATE prop_options SET current_version_id = :version, updated_at = :now WHERE tenant_id = :tenant_id AND id = :id',
                [':version' => $id, ':now' => $now, ':tenant_id' => $tenantId, ':id' => $optionId]
            );
        });
        $published = $this->version($tenantId, $id);
        $this->event(Events::PROPOSALS_OPTION_PUBLISHED, [
            'tenant_id' => $tenantId, 'catalog_id' => (int) $option['catalog_id'], 'option_id' => $optionId, 'key' => (string) $option['key'],
            'version_id' => $id, 'version' => $published['version'], 'default_minutes' => $published['default_minutes'], 'acting_profile_id' => $actor,
        ]);

        return $this->option($tenantId, $optionId);
    }

    /**
     * Publishes every draft of a catalog that is ready, each after the options
     * it needs, and says what the others still wait for. For a catalog just
     * imported or translated: a person looked at it and publishes it at once.
     *
     * @return array{published: list<array{option_id: int, key: string}>, waiting: list<array{option_id: int, key: string, reason: string}>}
     */
    public function publishReady(int $tenantId, int $catalogId, string $note, ?int $actor): array
    {
        $this->catalogRow($tenantId, $catalogId);
        $left = [];
        foreach ($this->db->all(
            'SELECT o.id, o.key FROM prop_options o
               JOIN prop_option_versions v ON v.tenant_id = o.tenant_id AND v.option_id = o.id AND v.published_at IS NULL
              WHERE o.tenant_id = :tenant_id AND o.catalog_id = :catalog_id AND o.archived_at IS NULL
              ORDER BY o.group_id, o.position, o.id',
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
        ) as $row) {
            $left[(int) $row['id']] = (string) $row['key'];
        }
        $published = [];
        $reasons = [];
        do {
            $before = count($left);
            $reasons = [];
            foreach ($left as $id => $key) {
                try {
                    $this->publish($tenantId, $id, $note, $actor);
                    $published[] = ['option_id' => $id, 'key' => $key];
                    unset($left[$id]);
                } catch (ProposalsRejectedException $e) {
                    $reasons[$id] = $e->clientMessage;
                }
            }
        } while ($left !== [] && count($left) < $before);

        $waiting = [];
        foreach ($left as $id => $key) {
            $waiting[] = ['option_id' => $id, 'key' => $key, 'reason' => $reasons[$id] ?? ''];
        }

        return ['published' => $published, 'waiting' => $waiting];
    }

    /**
     * Every option of a catalog by key, with what a change would start from:
     * its draft, else its current version. One read for a whole import.
     *
     * @return array<string, array{id: int, group_id: int, archived: bool, current_version_id: ?int, draft: ?array<string, mixed>, base: ?array<string, mixed>}>
     */
    public function editable(int $tenantId, int $catalogId): array
    {
        $rows = $this->db->all(
            'SELECT o.id, o.key, o.group_id, o.archived_at, o.current_version_id, d.id AS draft_id
               FROM prop_options o
               LEFT JOIN prop_option_versions d ON d.tenant_id = o.tenant_id AND d.option_id = o.id AND d.published_at IS NULL
              WHERE o.tenant_id = :tenant_id AND o.catalog_id = :catalog_id',
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
        );
        $ids = [];
        foreach ($rows as $r) {
            $id = InventoryDb::int($r['draft_id']) ?? InventoryDb::int($r['current_version_id']);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        $versions = $this->versionsById($tenantId, $ids);
        $out = [];
        foreach ($rows as $r) {
            $draft = $versions[InventoryDb::int($r['draft_id']) ?? 0] ?? null;
            $out[(string) $r['key']] = [
                'id' => (int) $r['id'],
                'group_id' => (int) $r['group_id'],
                'archived' => $r['archived_at'] !== null,
                'current_version_id' => InventoryDb::int($r['current_version_id']),
                'draft' => $draft,
                'base' => $draft ?? $versions[InventoryDb::int($r['current_version_id']) ?? 0] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Takes back an option someone added: gone when it was never published and
     * no published option names it, archived otherwise.
     */
    public function takeBackOption(int $tenantId, int $id): void
    {
        $row = $this->db->one('SELECT current_version_id FROM prop_options WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        if ($row === null) {
            return;
        }
        $named = $this->db->one(
            'SELECT l.id FROM prop_option_links l JOIN prop_option_versions v ON v.id = l.version_id AND v.tenant_id = l.tenant_id
              WHERE l.tenant_id = :tenant_id AND l.option_id = :id AND v.published_at IS NOT NULL LIMIT 1',
            [':tenant_id' => $tenantId, ':id' => $id]
        );
        if ($row['current_version_id'] !== null || $named !== null) {
            $this->updateOption($tenantId, $id, ['archived' => true]);

            return;
        }
        $this->db->run('DELETE FROM prop_options WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
    }

    /** Takes back a group someone added, when nothing is in it. */
    public function takeBackGroup(int $tenantId, int $id): void
    {
        if ($this->db->one('SELECT id FROM prop_options WHERE tenant_id = :tenant_id AND group_id = :id LIMIT 1', [':tenant_id' => $tenantId, ':id' => $id]) === null) {
            $this->db->run('DELETE FROM prop_groups WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        }
    }

    // ── templates ────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function templates(int $tenantId, int $catalogId, bool $withArchived = false): array
    {
        $rows = $this->db->all(
            'SELECT * FROM prop_templates WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id' . ($withArchived ? '' : ' AND archived_at IS NULL') . ' ORDER BY position, id',
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
        );

        return array_map(static fn (array $r): array => self::presentTemplate($r), $rows);
    }

    /**
     * @param array<string, mixed> $data `name`, `description`, `picks` ([{key, minutes?}]), `terms`, `payment_terms`, `valid_days`, `deposit_bp`, `cost_inputs`, `questions`
     * @return array<string, mixed>
     */
    public function createTemplate(int $tenantId, int $catalogId, array $data, ?int $actor): array
    {
        $this->catalogRow($tenantId, $catalogId);
        $fields = $this->templateFields($tenantId, $catalogId, $data, []);
        $position = (int) ($this->db->one('SELECT COALESCE(MAX(position), -1) + 1 AS n FROM prop_templates WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id', [':tenant_id' => $tenantId, ':catalog_id' => $catalogId])['n'] ?? 0);
        $id = $this->db->insert(
            'INSERT INTO prop_templates (tenant_id, catalog_id, name, names, description, picks, terms, payment_terms, valid_days, deposit_bp, cost_inputs, questions, position, created_by_profile_id)
             VALUES (:tenant_id, :catalog_id, :name, :names, :description, :picks, :terms, :payment_terms, :valid_days, :deposit_bp, :cost_inputs, :questions, :position, :actor)',
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':position' => $position, ':actor' => $actor] + $fields
        );

        return $this->template($tenantId, $id);
    }

    /**
     * @param array<string, mixed> $changes the template fields, `archived`
     * @return array<string, mixed>
     */
    public function updateTemplate(int $tenantId, int $id, array $changes): array
    {
        $row = $this->templateRow($tenantId, $id);
        $fields = $this->templateFields($tenantId, (int) $row['catalog_id'], $changes, $row);
        $archived = $row['archived_at'];
        if (array_key_exists('archived', $changes)) {
            $archived = self::bool($changes['archived'], 'archived') ? ($archived ?? $this->stamp()) : null;
        }
        $this->db->run(
            'UPDATE prop_templates SET name = :name, names = :names, description = :description, picks = :picks, terms = :terms,
                    payment_terms = :payment_terms, valid_days = :valid_days, deposit_bp = :deposit_bp, cost_inputs = :cost_inputs, questions = :questions, archived_at = :archived, updated_at = :now
              WHERE tenant_id = :tenant_id AND id = :id',
            $fields + [':archived' => $archived, ':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id]
        );

        return $this->template($tenantId, $id);
    }

    /** @return array<string, mixed> */
    public function template(int $tenantId, int $id): array
    {
        return self::presentTemplate($this->templateRow($tenantId, $id));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $data */
    private function writeDraft(int $tenantId, int $catalogId, int $optionId, array $data, ?int $actor, ?int $agentId): void
    {
        $draft = $this->db->one(
            'SELECT * FROM prop_option_versions WHERE tenant_id = :tenant_id AND option_id = :id AND published_at IS NULL',
            [':tenant_id' => $tenantId, ':id' => $optionId]
        );
        $base = $draft ?? $this->db->one(
            'SELECT v.* FROM prop_option_versions v JOIN prop_options o ON o.current_version_id = v.id AND o.tenant_id = v.tenant_id
              WHERE v.tenant_id = :tenant_id AND o.id = :id',
            [':tenant_id' => $tenantId, ':id' => $optionId]
        );

        $text = static fn (string $field, int $max) => array_key_exists($field, $data)
            ? ($field === 'name' ? ProposalText::required($data[$field], $field, $max) : ProposalText::optional($data[$field], $field, $max))
            : ($base !== null ? ProposalText::decode($base[$field === 'name' ? 'names' : $field]) : ($field === 'name' ? ProposalText::required(null, 'name', $max) : []));
        $name = $text('name', 200);
        $summary = $text('summary', 1000);
        $includes = $text('includes', 5000);
        $excludes = $text('excludes', 5000);
        $limits = $text('limits', 5000);

        $pricing = $data['pricing'] ?? ($base['pricing'] ?? 'hours');
        if (!in_array($pricing, self::PRICING, true)) {
            throw ProposalsRejectedException::field('pricing', 'pricing is hours or fixed');
        }
        $minutes = array_key_exists('default_minutes', $data) ? self::count($data['default_minutes'], 'default_minutes', 100000) : (int) ($base['default_minutes'] ?? 0);
        $fixed = array_key_exists('fixed_price_minor', $data) ? ($data['fixed_price_minor'] === null ? null : self::count($data['fixed_price_minor'], 'fixed_price_minor', PHP_INT_MAX)) : InventoryDb::int($base['fixed_price_minor'] ?? null);
        $feature = array_key_exists('feature_key', $data) ? ($data['feature_key'] === null || $data['feature_key'] === '' ? null : self::key($data['feature_key'], 'feature_key')) : ($base['feature_key'] ?? null);
        $always = array_key_exists('always_included', $data) ? self::bool($data['always_included'], 'always_included') : ($base !== null && DbBool::of($base['always_included']));

        $links = [];
        foreach (self::LINK_KINDS as $kind) {
            if (array_key_exists($kind, $data)) {
                $links[$kind] = $this->linkedOptions($tenantId, $catalogId, $optionId, $data[$kind], $kind);
            } elseif ($base !== null) {
                $links[$kind] = array_map(static fn (array $r): int => (int) $r['option_id'], $this->db->all(
                    'SELECT option_id FROM prop_option_links WHERE tenant_id = :tenant_id AND version_id = :version AND kind = :kind ORDER BY option_id',
                    [':tenant_id' => $tenantId, ':version' => (int) $base['id'], ':kind' => $kind]
                ));
            } else {
                $links[$kind] = [];
            }
        }
        $costs = array_key_exists('costs', $data) ? $this->costs($tenantId, $data['costs']) : ($base !== null ? array_map(static fn (array $r): array => [
            'price_entry_id' => (int) $r['price_entry_id'], 'quantity' => (int) $r['quantity'], 'quantity_note' => ProposalText::decode($r['quantity_note']),
        ], $this->db->all('SELECT * FROM prop_option_costs WHERE tenant_id = :tenant_id AND version_id = :version ORDER BY id', [':tenant_id' => $tenantId, ':version' => (int) $base['id']])) : []);

        $params = [
            ':name' => $name['en'] ?? $name['ar'] ?? '', ':names' => ProposalText::encode($name), ':summary' => ProposalText::encode($summary),
            ':includes' => ProposalText::encode($includes), ':excludes' => ProposalText::encode($excludes), ':limits' => ProposalText::encode($limits),
            ':pricing' => $pricing, ':minutes' => $minutes, ':fixed' => $fixed, ':feature' => $feature, ':always' => $always ? 1 : 0,
        ];
        if ($draft !== null) {
            $versionId = (int) $draft['id'];
            $this->db->run(
                'UPDATE prop_option_versions SET name = :name, names = :names, summary = :summary, includes = :includes, excludes = :excludes, limits = :limits,
                        pricing = :pricing, default_minutes = :minutes, fixed_price_minor = :fixed, feature_key = :feature, always_included = :always,
                        agent_id = :agent_id, updated_at = :now
                  WHERE tenant_id = :tenant_id AND id = :id AND published_at IS NULL',
                $params + [':agent_id' => $agentId, ':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $versionId]
            );
            $this->db->run('DELETE FROM prop_option_links WHERE tenant_id = :tenant_id AND version_id = :version', [':tenant_id' => $tenantId, ':version' => $versionId]);
            $this->db->run('DELETE FROM prop_option_costs WHERE tenant_id = :tenant_id AND version_id = :version', [':tenant_id' => $tenantId, ':version' => $versionId]);
        } else {
            $next = (int) ($this->db->one('SELECT COALESCE(MAX(version), 0) + 1 AS n FROM prop_option_versions WHERE tenant_id = :tenant_id AND option_id = :id', [':tenant_id' => $tenantId, ':id' => $optionId])['n'] ?? 1);
            $versionId = $this->db->insert(
                'INSERT INTO prop_option_versions (tenant_id, option_id, version, name, names, summary, includes, excludes, limits, pricing, default_minutes,
                        fixed_price_minor, feature_key, always_included, created_by_profile_id, agent_id)
                 VALUES (:tenant_id, :option_id, :version, :name, :names, :summary, :includes, :excludes, :limits, :pricing, :minutes,
                        :fixed, :feature, :always, :actor, :agent_id)',
                $params + [':tenant_id' => $tenantId, ':option_id' => $optionId, ':version' => $next, ':actor' => $actor, ':agent_id' => $agentId]
            );
        }
        foreach ($links as $kind => $ids) {
            foreach ($ids as $linked) {
                $this->db->run(
                    'INSERT INTO prop_option_links (tenant_id, version_id, kind, option_id) VALUES (:tenant_id, :version, :kind, :option_id)',
                    [':tenant_id' => $tenantId, ':version' => $versionId, ':kind' => $kind, ':option_id' => $linked]
                );
            }
        }
        foreach ($costs as $cost) {
            $this->db->run(
                'INSERT INTO prop_option_costs (tenant_id, version_id, price_entry_id, quantity, quantity_note) VALUES (:tenant_id, :version, :entry, :quantity, :note)',
                [':tenant_id' => $tenantId, ':version' => $versionId, ':entry' => $cost['price_entry_id'], ':quantity' => $cost['quantity'], ':note' => ProposalText::encode($cost['quantity_note'])]
            );
        }
    }

    /** @return list<int> */
    private function linkedOptions(int $tenantId, int $catalogId, int $optionId, mixed $ids, string $field): array
    {
        if (!is_array($ids) || !array_is_list($ids)) {
            throw ProposalsRejectedException::field($field, $field . ' is a list of option ids');
        }
        $out = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id === $optionId) {
                throw ProposalsRejectedException::field($field, $field . ' lists other options of this catalog', code: 'option_gone');
            }
            if ($this->db->one('SELECT id FROM prop_options WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND id = :id', [':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':id' => $id]) === null) {
                throw ProposalsRejectedException::field($field, $field . ' lists other options of this catalog', code: 'option_gone');
            }
            $out[$id] = $id;
        }

        return array_values($out);
    }

    /** @return list<array{price_entry_id: int, quantity: int, quantity_note: array<string, string>}> */
    private function costs(int $tenantId, mixed $costs): array
    {
        if (!is_array($costs) || !array_is_list($costs)) {
            throw ProposalsRejectedException::field('costs', 'costs is a list of {price_entry_id, quantity, quantity_note}');
        }
        $out = [];
        foreach ($costs as $cost) {
            $entry = is_array($cost) ? ($cost['price_entry_id'] ?? null) : null;
            if (!is_int($entry) || $this->db->one('SELECT id FROM prop_price_entries WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $entry]) === null) {
                throw ProposalsRejectedException::field('costs', 'Each running cost is an entry of this workspace\'s price book', code: 'price_gone');
            }
            $out[$entry] = [
                'price_entry_id' => $entry,
                'quantity' => array_key_exists('quantity', $cost) ? max(1, self::count($cost['quantity'], 'costs', 1000000)) : 1,
                'quantity_note' => ProposalText::optional($cost['quantity_note'] ?? null, 'costs', 200),
            ];
        }

        return array_values($out);
    }

    /** Picking an option adds what it needs, so each of those must be one a proposal can have. */
    private function needsArePublished(int $tenantId, int $draftId): void
    {
        $missing = $this->db->one(
            "SELECT o.key FROM prop_option_links l JOIN prop_options o ON o.id = l.option_id AND o.tenant_id = l.tenant_id
              WHERE l.tenant_id = :tenant_id AND l.version_id = :version AND l.kind = 'requires'
                AND (o.current_version_id IS NULL OR o.archived_at IS NOT NULL) ORDER BY o.id LIMIT 1",
            [':tenant_id' => $tenantId, ':version' => $draftId]
        );
        if ($missing !== null) {
            throw ProposalsRejectedException::conflict('It needs "' . $missing['key'] . '", which is not published', 'needs_unpublished');
        }
    }

    /**
     * Refuses a draft whose needs lead back to its own option, following the
     * other options' current versions.
     */
    private function noNeedsCycle(int $tenantId, int $catalogId, int $optionId, int $draftId): void
    {
        $edges = [];
        foreach ($this->db->all(
            "SELECT o.id AS from_option, l.option_id AS to_option
               FROM prop_options o
               JOIN prop_option_links l ON l.tenant_id = o.tenant_id AND l.version_id = o.current_version_id AND l.kind = 'requires'
              WHERE o.tenant_id = :tenant_id AND o.catalog_id = :catalog_id AND o.id <> :option_id",
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':option_id' => $optionId]
        ) as $edge) {
            $edges[(int) $edge['from_option']][] = (int) $edge['to_option'];
        }
        foreach ($this->db->all("SELECT option_id FROM prop_option_links WHERE tenant_id = :tenant_id AND version_id = :version AND kind = 'requires'", [':tenant_id' => $tenantId, ':version' => $draftId]) as $edge) {
            $edges[$optionId][] = (int) $edge['option_id'];
        }
        $seen = [];
        $stack = $edges[$optionId] ?? [];
        while ($stack !== []) {
            $next = array_pop($stack);
            if ($next === $optionId) {
                throw ProposalsRejectedException::conflict('These needs go round in a circle: an option can\'t end up needing itself', 'cycle');
            }
            if (isset($seen[$next])) {
                continue;
            }
            $seen[$next] = true;
            foreach ($edges[$next] ?? [] as $to) {
                $stack[] = $to;
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $row the template as stored, when changing one
     * @return array<string, mixed>
     */
    private function templateFields(int $tenantId, int $catalogId, array $data, array $row): array
    {
        $name = array_key_exists('name', $data) || $row === [] ? ProposalText::required($data['name'] ?? null, 'name', 200) : ProposalText::decode($row['names']);
        $description = array_key_exists('description', $data) ? ProposalText::optional($data['description'], 'description', 1000) : ProposalText::decode($row['description'] ?? null);
        $terms = array_key_exists('terms', $data) ? ProposalText::optional($data['terms'], 'terms', 10000) : ProposalText::decode($row['terms'] ?? null);
        $payment = array_key_exists('payment_terms', $data) ? ProposalText::optional($data['payment_terms'], 'payment_terms', 2000) : ProposalText::decode($row['payment_terms'] ?? null);
        $valid = array_key_exists('valid_days', $data) ? self::count($data['valid_days'], 'valid_days', 365) : (int) ($row['valid_days'] ?? 10);
        if ($valid < 1) {
            throw ProposalsRejectedException::field('valid_days', 'valid_days is 1 to 365', code: 'number_range', more: ['min' => 1, 'max' => 365]);
        }
        $picks = $row === [] ? [] : (json_decode((string) $row['picks'], true) ?: []);
        if (array_key_exists('picks', $data)) {
            if (!is_array($data['picks']) || !array_is_list($data['picks'])) {
                throw ProposalsRejectedException::field('picks', 'picks is a list of {key, minutes}');
            }
            $picks = [];
            foreach ($data['picks'] as $pick) {
                $key = is_array($pick) ? ($pick['key'] ?? null) : null;
                if (!is_string($key) || $this->db->one('SELECT id FROM prop_options WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND key = :key', [':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':key' => $key]) === null) {
                    throw ProposalsRejectedException::field('picks', 'Each pick is the key of an option in this catalog', code: 'option_gone');
                }
                $minutes = $pick['minutes'] ?? null;
                $picks[] = ['key' => $key, 'minutes' => $minutes === null ? null : self::count($minutes, 'picks', 100000)];
            }
        }

        return [
            ':name' => $name['en'] ?? $name['ar'] ?? '', ':names' => ProposalText::encode($name), ':description' => ProposalText::encode($description),
            ':picks' => (string) json_encode($picks), ':terms' => ProposalText::encode($terms), ':payment_terms' => ProposalText::encode($payment), ':valid_days' => $valid,
            ':deposit_bp' => array_key_exists('deposit_bp', $data) ? self::count($data['deposit_bp'], 'deposit_bp', 10000) : (int) ($row['deposit_bp'] ?? 5000),
            ':cost_inputs' => (string) json_encode(
                array_key_exists('cost_inputs', $data) ? RunningCostPlan::inputs($data['cost_inputs']) : RunningCostPlan::stored($row['cost_inputs'] ?? null),
                JSON_UNESCAPED_UNICODE
            ),
            ':questions' => array_key_exists('questions', $data) ? (string) json_encode(
                GuidedQuestions::checked($data['questions'] ?? [], array_map('strval', array_column(
                    $this->db->all('SELECT key FROM prop_options WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id', [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]),
                    'key'
                ))),
                JSON_UNESCAPED_UNICODE
            ) : ($row['questions'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array{round_to_minor: int, reuse_share_bp: int, credit_cap_bp: int, care_bp: ?int} $current
     * @return array{round_to_minor: int, reuse_share_bp: int, credit_cap_bp: int, care_bp: ?int}
     */
    private function rules(array $data, array $current): array
    {
        $out = $current;
        if (array_key_exists('round_to_minor', $data)) {
            $out['round_to_minor'] = self::count($data['round_to_minor'], 'round_to_minor', 100000000);
        }
        foreach (['reuse_share_bp', 'credit_cap_bp'] as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = self::count($data[$field], $field, 10000);
            }
        }
        if (array_key_exists('care_bp', $data)) {
            $out['care_bp'] = $data['care_bp'] === null ? null : self::count($data['care_bp'], 'care_bp', 10000);
        }

        return $out;
    }

    /**
     * Versions by id, published or not, as {@see version()} answers one.
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function versions(int $tenantId, array $ids): array
    {
        return $this->versionsById($tenantId, array_values(array_unique($ids)));
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function versionsById(int $tenantId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = [];
            $params = [':tenant_id' => $tenantId];
            foreach ($chunk as $i => $id) {
                $marks[] = ':v' . $i;
                $params[':v' . $i] = $id;
            }
            $rows = $this->db->all('SELECT * FROM prop_option_versions WHERE tenant_id = :tenant_id AND id IN (' . implode(', ', $marks) . ')', $params);
            foreach ($this->presentVersions($tenantId, $rows) as $version) {
                $out[$version['id']] = $version;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function presentVersions(int $tenantId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $marks = [];
        $params = [':tenant_id' => $tenantId];
        foreach ($rows as $i => $r) {
            $marks[] = ':v' . $i;
            $params[':v' . $i] = (int) $r['id'];
        }
        $in = implode(', ', $marks);
        $links = [];
        foreach ($this->db->all('SELECT l.version_id, l.kind, l.option_id, o.key FROM prop_option_links l JOIN prop_options o ON o.id = l.option_id AND o.tenant_id = l.tenant_id
                                  WHERE l.tenant_id = :tenant_id AND l.version_id IN (' . $in . ') ORDER BY l.option_id', $params) as $l) {
            $links[(int) $l['version_id']][(string) $l['kind']][] = ['option_id' => (int) $l['option_id'], 'key' => (string) $l['key']];
        }
        $costs = [];
        foreach ($this->db->all('SELECT c.*, e.provider, e.item FROM prop_option_costs c JOIN prop_price_entries e ON e.id = c.price_entry_id AND e.tenant_id = c.tenant_id
                                  WHERE c.tenant_id = :tenant_id AND c.version_id IN (' . $in . ') ORDER BY c.id', $params) as $c) {
            $costs[(int) $c['version_id']][] = [
                'price_entry_id' => (int) $c['price_entry_id'], 'provider' => (string) $c['provider'], 'item' => (string) $c['item'],
                'quantity' => (int) $c['quantity'], 'quantity_note' => ProposalText::decode($c['quantity_note']),
            ];
        }

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'option_id' => (int) $r['option_id'],
            'version' => (int) $r['version'],
            'name' => (string) $r['name'],
            'names' => ProposalText::decode($r['names']),
            'summary' => ProposalText::decode($r['summary']),
            'includes' => ProposalText::decode($r['includes']),
            'excludes' => ProposalText::decode($r['excludes']),
            'limits' => ProposalText::decode($r['limits']),
            'pricing' => (string) $r['pricing'],
            'default_minutes' => (int) $r['default_minutes'],
            'fixed_price_minor' => InventoryDb::int($r['fixed_price_minor']),
            'feature_key' => is_string($r['feature_key']) && $r['feature_key'] !== '' ? $r['feature_key'] : null,
            'always_included' => DbBool::of($r['always_included']),
            'requires' => $links[(int) $r['id']]['requires'] ?? [],
            'replaces' => $links[(int) $r['id']]['replaces'] ?? [],
            'costs' => $costs[(int) $r['id']] ?? [],
            'published_at' => is_string($r['published_at']) && $r['published_at'] !== '' ? $r['published_at'] : null,
            'published_by_profile_id' => InventoryDb::int($r['published_by_profile_id']),
            'note' => (string) $r['note'],
            'agent_id' => InventoryDb::int($r['agent_id']),
        ], $rows);
    }

    /** @return array<string, mixed> */
    private function catalogRow(int $tenantId, int $id): array
    {
        return $this->db->one('SELECT * FROM prop_catalogs WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw ProposalsRejectedException::notFound('Catalog');
    }

    /** @return array<string, mixed> */
    private function groupRow(int $tenantId, int $id): array
    {
        return $this->db->one('SELECT * FROM prop_groups WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw ProposalsRejectedException::notFound('Group');
    }

    /** @return array<string, mixed> */
    private function optionRow(int $tenantId, int $id): array
    {
        return $this->db->one('SELECT * FROM prop_options WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw ProposalsRejectedException::notFound('Option');
    }

    /** @return array<string, mixed> */
    private function templateRow(int $tenantId, int $id): array
    {
        return $this->db->one('SELECT * FROM prop_templates WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw ProposalsRejectedException::notFound('Template');
    }

    private function groupIn(int $tenantId, int $catalogId, mixed $id): int
    {
        if (!is_int($id) || $this->db->one(
            'SELECT id FROM prop_groups WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND id = :id AND archived_at IS NULL',
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':id' => $id]
        ) === null) {
            throw ProposalsRejectedException::field('group_id', 'Choose a group of this catalog', code: 'choose_group');
        }

        return $id;
    }

    private static function key(mixed $value, string $field = 'key'): string
    {
        if (!is_string($value) || preg_match('/^[a-z0-9][a-z0-9_.-]{0,59}$/', $value) !== 1) {
            throw ProposalsRejectedException::field($field, $field . ' is a short key of lowercase letters, digits, dots, dashes or underscores', code: 'key_wrong');
        }

        return $value;
    }

    private static function bool(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            throw ProposalsRejectedException::field($field, $field . ' is true or false');
        }

        return $value;
    }

    private static function count(mixed $value, string $field, int $max = 1000000): int
    {
        if (!is_int($value) || $value < 0 || $value > $max) {
            throw ProposalsRejectedException::field($field, $field . ' is a whole number from 0 to ' . number_format($max), code: 'number_range', more: ['min' => 0, 'max' => $max]);
        }

        return $value;
    }

    private static function colour(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('/^[a-z][a-z0-9-]{0,39}$/', $value) !== 1) {
            throw ProposalsRejectedException::field('colour', 'colour is the name of a colour token, such as teal or amber');
        }

        return $value;
    }

    private function stamp(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $payload */
    private function event(string $event, array $payload): void
    {
        $this->hooks?->dispatch($event, $payload);
        try {
            $this->hooks?->dispatchAsync($event . '.async', $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[proposals] ' . $event . '.async could not be queued', $e);
        }
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function presentCatalog(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'names' => ProposalText::decode($r['names']),
            'currency' => (string) $r['currency'],
            'round_to_minor' => (int) $r['round_to_minor'],
            'reuse_share_bp' => (int) $r['reuse_share_bp'],
            'credit_cap_bp' => (int) $r['credit_cap_bp'],
            'care_bp' => InventoryDb::int($r['care_bp']),
            'archived_at' => is_string($r['archived_at']) && $r['archived_at'] !== '' ? $r['archived_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function presentGroup(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'catalog_id' => (int) $r['catalog_id'],
            'key' => (string) $r['key'],
            'name' => (string) $r['name'],
            'names' => ProposalText::decode($r['names']),
            'description' => ProposalText::decode($r['description']),
            'position' => (int) $r['position'],
            'is_phase' => DbBool::of($r['is_phase']),
            'colour' => is_string($r['colour']) ? $r['colour'] : null,
            'archived_at' => is_string($r['archived_at']) && $r['archived_at'] !== '' ? $r['archived_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function presentOption(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'catalog_id' => (int) $r['catalog_id'],
            'key' => (string) $r['key'],
            'group_id' => (int) $r['group_id'],
            'position' => (int) $r['position'],
            'current_version_id' => InventoryDb::int($r['current_version_id']),
            'archived_at' => is_string($r['archived_at']) && $r['archived_at'] !== '' ? $r['archived_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function presentTemplate(array $r): array
    {
        $picks = json_decode((string) $r['picks'], true);

        return [
            'id' => (int) $r['id'],
            'catalog_id' => (int) $r['catalog_id'],
            'name' => (string) $r['name'],
            'names' => ProposalText::decode($r['names']),
            'description' => ProposalText::decode($r['description']),
            'picks' => is_array($picks) ? array_values($picks) : [],
            'terms' => ProposalText::decode($r['terms']),
            'payment_terms' => ProposalText::decode($r['payment_terms']),
            'valid_days' => (int) $r['valid_days'],
            'deposit_bp' => (int) $r['deposit_bp'],
            'cost_inputs' => RunningCostPlan::stored($r['cost_inputs']),
            'questions' => GuidedQuestions::stored($r['questions']),
            'position' => (int) $r['position'],
            'archived_at' => is_string($r['archived_at']) && $r['archived_at'] !== '' ? $r['archived_at'] : null,
        ];
    }
}
