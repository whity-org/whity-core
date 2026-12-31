<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\Inventory\InventoryDb;

/**
 * Pipelines, their stages and the reasons deals are lost (WHIT-1451, design
 * section 42 §6.1, register CR.7-CR.8).
 *
 * Every workspace gets the Sales pipeline (New 10%, Qualified 25%, Proposal
 * sent 50%, Negotiation 75%) and six lost reasons the first time anything
 * reads them ({@see ensureDefaults()}), not at sign-up, so workspaces that
 * never sell carry nothing. Templates and people add more.
 *
 * Stages are only open stages: won and lost are a deal's status (CR.7). A
 * stage with open deals is archived only with somewhere to move them; the
 * move is recorded as each deal's move.
 *
 * Names are bilingual: `name` holds the original and `names` every language
 * as LocalizedText JSON; the API answers both (`name`, `names`).
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Pipelines
{
    public const MAX_PIPELINES = 50;
    public const MAX_STAGES = 30;
    private const NAME_MAX = 100;

    /** The Sales pipeline every workspace starts with (CR.8). */
    private const DEFAULT_PIPELINE = ['en' => 'Sales', 'ar' => 'المبيعات'];

    /** @var list<array{name: array{en: string, ar: string}, probability_bp: int}> */
    private const DEFAULT_STAGES = [
        ['name' => ['en' => 'New', 'ar' => 'جديدة'], 'probability_bp' => 1000],
        ['name' => ['en' => 'Qualified', 'ar' => 'مؤهلة'], 'probability_bp' => 2500],
        ['name' => ['en' => 'Proposal sent', 'ar' => 'أُرسل العرض'], 'probability_bp' => 5000],
        ['name' => ['en' => 'Negotiation', 'ar' => 'تفاوض'], 'probability_bp' => 7500],
    ];

    /** @var list<array{en: string, ar: string}> */
    private const DEFAULT_LOST_REASONS = [
        ['en' => 'Price', 'ar' => 'السعر'],
        ['en' => 'Chose someone else', 'ar' => 'اختار جهة أخرى'],
        ['en' => 'No budget', 'ar' => 'لا توجد ميزانية'],
        ['en' => 'No reply', 'ar' => 'لم يرد'],
        ['en' => 'Not a fit', 'ar' => 'غير مناسب'],
        ['en' => 'Other', 'ar' => 'سبب آخر'],
    ];

    public const DEFAULT_STALE_DAYS = 14;

    public function __construct(private readonly InventoryDb $db)
    {
    }

    /**
     * Seeds the Sales pipeline and the lost reasons once per workspace. Safe
     * under concurrency: the workspace's row is locked while it checks.
     */
    public function ensureDefaults(int $tenantId): void
    {
        $has = $this->db->one('SELECT id FROM crm_pipelines WHERE tenant_id = :tenant_id LIMIT 1', [':tenant_id' => $tenantId]);
        if ($has !== null) {
            return;
        }
        $this->db->transaction(function () use ($tenantId): void {
            if ($this->db->isPostgres()) {
                $this->db->run('SELECT id FROM tenants WHERE id = :tenant_id FOR UPDATE', [':tenant_id' => $tenantId]);
            }
            if ($this->db->one('SELECT id FROM crm_pipelines WHERE tenant_id = :tenant_id LIMIT 1', [':tenant_id' => $tenantId]) !== null) {
                return;
            }
            $pipelineId = $this->insertPipeline($tenantId, self::DEFAULT_PIPELINE, 0, true, null, null);
            foreach (self::DEFAULT_STAGES as $position => $stage) {
                $this->insertStage($tenantId, $pipelineId, $stage['name'], $position, $stage['probability_bp'], self::DEFAULT_STALE_DAYS);
            }
            if ($this->db->one('SELECT id FROM crm_lost_reasons WHERE tenant_id = :tenant_id LIMIT 1', [':tenant_id' => $tenantId]) === null) {
                foreach (self::DEFAULT_LOST_REASONS as $position => $name) {
                    $this->db->insert(
                        'INSERT INTO crm_lost_reasons (tenant_id, name, names, position) VALUES (:tenant_id, :name, :names, :position)',
                        [':tenant_id' => $tenantId, ':name' => $name['en'], ':names' => LocalizedText::encode($name), ':position' => $position]
                    );
                }
            }
        });
    }

    // ── pipelines ────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> each pipeline with its open stages (and its archived ones with `$archivedStages`) */
    public function list(int $tenantId, bool $includeArchived = false, bool $archivedStages = false): array
    {
        $this->ensureDefaults($tenantId);
        $rows = $this->db->all(
            'SELECT id, name, names, position, is_default, currency, owner_plugin, archived_at
               FROM crm_pipelines WHERE tenant_id = :tenant_id' . ($includeArchived ? '' : ' AND archived_at IS NULL') . '
              ORDER BY position, id',
            [':tenant_id' => $tenantId]
        );
        $stages = [];
        foreach ($this->db->all(
            'SELECT id, pipeline_id, name, names, position, probability_bp, stale_after_days, archived_at
               FROM crm_stages WHERE tenant_id = :tenant_id' . ($archivedStages ? '' : ' AND archived_at IS NULL') . '
              ORDER BY position, id',
            [':tenant_id' => $tenantId]
        ) as $s) {
            $stages[(int) $s['pipeline_id']][] = self::presentStage($s);
        }

        return array_map(static fn (array $p): array => self::presentPipeline($p) + ['stages' => $stages[(int) $p['id']] ?? []], $rows);
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        foreach ($this->list($tenantId, true) as $pipeline) {
            if ($pipeline['id'] === $id) {
                return $pipeline;
            }
        }
        throw CrmRejectedException::notFound('Pipeline');
    }

    /** The default pipeline's id. */
    public function defaultId(int $tenantId): int
    {
        $this->ensureDefaults($tenantId);
        $row = $this->db->one(
            'SELECT id FROM crm_pipelines WHERE tenant_id = :tenant_id AND archived_at IS NULL ORDER BY is_default DESC, position, id LIMIT 1',
            [':tenant_id' => $tenantId]
        ) ?? throw new CrmRejectedException('There is no pipeline to add deals to. Add one in Settings, Pipelines.', 409, ['code' => 'no_pipeline']);

        return (int) $row['id'];
    }

    /**
     * @param array<string, mixed> $data `name` (text or {en, ar}), `currency`, `stages` (each `name`, `probability`, `stale_after_days`)
     * @return array<string, mixed>
     */
    public function create(int $tenantId, array $data, ?string $ownerPlugin = null): array
    {
        $this->ensureDefaults($tenantId);
        $name = self::name($data['name'] ?? null, 'name');
        $currency = self::currency($data['currency'] ?? null);
        $stages = $data['stages'] ?? null;
        if ($stages === null) {
            $stages = array_map(static fn (array $s): array => ['name' => $s['name'], 'probability' => intdiv($s['probability_bp'], 100)], self::DEFAULT_STAGES);
        }
        if (!is_array($stages) || !array_is_list($stages) || $stages === [] || count($stages) > self::MAX_STAGES) {
            throw CrmRejectedException::field('stages', 'stages is a list of 1 to ' . self::MAX_STAGES . ' stages');
        }
        $parsed = [];
        foreach ($stages as $i => $stage) {
            if (!is_array($stage)) {
                throw CrmRejectedException::field("stages.{$i}", 'Each stage has a name', code: 'name_empty');
            }
            $parsed[] = self::stageFields($stage, "stages.{$i}", true);
        }
        $count = (int) ($this->db->one('SELECT COUNT(*) AS n FROM crm_pipelines WHERE tenant_id = :tenant_id AND archived_at IS NULL', [':tenant_id' => $tenantId])['n'] ?? 0);
        if ($count >= self::MAX_PIPELINES) {
            throw new CrmRejectedException('A workspace can have up to ' . self::MAX_PIPELINES . ' pipelines', 422, ['code' => 'most_pipelines', 'max' => self::MAX_PIPELINES]);
        }
        $id = $this->db->transaction(function () use ($tenantId, $name, $currency, $parsed, $ownerPlugin): int {
            $position = (int) ($this->db->one('SELECT COALESCE(MAX(position), -1) + 1 AS p FROM crm_pipelines WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId])['p'] ?? 0);
            $id = $this->insertPipeline($tenantId, $name, $position, false, $currency, $ownerPlugin);
            foreach ($parsed as $i => $stage) {
                $this->insertStage($tenantId, $id, $stage['name'] ?? [], $i, $stage['probability_bp'] ?? 0, array_key_exists('stale_after_days', $stage) ? $stage['stale_after_days'] : self::DEFAULT_STALE_DAYS);
            }

            return $id;
        });

        return $this->get($tenantId, $id);
    }

    /**
     * @param array<string, mixed> $changes `name`, `currency`, `is_default` (true only), `position`
     * @return array<string, mixed>
     */
    public function update(int $tenantId, int $id, array $changes): array
    {
        $pipeline = $this->get($tenantId, $id);
        $set = [];
        $params = [':tenant_id' => $tenantId, ':id' => $id];
        if (array_key_exists('name', $changes)) {
            $name = self::name($changes['name'], 'name', is_string($changes['name']) ? $pipeline['names'] : []);
            $set[] = 'name = :name, names = :names';
            $params[':name'] = $name['en'] ?? $name['ar'] ?? '';
            $params[':names'] = LocalizedText::encode($name);
        }
        if (array_key_exists('currency', $changes)) {
            $set[] = 'currency = :currency';
            $params[':currency'] = self::currency($changes['currency']);
        }
        if (array_key_exists('position', $changes)) {
            if (!is_int($changes['position']) || $changes['position'] < 0 || $changes['position'] > 1000) {
                throw CrmRejectedException::field('position', 'position is a whole number from 0');
            }
            $set[] = 'position = :position';
            $params[':position'] = $changes['position'];
        }
        $makeDefault = false;
        if (array_key_exists('is_default', $changes)) {
            if ($changes['is_default'] !== true) {
                throw CrmRejectedException::field('is_default', 'Choose another pipeline as the default instead', code: 'choose_default');
            }
            if ($pipeline['archived_at'] !== null) {
                throw CrmRejectedException::field('is_default', 'An archived pipeline can\'t be the default', 409, code: 'default_archived');
            }
            $makeDefault = true;
        }
        $this->db->transaction(function () use ($set, $params, $makeDefault, $tenantId, $id): void {
            if ($set !== []) {
                $this->db->run('UPDATE crm_pipelines SET ' . implode(', ', $set) . ', updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', $params);
            }
            if ($makeDefault) {
                $this->db->run('UPDATE crm_pipelines SET is_default = (id = :id), updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId, ':id' => $id]);
            }
        });

        return $this->get($tenantId, $id);
    }

    /**
     * Archives a pipeline with no open deals; the default can't be archived.
     *
     * @return array<string, mixed>
     */
    public function archive(int $tenantId, int $id): array
    {
        $pipeline = $this->get($tenantId, $id);
        if ($pipeline['is_default']) {
            throw new CrmRejectedException('Make another pipeline the default before archiving this one', 409, ['code' => 'default']);
        }
        $open = $this->openDeals($tenantId, 'pipeline_id', $id);
        if ($open > 0) {
            throw new CrmRejectedException("This pipeline has {$open} open deals. Move or close them first.", 409, ['code' => 'pipeline_has_deals', 'open_deals' => $open]);
        }
        $this->db->run('UPDATE crm_pipelines SET archived_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);

        return $this->get($tenantId, $id);
    }

    /** @return array<string, mixed> */
    public function restore(int $tenantId, int $id): array
    {
        $this->get($tenantId, $id);
        $this->db->run('UPDATE crm_pipelines SET archived_at = NULL, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);

        return $this->get($tenantId, $id);
    }

    // ── stages ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $data `name`, `probability` (0-100), `stale_after_days` (null: never), `position`
     * @return array<string, mixed> the pipeline
     */
    public function addStage(int $tenantId, int $pipelineId, array $data): array
    {
        $pipeline = $this->get($tenantId, $pipelineId);
        if (count($pipeline['stages']) >= self::MAX_STAGES) {
            throw new CrmRejectedException('A pipeline can have up to ' . self::MAX_STAGES . ' stages', 422, ['code' => 'most_stages', 'max' => self::MAX_STAGES]);
        }
        $stage = self::stageFields($data, '', true);
        $position = array_key_exists('position', $data) ? self::position($data['position']) : count($pipeline['stages']);
        $this->db->transaction(function () use ($tenantId, $pipelineId, $stage, $position): void {
            $this->db->run(
                'UPDATE crm_stages SET position = position + 1 WHERE tenant_id = :tenant_id AND pipeline_id = :pipeline_id AND position >= :position',
                [':tenant_id' => $tenantId, ':pipeline_id' => $pipelineId, ':position' => $position]
            );
            $this->insertStage($tenantId, $pipelineId, $stage['name'] ?? [], $position, $stage['probability_bp'] ?? 0, array_key_exists('stale_after_days', $stage) ? $stage['stale_after_days'] : self::DEFAULT_STALE_DAYS);
        });

        return $this->get($tenantId, $pipelineId);
    }

    /**
     * @param array<string, mixed> $changes `name`, `probability`, `stale_after_days`
     * @return array<string, mixed> the pipeline
     */
    public function updateStage(int $tenantId, int $stageId, array $changes): array
    {
        $stage = $this->stage($tenantId, $stageId);
        $fields = self::stageFields($changes, '', false, $stage['names']);
        $set = [];
        $params = [':tenant_id' => $tenantId, ':id' => $stageId];
        if (isset($fields['name'])) {
            $set[] = 'name = :name, names = :names';
            $params[':name'] = $fields['name']['en'] ?? $fields['name']['ar'] ?? '';
            $params[':names'] = LocalizedText::encode($fields['name']);
        }
        if (array_key_exists('probability_bp', $fields)) {
            $set[] = 'probability_bp = :probability';
            $params[':probability'] = $fields['probability_bp'];
        }
        if (array_key_exists('stale_after_days', $fields)) {
            $set[] = 'stale_after_days = :stale';
            $params[':stale'] = $fields['stale_after_days'];
        }
        if ($set !== []) {
            $this->db->run('UPDATE crm_stages SET ' . implode(', ', $set) . ', updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', $params);
        }

        return $this->get($tenantId, $stage['pipeline_id']);
    }

    /**
     * Puts a pipeline's open stages in the order given (every open stage, once).
     *
     * @param mixed $stageIds
     * @return array<string, mixed> the pipeline
     */
    public function reorderStages(int $tenantId, int $pipelineId, mixed $stageIds): array
    {
        $pipeline = $this->get($tenantId, $pipelineId);
        $current = array_map(static fn (array $s): int => $s['id'], $pipeline['stages']);
        if (!is_array($stageIds) || !array_is_list($stageIds) || count($stageIds) !== count($current)
            || array_diff($current, $stageIds) !== [] || count(array_unique($stageIds)) !== count($stageIds)) {
            throw CrmRejectedException::field('stage_ids', 'stage_ids lists every open stage of the pipeline once, in the new order', code: 'stages_changed');
        }
        $this->db->transaction(function () use ($tenantId, $stageIds): void {
            foreach ($stageIds as $position => $id) {
                $this->db->run('UPDATE crm_stages SET position = :position, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', [':position' => $position, ':tenant_id' => $tenantId, ':id' => (int) $id]);
            }
        });

        return $this->get($tenantId, $pipelineId);
    }

    /**
     * Archives a stage. Its open deals move to `$moveToStageId` (an open stage
     * of the same pipeline), each with its move recorded; without one, a
     * stage with open deals is refused with their count.
     *
     * @return array<string, mixed> the pipeline
     */
    public function archiveStage(int $tenantId, int $stageId, ?int $moveToStageId, ?int $actor): array
    {
        $stage = $this->stage($tenantId, $stageId);
        if ($stage['archived_at'] !== null) {
            return $this->get($tenantId, $stage['pipeline_id']);
        }
        $pipeline = $this->get($tenantId, $stage['pipeline_id']);
        if (count($pipeline['stages']) <= 1) {
            throw new CrmRejectedException('A pipeline needs at least one stage', 409, ['code' => 'last_stage']);
        }
        $open = $this->openDeals($tenantId, 'stage_id', $stageId);
        if ($open > 0) {
            if ($moveToStageId === null) {
                throw new CrmRejectedException("This stage has {$open} open deals. Choose a stage to move them to.", 409, ['code' => 'stage_has_deals', 'open_deals' => $open]);
            }
            $target = $this->stage($tenantId, $moveToStageId);
            if ($target['pipeline_id'] !== $stage['pipeline_id'] || $target['archived_at'] !== null || $target['id'] === $stageId) {
                throw CrmRejectedException::field('move_to_stage_id', 'Move them to another open stage of the same pipeline', code: 'choose_stage');
            }
        }
        $this->db->transaction(function () use ($tenantId, $stageId, $stage, $moveToStageId, $open, $actor): void {
            if ($open > 0) {
                $deals = $this->db->all(
                    "SELECT id, value_minor, currency FROM crm_deals WHERE tenant_id = :tenant_id AND stage_id = :stage_id AND status = 'open'",
                    [':tenant_id' => $tenantId, ':stage_id' => $stageId]
                );
                foreach ($deals as $deal) {
                    $this->db->insert(
                        "INSERT INTO crm_deal_moves (tenant_id, deal_id, from_pipeline_id, to_pipeline_id, from_stage_id, to_stage_id, from_status, to_status, value_minor, currency, moved_by_profile_id)
                         VALUES (:tenant_id, :deal_id, :from_pipeline, :to_pipeline, :from_stage, :to_stage, 'open', 'open', :value, :currency, :actor)",
                        [':tenant_id' => $tenantId, ':deal_id' => (int) $deal['id'], ':from_pipeline' => $stage['pipeline_id'], ':to_pipeline' => $stage['pipeline_id'], ':from_stage' => $stageId,
                            ':to_stage' => $moveToStageId, ':value' => (int) $deal['value_minor'], ':currency' => (string) $deal['currency'], ':actor' => $actor]
                    );
                }
                $this->db->run(
                    "UPDATE crm_deals SET stage_id = :to_stage, stage_entered_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                      WHERE tenant_id = :tenant_id AND stage_id = :stage_id AND status = 'open'",
                    [':to_stage' => $moveToStageId, ':tenant_id' => $tenantId, ':stage_id' => $stageId]
                );
            }
            $this->db->run('UPDATE crm_stages SET archived_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $stageId]);
        });

        return $this->get($tenantId, $stage['pipeline_id']);
    }

    /** @return array<string, mixed> */
    public function stage(int $tenantId, int $stageId): array
    {
        $row = $this->db->one(
            'SELECT id, pipeline_id, name, names, position, probability_bp, stale_after_days, archived_at FROM crm_stages WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $stageId]
        ) ?? throw CrmRejectedException::notFound('Stage');

        return self::presentStage($row);
    }

    /** The first open stage of a pipeline. */
    public function firstStageId(int $tenantId, int $pipelineId): int
    {
        $row = $this->db->one(
            'SELECT id FROM crm_stages WHERE tenant_id = :tenant_id AND pipeline_id = :pipeline_id AND archived_at IS NULL ORDER BY position, id LIMIT 1',
            [':tenant_id' => $tenantId, ':pipeline_id' => $pipelineId]
        ) ?? throw new CrmRejectedException('This pipeline has no stages. Add one in Settings, Pipelines.', 409, ['code' => 'no_stages']);

        return (int) $row['id'];
    }

    // ── lost reasons ─────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function lostReasons(int $tenantId, bool $includeArchived = false): array
    {
        $this->ensureDefaults($tenantId);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'names' => LocalizedText::decode($r['names']),
            'position' => (int) $r['position'],
            'archived_at' => is_string($r['archived_at']) ? $r['archived_at'] : null,
        ], $this->db->all(
            'SELECT id, name, names, position, archived_at FROM crm_lost_reasons WHERE tenant_id = :tenant_id'
                . ($includeArchived ? '' : ' AND archived_at IS NULL') . ' ORDER BY position, id',
            [':tenant_id' => $tenantId]
        ));
    }

    /** @return array<string, mixed> */
    public function lostReason(int $tenantId, int $id, bool $openOnly = false): array
    {
        foreach ($this->lostReasons($tenantId, true) as $reason) {
            if ($reason['id'] === $id && (!$openOnly || $reason['archived_at'] === null)) {
                return $reason;
            }
        }
        throw CrmRejectedException::field('lost_reason_id', 'Choose one of the workspace\'s reasons', code: 'why_lost');
    }

    /** @return list<array<string, mixed>> */
    public function addLostReason(int $tenantId, mixed $name): array
    {
        $label = self::name($name, 'name');
        $this->ensureDefaults($tenantId);
        $position = (int) ($this->db->one('SELECT COALESCE(MAX(position), -1) + 1 AS p FROM crm_lost_reasons WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId])['p'] ?? 0);
        $this->db->insert(
            'INSERT INTO crm_lost_reasons (tenant_id, name, names, position) VALUES (:tenant_id, :name, :names, :position)',
            [':tenant_id' => $tenantId, ':name' => $label['en'] ?? $label['ar'] ?? '', ':names' => LocalizedText::encode($label), ':position' => $position]
        );

        return $this->lostReasons($tenantId, true);
    }

    /**
     * @param array<string, mixed> $changes `name`, `archived` (bool)
     * @return list<array<string, mixed>>
     */
    public function updateLostReason(int $tenantId, int $id, array $changes): array
    {
        $reason = $this->lostReason($tenantId, $id);
        if (array_key_exists('name', $changes)) {
            $label = self::name($changes['name'], 'name', is_string($changes['name']) ? $reason['names'] : []);
            $this->db->run(
                'UPDATE crm_lost_reasons SET name = :name, names = :names WHERE tenant_id = :tenant_id AND id = :id',
                [':name' => $label['en'] ?? $label['ar'] ?? '', ':names' => LocalizedText::encode($label), ':tenant_id' => $tenantId, ':id' => $id]
            );
        }
        if (array_key_exists('archived', $changes)) {
            if (!is_bool($changes['archived'])) {
                throw CrmRejectedException::field('archived', 'archived is true or false');
            }
            $this->db->run(
                'UPDATE crm_lost_reasons SET archived_at = ' . ($changes['archived'] ? 'CURRENT_TIMESTAMP' : 'NULL') . ' WHERE tenant_id = :tenant_id AND id = :id',
                [':tenant_id' => $tenantId, ':id' => $id]
            );
        }

        return $this->lostReasons($tenantId, true);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @param array<string, string> $name */
    private function insertPipeline(int $tenantId, array $name, int $position, bool $isDefault, ?string $currency, ?string $ownerPlugin): int
    {
        return $this->db->insert(
            'INSERT INTO crm_pipelines (tenant_id, name, names, position, is_default, currency, owner_plugin)
             VALUES (:tenant_id, :name, :names, :position, :is_default, :currency, :owner_plugin)',
            [':tenant_id' => $tenantId, ':name' => $name['en'] ?? $name['ar'] ?? '', ':names' => LocalizedText::encode($name),
                ':position' => $position, ':is_default' => $isDefault, ':currency' => $currency, ':owner_plugin' => $ownerPlugin]
        );
    }

    /** @param array<string, string> $name */
    private function insertStage(int $tenantId, int $pipelineId, array $name, int $position, int $probabilityBp, ?int $staleDays): int
    {
        return $this->db->insert(
            'INSERT INTO crm_stages (tenant_id, pipeline_id, name, names, position, probability_bp, stale_after_days)
             VALUES (:tenant_id, :pipeline_id, :name, :names, :position, :probability, :stale)',
            [':tenant_id' => $tenantId, ':pipeline_id' => $pipelineId, ':name' => $name['en'] ?? $name['ar'] ?? '',
                ':names' => LocalizedText::encode($name), ':position' => $position, ':probability' => $probabilityBp, ':stale' => $staleDays]
        );
    }

    private function openDeals(int $tenantId, string $column, int $id): int
    {
        $column = $column === 'pipeline_id' ? 'pipeline_id' : 'stage_id';

        return (int) ($this->db->one(
            "SELECT COUNT(*) AS n FROM crm_deals WHERE tenant_id = :tenant_id AND {$column} = :id AND status = 'open' AND archived_at IS NULL",
            [':tenant_id' => $tenantId, ':id' => $id]
        )['n'] ?? 0);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $existingNames
     * @return array{name?: array<string, string>, probability_bp?: int, stale_after_days?: ?int}
     */
    private static function stageFields(array $data, string $prefix, bool $nameRequired, array $existingNames = []): array
    {
        $field = static fn (string $f): string => $prefix === '' ? $f : "{$prefix}.{$f}";
        $out = [];
        if ($nameRequired || array_key_exists('name', $data)) {
            $out['name'] = self::name($data['name'] ?? null, $field('name'), is_string($data['name'] ?? null) ? $existingNames : []);
        }
        if (array_key_exists('probability', $data)) {
            $p = $data['probability'];
            if (!is_int($p) || $p < 0 || $p > 100) {
                throw CrmRejectedException::field($field('probability'), 'probability is a whole percentage from 0 to 100', code: 'percentage');
            }
            $out['probability_bp'] = $p * 100;
        }
        if (array_key_exists('stale_after_days', $data)) {
            $d = $data['stale_after_days'];
            if ($d !== null && (!is_int($d) || $d < 1 || $d > 365)) {
                throw CrmRejectedException::field($field('stale_after_days'), 'stale_after_days is 1 to 365 days, or null for never', code: 'stale_days');
            }
            $out['stale_after_days'] = $d;
        }

        return $out;
    }

    /**
     * @param array<string, string> $existing kept when only English is sent
     * @return array<string, string>
     */
    private static function name(mixed $raw, string $field, array $existing = []): array
    {
        try {
            $label = LocalizedText::label($raw, $field);
        } catch (LocalizedTextRejected) {
            throw CrmRejectedException::field($field, 'Give it a name', code: 'name_empty');
        }
        if (is_string($raw)) {
            $label += $existing;
        }
        foreach ($label as $text) {
            if (mb_strlen($text) > self::NAME_MAX) {
                throw CrmRejectedException::field($field, 'A name is ' . self::NAME_MAX . ' characters or fewer', code: 'text_long', values: ['max' => self::NAME_MAX]);
            }
        }

        return $label;
    }

    private static function currency(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('/^[A-Z]{3}$/', $value) !== 1) {
            throw CrmRejectedException::field('currency', 'currency is a three-letter code such as USD or JOD, or null for the workspace\'s', code: 'currency_wrong');
        }

        return $value;
    }

    private static function position(mixed $value): int
    {
        if (!is_int($value) || $value < 0 || $value > 1000) {
            throw CrmRejectedException::field('position', 'position is a whole number from 0');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function presentPipeline(array $p): array
    {
        return [
            'id' => (int) $p['id'],
            'name' => (string) $p['name'],
            'names' => LocalizedText::decode($p['names']),
            'position' => (int) $p['position'],
            'is_default' => DbBool::of($p['is_default']),
            'currency' => is_string($p['currency']) && $p['currency'] !== '' ? $p['currency'] : null,
            'owner_plugin' => is_string($p['owner_plugin']) ? $p['owner_plugin'] : null,
            'archived_at' => is_string($p['archived_at']) ? $p['archived_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    private static function presentStage(array $s): array
    {
        return [
            'id' => (int) $s['id'],
            'pipeline_id' => (int) $s['pipeline_id'],
            'name' => (string) $s['name'],
            'names' => LocalizedText::decode($s['names']),
            'position' => (int) $s['position'],
            'probability' => intdiv((int) $s['probability_bp'], 100),
            'stale_after_days' => InventoryDb::int($s['stale_after_days']),
            'archived_at' => is_string($s['archived_at']) ? $s['archived_at'] : null,
        ];
    }
}
