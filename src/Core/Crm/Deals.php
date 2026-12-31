<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\Sql\SequenceAllocator;

/**
 * Deals in the sales pipeline (WHIT-1451, design section 42 §6, register
 * CR.9-CR.16).
 *
 * A deal is one chance to sell to a customer: a title, a value in its own
 * currency (CU.1-CU.4, minor units), a pipeline and an open stage, a chance
 * (the stage's unless set), an expected close date, an owner, the main
 * contact and company, and more people with roles. Its status is `open`,
 * `won` or `lost`; won and lost are never stages (CR.7).
 *
 * Every stage or status change writes one append-only `crm_deal_moves` row
 * in the same transaction (CR.11). Moving to another stage passes the filter
 * hook `crm.deal.stage_changing` and closing passes `crm.deal.closing`; a
 * refusal is a 409 with the plugin's reason.
 *
 * WHO SEES WHAT: every read and write takes a {@see DealViewer}. With
 * `crm.own_deals_only` on, a person without `deals:manage` sees and changes
 * only deals they own; another deal answers 404, the same as one that does
 * not exist (CR.16).
 *
 * ORDER IN A COLUMN: `rank` is a fractional key ({@see Rank}), so dropping a
 * card between two others writes only that card.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Deals
{
    /** The custom fields record type of deals (design section 42 §10.3). */
    public const RECORD_TYPE = 'crm.deal';
    /** Field keys a workspace's own field can't take: the deal's own fields. */
    public const RESERVED_KEYS = ['id', 'number', 'title', 'pipeline', 'stage', 'status', 'value', 'currency', 'probability', 'owner', 'contact', 'company', 'source'];
    public const STATUSES = ['open', 'won', 'lost'];
    public const SOURCES = ['manual', 'lead', 'form', 'chat', 'import', 'agent'];
    public const SORTS = ['updated', 'created', 'value', 'expected_close', 'title', 'board'];
    public const MAX_PEOPLE = 50;
    private const TITLE_MAX = 200;
    private const VALUE_MAX = 999_999_999_999_999;

    private const COLUMNS = 'd.id, d.number, d.title, d.pipeline_id, d.stage_id, d.status, d.value_minor, d.currency, d.probability_bp,
        d.expected_close_on, d.owner_profile_id, d.contact_id, d.company_id, d.lead_id, d.source, d.lost_reason_id, d.lost_note,
        d.closed_at, d.closed_by_profile_id, d.stage_entered_at, d.last_activity_at, d.next_activity_at, d.rank,
        d.created_by_profile_id, d.agent_id, d.on_behalf_of_profile_id, d.external_ref, d.owner_plugin, d.archived_at,
        d.win_route_id, d.win_value_minor,
        d.created_at, d.updated_at,
        s.name AS stage_name, s.names AS stage_names, s.probability_bp AS stage_probability_bp, s.stale_after_days AS stage_stale_after_days,
        s.position AS stage_position,
        p.name AS pipeline_name, p.names AS pipeline_names,
        c.name AS contact_name, c.kind AS contact_kind, co.name AS company_name,
        po.display_name AS owner_name';

    private const FROM = 'crm_deals d
        JOIN crm_stages s ON s.tenant_id = d.tenant_id AND s.id = d.stage_id
        JOIN crm_pipelines p ON p.tenant_id = d.tenant_id AND p.id = d.pipeline_id
        LEFT JOIN contacts c ON c.tenant_id = d.tenant_id AND c.id = d.contact_id
        LEFT JOIN contacts co ON co.tenant_id = d.tenant_id AND co.id = d.company_id
        LEFT JOIN profiles po ON po.id = d.owner_profile_id';

    /**
     * @param \Closure(int): string $defaultCurrency the workspace's currency
     * @param \Closure(): \DateTimeImmutable|null $clock
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Pipelines $pipelines,
        private readonly SequenceAllocator $sequences,
        private readonly \Closure $defaultCurrency,
        private readonly ?HookManager $hooks = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** @var (\Closure(int, ?int, array<string, mixed>, int): ?int)|null tenant, actor, deal row, value → the route a win waits on */
    private ?\Closure $winRoutes = null;

    /**
     * Wired after construction (WHIT-1459): the route a win travels when the
     * workspace chose one (`crm.won_route_template_id`). It answers the route's
     * id, or null when there is nothing to approve.
     *
     * @param \Closure(int, ?int, array<string, mixed>, int): ?int $routes
     */
    public function useWinRoutes(\Closure $routes): void
    {
        $this->winRoutes = $routes;
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $filter `pipeline_id`, `stage_id`, `status`, `owner_profile_id`, `contact_id` (as main contact, company or person on the deal), `company_id`, `q`, `close_from`, `close_to`, `archived` (bool), `sort`, `direction`
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, DealViewer $viewer, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $this->pipelines->ensureDefaults($tenantId);
        [$visible, $params] = $viewer->where();
        $where = ['d.tenant_id = :tenant_id'];
        $params[':tenant_id'] = $tenantId;
        $where[] = ($filter['archived'] ?? false) === true ? 'd.archived_at IS NOT NULL' : 'd.archived_at IS NULL';
        foreach (['pipeline_id', 'stage_id', 'owner_profile_id', 'company_id'] as $key) {
            if (($filter[$key] ?? null) !== null) {
                if (!is_int($filter[$key])) {
                    throw CrmRejectedException::field($key, "{$key} is a whole number");
                }
                $where[] = "d.{$key} = :{$key}";
                $params[":{$key}"] = $filter[$key];
            }
        }
        if (($filter['contact_id'] ?? null) !== null) {
            if (!is_int($filter['contact_id'])) {
                throw CrmRejectedException::field('contact_id', 'contact_id is a whole number');
            }
            $where[] = '(d.contact_id = :contact_id OR d.company_id = :contact_id_company OR EXISTS (
                SELECT 1 FROM crm_deal_contacts dc WHERE dc.tenant_id = d.tenant_id AND dc.deal_id = d.id AND dc.contact_id = :contact_id_person))';
            $params[':contact_id'] = $filter['contact_id'];
            $params[':contact_id_company'] = $filter['contact_id'];
            $params[':contact_id_person'] = $filter['contact_id'];
        }
        if (($filter['status'] ?? null) !== null) {
            if (!in_array($filter['status'], self::STATUSES, true)) {
                throw CrmRejectedException::field('status', 'status is one of ' . implode(', ', self::STATUSES));
            }
            $where[] = 'd.status = :status';
            $params[':status'] = $filter['status'];
        }
        foreach (['close_from' => '>=', 'close_to' => '<='] as $key => $op) {
            if (($filter[$key] ?? null) !== null) {
                $where[] = "d.expected_close_on {$op} :{$key}";
                $params[":{$key}"] = self::date($filter[$key], $key);
            }
        }
        if (is_string($filter['q'] ?? null) && trim($filter['q']) !== '') {
            $q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($filter['q']))) . '%';
            $where[] = "(LOWER(d.title) LIKE :q ESCAPE '\\' OR LOWER(d.number) LIKE :q_number ESCAPE '\\'
                OR LOWER(COALESCE(c.name, '')) LIKE :q_contact ESCAPE '\\' OR LOWER(COALESCE(co.name, '')) LIKE :q_company ESCAPE '\\')";
            $params[':q'] = $q;
            $params[':q_number'] = $q;
            $params[':q_contact'] = $q;
            $params[':q_company'] = $q;
        }
        $sort = $filter['sort'] ?? 'updated';
        if (!in_array($sort, self::SORTS, true)) {
            throw CrmRejectedException::field('sort', 'sort is one of ' . implode(', ', self::SORTS));
        }
        $direction = ($filter['direction'] ?? null) === 'asc' ? 'ASC' : (($filter['direction'] ?? null) === 'desc' ? 'DESC' : null);
        $order = match ($sort) {
            'board' => 's.position, s.id, d.rank, d.id',
            'created' => 'd.created_at ' . ($direction ?? 'DESC') . ', d.id ' . ($direction ?? 'DESC'),
            'value' => 'd.value_minor ' . ($direction ?? 'DESC') . ', d.id DESC',
            'expected_close' => 'd.expected_close_on IS NULL, d.expected_close_on ' . ($direction ?? 'ASC') . ', d.id',
            'title' => 'LOWER(d.title) ' . ($direction ?? 'ASC') . ', d.id',
            default => 'd.updated_at ' . ($direction ?? 'DESC') . ', d.id ' . ($direction ?? 'DESC'),
        };
        $whereSql = implode(' AND ', $where) . $visible;
        $total = (int) ($this->db->one('SELECT COUNT(*) AS n FROM ' . self::FROM . ' WHERE ' . $whereSql, $params)['n'] ?? 0);
        $rows = $this->db->all(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::FROM . ' WHERE ' . $whereSql . ' ORDER BY ' . $order . ' LIMIT :limit OFFSET :offset',
            $params + [':limit' => max(1, min(500, $limit)), ':offset' => max(0, $offset)]
        );

        return ['data' => array_map(fn (array $r): array => $this->present($r), $rows), 'total' => $total];
    }

    /**
     * Open deals of a pipeline per stage: count, value and weighted value,
     * one line per currency (CR.10, CR.19).
     *
     * @return array{pipeline_id: int, stages: list<array{stage_id: int, count: int, totals: list<array{currency: string, count: int, value_minor: int, weighted_minor: int}>}>}
     */
    public function summary(int $tenantId, DealViewer $viewer, int $pipelineId, ?int $ownerProfileId = null): array
    {
        $pipeline = $this->pipelines->get($tenantId, $pipelineId);
        [$visible, $params] = $viewer->where();
        $params += [':tenant_id' => $tenantId, ':pipeline_id' => $pipelineId];
        $owner = '';
        if ($ownerProfileId !== null) {
            $owner = ' AND d.owner_profile_id = :owner_profile_id';
            $params[':owner_profile_id'] = $ownerProfileId;
        }
        $rows = $this->db->all(
            "SELECT d.stage_id, d.currency, COUNT(*) AS n, SUM(d.value_minor) AS value_minor,
                    SUM(d.value_minor * COALESCE(d.probability_bp, s.probability_bp)) AS weighted_bp
               FROM crm_deals d JOIN crm_stages s ON s.tenant_id = d.tenant_id AND s.id = d.stage_id
              WHERE d.tenant_id = :tenant_id AND d.pipeline_id = :pipeline_id AND d.status = 'open' AND d.archived_at IS NULL{$owner}{$visible}
              GROUP BY d.stage_id, d.currency ORDER BY d.stage_id, d.currency",
            $params
        );
        $byStage = [];
        foreach ($rows as $r) {
            $byStage[(int) $r['stage_id']][] = [
                'currency' => (string) $r['currency'],
                'count' => (int) $r['n'],
                'value_minor' => (int) $r['value_minor'],
                'weighted_minor' => self::divideRounded((int) $r['weighted_bp'], 10000),
            ];
        }
        $stages = [];
        foreach ($pipeline['stages'] as $stage) {
            $totals = $byStage[$stage['id']] ?? [];
            $stages[] = ['stage_id' => $stage['id'], 'count' => array_sum(array_column($totals, 'count')), 'totals' => $totals];
        }

        return ['pipeline_id' => $pipelineId, 'stages' => $stages];
    }

    /** @return array<string, mixed> the deal with its people and its moves */
    public function get(int $tenantId, DealViewer $viewer, int $id): array
    {
        $deal = $this->present($this->visibleRow($tenantId, $viewer, $id));
        $deal['people'] = array_map(static fn (array $r): array => [
            'contact_id' => (int) $r['contact_id'],
            'name' => (string) $r['name'],
            'kind' => (string) $r['kind'],
            'job_title' => (string) $r['job_title'],
            'email' => (string) $r['email'],
            'mobile' => (string) $r['mobile'],
            'role' => (string) $r['role'],
        ], $this->db->all(
            'SELECT dc.contact_id, dc.role, c.name, c.kind, c.job_title, c.email, c.mobile
               FROM crm_deal_contacts dc JOIN contacts c ON c.tenant_id = dc.tenant_id AND c.id = dc.contact_id
              WHERE dc.tenant_id = :tenant_id AND dc.deal_id = :deal_id ORDER BY dc.position, dc.id',
            [':tenant_id' => $tenantId, ':deal_id' => $id]
        ));
        $deal['moves'] = $this->moves($tenantId, $id);

        return $deal;
    }

    /**
     * The people who can own a deal: the workspace's staff, by name (never
     * its customers).
     *
     * @return list<array{id: int, display_name: string}>
     */
    public function owners(int $tenantId): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'display_name' => (string) $r['display_name']], $this->db->all(
            "SELECT DISTINCT p.id, p.display_name FROM memberships m JOIN profiles p ON p.id = m.profile_id
              WHERE m.tenant_id = :tenant_id AND m.status = 'active' AND m.kind <> 'customer'" . \Whity\Core\Privacy\PrivatePeople::leaveOut('m.profile_id', 'm.tenant_id') . "
              ORDER BY p.display_name, p.id LIMIT 500",
            [':tenant_id' => $tenantId]
        ));
    }

    /** @return list<array<string, mixed>> newest first */
    public function moves(int $tenantId, int $dealId): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'from_pipeline_id' => InventoryDb::int($r['from_pipeline_id']),
            'to_pipeline_id' => InventoryDb::int($r['to_pipeline_id']),
            'from_stage_id' => InventoryDb::int($r['from_stage_id']),
            'from_stage_names' => is_string($r['from_names']) ? LocalizedText::decode($r['from_names']) : null,
            'to_stage_id' => InventoryDb::int($r['to_stage_id']),
            'to_stage_names' => is_string($r['to_names']) ? LocalizedText::decode($r['to_names']) : null,
            'from_status' => is_string($r['from_status']) ? $r['from_status'] : null,
            'to_status' => (string) $r['to_status'],
            'value_minor' => (int) $r['value_minor'],
            'currency' => (string) $r['currency'],
            'lost_reason_id' => InventoryDb::int($r['lost_reason_id']),
            'moved_by_profile_id' => InventoryDb::int($r['moved_by_profile_id']),
            'moved_by_name' => is_string($r['moved_by_name']) ? $r['moved_by_name'] : null,
            'agent_id' => InventoryDb::int($r['agent_id']),
            'on_behalf_of_profile_id' => InventoryDb::int($r['on_behalf_of_profile_id']),
            'moved_at' => (string) $r['moved_at'],
        ], $this->db->all(
            'SELECT m.*, fs.names AS from_names, ts.names AS to_names, pr.display_name AS moved_by_name
               FROM crm_deal_moves m
               LEFT JOIN crm_stages fs ON fs.tenant_id = m.tenant_id AND fs.id = m.from_stage_id
               LEFT JOIN crm_stages ts ON ts.tenant_id = m.tenant_id AND ts.id = m.to_stage_id
               LEFT JOIN profiles pr ON pr.id = m.moved_by_profile_id
              WHERE m.tenant_id = :tenant_id AND m.deal_id = :deal_id ORDER BY m.moved_at DESC, m.id DESC',
            [':tenant_id' => $tenantId, ':deal_id' => $dealId]
        ));
    }

    // ── writing ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $data `title`, `pipeline_id`, `stage_id`, `value_minor`, `currency`, `probability` (0-100 or null), `expected_close_on`, `owner_profile_id`, `contact_id`, `company_id`, `people` (each `contact_id`, `role`)
     * @param array<string, mixed> $meta `agent_id`, `on_behalf_of`, `external_ref`, `source`, `owner_plugin`
     * @return array{deal: array<string, mixed>, repeated: bool}
     */
    public function create(int $tenantId, DealViewer $viewer, ?int $actor, array $data, array $meta = []): array
    {
        $ref = $meta['external_ref'] ?? null;
        if ($ref !== null && (!is_string($ref) || $ref === '' || strlen($ref) > 128)) {
            throw CrmRejectedException::field('external_ref', 'external_ref is text of up to 128 characters');
        }
        if (is_string($ref)) {
            $done = $this->db->one('SELECT id FROM crm_deals WHERE tenant_id = :tenant_id AND external_ref = :ref', [':tenant_id' => $tenantId, ':ref' => $ref]);
            if ($done !== null) {
                return ['deal' => $this->get($tenantId, DealViewer::everyone(), (int) $done['id']), 'repeated' => true];
            }
        }
        $source = $meta['source'] ?? 'manual';
        if (!is_string($source) || preg_match('/^[a-z0-9][a-z0-9_.-]{0,59}$/', $source) !== 1) {
            throw CrmRejectedException::field('source', 'source is a short key such as manual, form or a plugin\'s name');
        }

        $title = self::title($data['title'] ?? null);
        $pipelineId = array_key_exists('pipeline_id', $data) && $data['pipeline_id'] !== null
            ? self::id($data['pipeline_id'], 'pipeline_id') : $this->pipelines->defaultId($tenantId);
        $pipeline = $this->pipelines->get($tenantId, $pipelineId);
        if ($pipeline['archived_at'] !== null) {
            throw CrmRejectedException::field('pipeline_id', 'This pipeline is archived; choose another', code: 'pipeline_archived');
        }
        $stageId = array_key_exists('stage_id', $data) && $data['stage_id'] !== null
            ? $this->openStageOf($tenantId, $pipelineId, self::id($data['stage_id'], 'stage_id'))
            : $this->pipelines->firstStageId($tenantId, $pipelineId);
        $currency = array_key_exists('currency', $data) && $data['currency'] !== null
            ? self::currency($data['currency']) : ($pipeline['currency'] ?? ($this->defaultCurrency)($tenantId));
        $value = array_key_exists('value_minor', $data) ? self::value($data['value_minor']) : 0;
        $probability = array_key_exists('probability', $data) ? self::probability($data['probability']) : null;
        $close = array_key_exists('expected_close_on', $data) && $data['expected_close_on'] !== null
            ? self::date($data['expected_close_on'], 'expected_close_on') : null;
        $owner = array_key_exists('owner_profile_id', $data) && $data['owner_profile_id'] !== null
            ? $this->member($tenantId, $data['owner_profile_id'], 'owner_profile_id') : ($actor ?? $meta['on_behalf_of'] ?? null);
        if ($owner !== null && !$viewer->sees($owner)) {
            throw CrmRejectedException::field('owner_profile_id', 'Here you can only add deals you own', 403, code: 'own_deals_only');
        }
        [$contactId, $companyId] = $this->parties($tenantId, $data['contact_id'] ?? null, $data['company_id'] ?? null);
        $people = array_key_exists('people', $data) ? $this->people($tenantId, $data['people']) : [];

        $id = $this->db->transaction(function () use ($tenantId, $actor, $title, $pipelineId, $stageId, $currency, $value, $probability, $close, $owner, $contactId, $companyId, $people, $source, $ref, $meta): int {
            $number = sprintf('DEAL-%04d', $this->sequences->next($tenantId, 'crm:deal'));
            $id = $this->db->insert(
                "INSERT INTO crm_deals (tenant_id, number, title, pipeline_id, stage_id, status, value_minor, currency, probability_bp,
                        expected_close_on, owner_profile_id, contact_id, company_id, source, rank, created_by_profile_id, agent_id,
                        on_behalf_of_profile_id, external_ref, owner_plugin)
                 VALUES (:tenant_id, :number, :title, :pipeline_id, :stage_id, 'open', :value, :currency, :probability,
                        :close, :owner, :contact_id, :company_id, :source, :rank, :actor, :agent_id,
                        :on_behalf_of, :ref, :owner_plugin)",
                [
                    ':tenant_id' => $tenantId, ':number' => $number, ':title' => $title, ':pipeline_id' => $pipelineId, ':stage_id' => $stageId,
                    ':value' => $value, ':currency' => $currency, ':probability' => $probability, ':close' => $close, ':owner' => $owner,
                    ':contact_id' => $contactId, ':company_id' => $companyId, ':source' => $source, ':rank' => $this->rankAtEnd($tenantId, $stageId),
                    ':actor' => $actor, ':agent_id' => InventoryDb::int($meta['agent_id'] ?? null),
                    ':on_behalf_of' => InventoryDb::int($meta['on_behalf_of'] ?? null), ':ref' => $ref,
                    ':owner_plugin' => is_string($meta['owner_plugin'] ?? null) ? $meta['owner_plugin'] : null,
                ]
            );
            $this->writePeople($tenantId, $id, $people);
            $this->recordMove($tenantId, $id, null, $pipelineId, null, $stageId, null, 'open', $value, $currency, null, $actor, $meta);
            $this->event(Events::CRM_DEAL_CREATED, $tenantId, $id, $actor);

            return $id;
        });

        return ['deal' => $this->get($tenantId, DealViewer::everyone(), $id), 'repeated' => false];
    }

    /**
     * Changes a deal's fields (not its stage or status: {@see move()},
     * {@see win()}, {@see lose()}, {@see reopen()}). Changing the owner needs
     * `deals:manage` or being the owner.
     *
     * @param array<string, mixed> $changes `title`, `value_minor`, `currency`, `probability`, `expected_close_on`, `owner_profile_id`, `contact_id`, `company_id`, `people`
     * @return array<string, mixed>
     */
    public function update(int $tenantId, DealViewer $viewer, int $id, array $changes, ?int $actor): array
    {
        $row = $this->visibleRow($tenantId, $viewer, $id);
        $set = [];
        $params = [':tenant_id' => $tenantId, ':id' => $id];
        $changed = [];
        if (array_key_exists('title', $changes)) {
            $set[] = 'title = :title';
            $params[':title'] = self::title($changes['title']);
            $changed[] = 'title';
        }
        // The value a win was approved or booked at stays; a win taken back opens the deal again.
        $won = $row['status'] === 'won' || $row['win_route_id'] !== null;
        if ($won && ((array_key_exists('value_minor', $changes) && self::value($changes['value_minor']) !== (int) $row['value_minor'])
            || (array_key_exists('currency', $changes) && self::currency($changes['currency']) !== (string) $row['currency']))) {
            throw new CrmRejectedException(
                $row['status'] === 'won' ? 'This deal is won, so its value stays. Reopen it to change the value.' : 'This win is waiting for approval.',
                409,
                ['code' => $row['status'] === 'won' ? 'closed' : 'waiting']
            );
        }
        if (array_key_exists('value_minor', $changes)) {
            $set[] = 'value_minor = :value';
            $params[':value'] = self::value($changes['value_minor']);
            $changed[] = 'value_minor';
        }
        if (array_key_exists('currency', $changes)) {
            $set[] = 'currency = :currency';
            $params[':currency'] = self::currency($changes['currency']);
            $changed[] = 'currency';
        }
        if (array_key_exists('probability', $changes)) {
            $set[] = 'probability_bp = :probability';
            $params[':probability'] = self::probability($changes['probability']);
            $changed[] = 'probability';
        }
        if (array_key_exists('expected_close_on', $changes)) {
            $set[] = 'expected_close_on = :close';
            $params[':close'] = $changes['expected_close_on'] === null ? null : self::date($changes['expected_close_on'], 'expected_close_on');
            $changed[] = 'expected_close_on';
        }
        if (array_key_exists('contact_id', $changes) || array_key_exists('company_id', $changes)) {
            [$contactId, $companyId] = $this->parties(
                $tenantId,
                array_key_exists('contact_id', $changes) ? $changes['contact_id'] : InventoryDb::int($row['contact_id']),
                array_key_exists('company_id', $changes) ? $changes['company_id'] : (array_key_exists('contact_id', $changes) ? null : InventoryDb::int($row['company_id'])),
            );
            $set[] = 'contact_id = :contact_id, company_id = :company_id';
            $params[':contact_id'] = $contactId;
            $params[':company_id'] = $companyId;
            $changed[] = 'contact_id';
        }
        $people = null;
        if (array_key_exists('people', $changes)) {
            $people = $this->people($tenantId, $changes['people']);
            $changed[] = 'people';
        }
        $fromOwner = InventoryDb::int($row['owner_profile_id']);
        $newOwner = $fromOwner;
        if (array_key_exists('owner_profile_id', $changes)) {
            $newOwner = $changes['owner_profile_id'] === null ? null : $this->member($tenantId, $changes['owner_profile_id'], 'owner_profile_id');
            if ($newOwner !== $fromOwner) {
                if (!$viewer->canManage && ($fromOwner === null || $fromOwner !== $viewer->profileId)) {
                    throw CrmRejectedException::field('owner_profile_id', 'Only the deal\'s owner or a manager can hand it to someone else', 403, code: 'not_the_owner');
                }
                $set[] = 'owner_profile_id = :owner';
                $params[':owner'] = $newOwner;
            }
        }
        if ($set === [] && $people === null) {
            return $this->get($tenantId, DealViewer::everyone(), $id);
        }
        $this->db->transaction(function () use ($set, $params, $people, $tenantId, $id, $actor, $changed, $fromOwner, $newOwner): void {
            if ($set !== []) {
                $this->db->run('UPDATE crm_deals SET ' . implode(', ', $set) . ', updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', $params);
            }
            if ($people !== null) {
                $this->db->run('DELETE FROM crm_deal_contacts WHERE tenant_id = :tenant_id AND deal_id = :deal_id', [':tenant_id' => $tenantId, ':deal_id' => $id]);
                $this->writePeople($tenantId, $id, $people);
            }
            if ($changed !== []) {
                $this->event(Events::CRM_DEAL_UPDATED, $tenantId, $id, $actor, ['changed' => $changed]);
            }
            if ($newOwner !== $fromOwner) {
                $this->event(Events::CRM_DEAL_OWNER_CHANGED, $tenantId, $id, $actor, ['from_owner_profile_id' => $fromOwner]);
            }
        });

        // Handed away under own-deals-only: the person no longer sees it.
        return $this->get($tenantId, DealViewer::everyone(), $id);
    }

    /**
     * Moves an open deal: to another stage (or another pipeline's stage), or
     * only to another place in its column. `before_id` / `after_id` name the
     * cards it lands between; without them it goes to the end of the column.
     *
     * @param array<string, mixed> $to `stage_id`, `pipeline_id` (with no stage: its first stage), `before_id`, `after_id`
     * @param array{agent_id?: ?int, on_behalf_of?: ?int} $meta
     * @return array<string, mixed>
     */
    public function move(int $tenantId, DealViewer $viewer, int $id, array $to, ?int $actor, array $meta = []): array
    {
        $row = $this->visibleRow($tenantId, $viewer, $id);
        if ($row['status'] !== 'open') {
            throw new CrmRejectedException('This deal is closed. Reopen it to move it.', 409, ['code' => 'closed']);
        }
        $fromPipeline = (int) $row['pipeline_id'];
        $fromStage = (int) $row['stage_id'];
        $toPipeline = array_key_exists('pipeline_id', $to) && $to['pipeline_id'] !== null ? self::id($to['pipeline_id'], 'pipeline_id') : $fromPipeline;
        if ($toPipeline !== $fromPipeline && $this->pipelines->get($tenantId, $toPipeline)['archived_at'] !== null) {
            throw CrmRejectedException::field('pipeline_id', 'This pipeline is archived; choose another', code: 'pipeline_archived');
        }
        if (array_key_exists('stage_id', $to) && $to['stage_id'] !== null) {
            $toStage = $this->openStageOf($tenantId, $toPipeline, self::id($to['stage_id'], 'stage_id'));
        } elseif ($toPipeline !== $fromPipeline) {
            $toStage = $this->pipelines->firstStageId($tenantId, $toPipeline);
        } else {
            $toStage = $fromStage;
        }
        $rank = $this->rankBetween($tenantId, $toStage, $id, $to['before_id'] ?? null, $to['after_id'] ?? null);
        $stageChanges = $toStage !== $fromStage;

        if ($stageChanges) {
            try {
                $this->hooks?->dispatch(Events::CRM_DEAL_STAGE_CHANGING, [
                    'tenant_id' => $tenantId, 'deal_id' => $id, 'number' => (string) $row['number'],
                    'pipeline_id' => $fromPipeline, 'from_stage_id' => $fromStage, 'to_pipeline_id' => $toPipeline, 'to_stage_id' => $toStage,
                    'value_minor' => (int) $row['value_minor'], 'currency' => (string) $row['currency'], 'acting_profile_id' => $actor,
                ]);
            } catch (HookVetoException $e) {
                throw new CrmRejectedException($e->reason(), 409, ['code' => 'vetoed']);
            }
        }
        $this->db->transaction(function () use ($tenantId, $id, $row, $fromPipeline, $fromStage, $toPipeline, $toStage, $rank, $stageChanges, $actor, $meta): void {
            $this->db->run(
                'UPDATE crm_deals SET pipeline_id = :pipeline_id, stage_id = :stage_id, rank = :rank, updated_at = CURRENT_TIMESTAMP'
                    . ($stageChanges ? ', stage_entered_at = CURRENT_TIMESTAMP' : '') . "
                  WHERE tenant_id = :tenant_id AND id = :id AND status = 'open'",
                [':pipeline_id' => $toPipeline, ':stage_id' => $toStage, ':rank' => $rank, ':tenant_id' => $tenantId, ':id' => $id]
            );
            if ($stageChanges) {
                $this->recordMove($tenantId, $id, $fromPipeline, $toPipeline, $fromStage, $toStage, 'open', 'open', (int) $row['value_minor'], (string) $row['currency'], null, $actor, $meta);
                $this->event(Events::CRM_DEAL_STAGE_CHANGED, $tenantId, $id, $actor, ['from_pipeline_id' => $fromPipeline, 'from_stage_id' => $fromStage]);
            }
        });

        return $this->get($tenantId, $viewer, $id);
    }

    /**
     * Marks an open deal won, optionally with its final value (CR.12).
     *
     * @param array<string, mixed> $data `value_minor`
     * @param array{agent_id?: ?int, on_behalf_of?: ?int} $meta
     * @return array<string, mixed>
     */
    public function win(int $tenantId, DealViewer $viewer, int $id, array $data, ?int $actor, array $meta = []): array
    {
        $row = $this->visibleRow($tenantId, $viewer, $id);
        $value = array_key_exists('value_minor', $data) ? self::value($data['value_minor']) : (int) $row['value_minor'];
        if ($row['win_route_id'] !== null) {
            throw new CrmRejectedException('This win is waiting for approval.', 409, ['code' => 'waiting']);
        }
        // A win the workspace routes waits for its approval; the deal stays open meanwhile (§10.1).
        $routes = $this->winRoutes;
        if ($row['status'] === 'open' && $routes !== null) {
            $routed = $this->db->transaction(function () use ($tenantId, $viewer, $id, $value, $actor, $routes): bool {
                if ($this->db->isPostgres()) {
                    $this->db->run(
                        'SELECT id FROM crm_deals WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE',
                        [':tenant_id' => $tenantId, ':id' => $id]
                    );
                }
                $fresh = $this->visibleRow($tenantId, $viewer, $id);
                if ($fresh['win_route_id'] !== null) {
                    throw new CrmRejectedException('This win is waiting for approval.', 409, ['code' => 'waiting']);
                }
                if ($fresh['status'] !== 'open') {
                    return false;
                }
                $this->closing($tenantId, $fresh, 'won', $value, null, $actor);
                $routeId = $routes($tenantId, $actor, $fresh, $value);
                if ($routeId === null) {
                    return false;
                }
                $updated = $this->db->run(
                    "UPDATE crm_deals SET win_route_id = :route, win_value_minor = :value, updated_at = CURRENT_TIMESTAMP
                      WHERE tenant_id = :tenant_id AND id = :id AND status = 'open' AND win_route_id IS NULL",
                    [':route' => $routeId, ':value' => $value, ':tenant_id' => $tenantId, ':id' => $id]
                );
                if ($updated->rowCount() !== 1) {
                    throw new CrmRejectedException('This win is waiting for approval.', 409, ['code' => 'waiting']);
                }

                return true;
            });

            if ($routed) {
                return $this->get($tenantId, $viewer, $id);
            }
        }

        return $this->close($tenantId, $viewer, $row, 'won', $value, null, '', $actor, $meta);
    }

    /**
     * The route of a pending win was approved: the deal is won, at the value
     * it was put forward with, as the person who decided (WHIT-1459).
     */
    public function approveWin(int $tenantId, int $id, int $routeId, ?int $decidedBy): void
    {
        $row = $this->visibleRow($tenantId, DealViewer::everyone(), $id);
        if ($row['status'] !== 'open' || InventoryDb::int($row['win_route_id']) !== $routeId) {
            return;
        }
        $this->db->run(
            'UPDATE crm_deals SET win_route_id = NULL, win_value_minor = NULL WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        );
        $row['win_route_id'] = null;
        $this->close($tenantId, DealViewer::everyone(), $row, 'won', InventoryDb::int($row['win_value_minor']) ?? (int) $row['value_minor'], null, '', $decidedBy, []);
    }

    /** The route of a pending win was turned down or withdrawn: the deal is simply open again. */
    public function clearWin(int $tenantId, int $id, int $routeId): void
    {
        $this->db->run(
            'UPDATE crm_deals SET win_route_id = NULL, win_value_minor = NULL, updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id AND win_route_id = :route',
            [':tenant_id' => $tenantId, ':id' => $id, ':route' => $routeId]
        );
    }

    /**
     * The row of a deal for the route subject, whoever looks.
     *
     * @return array<string, mixed>|null
     */
    public function row(int $tenantId, int $id): ?array
    {
        return $this->db->one('SELECT ' . self::COLUMNS . ' FROM ' . self::FROM . ' WHERE d.tenant_id = :tenant_id AND d.id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
    }

    /**
     * Marks an open deal lost, with one of the workspace's reasons (CR.12).
     *
     * @param array<string, mixed> $data `lost_reason_id` (required), `note`
     * @param array{agent_id?: ?int, on_behalf_of?: ?int} $meta
     * @return array<string, mixed>
     */
    public function lose(int $tenantId, DealViewer $viewer, int $id, array $data, ?int $actor, array $meta = []): array
    {
        $row = $this->visibleRow($tenantId, $viewer, $id);
        if (!array_key_exists('lost_reason_id', $data) || !is_int($data['lost_reason_id'])) {
            throw CrmRejectedException::field('lost_reason_id', 'Choose why the deal was lost', code: 'why_lost');
        }
        $reason = $this->pipelines->lostReason($tenantId, $data['lost_reason_id'], true);
        $note = $data['note'] ?? '';
        if (!is_string($note) || mb_strlen($note) > 1000) {
            throw CrmRejectedException::field('note', 'note is text of up to 1000 characters', code: 'text_long', values: ['max' => 1000]);
        }

        return $this->close($tenantId, $viewer, $row, 'lost', (int) $row['value_minor'], $reason['id'], trim($note), $actor, $meta);
    }

    /**
     * Opens a won or lost deal again, in the stage it was in (or its
     * pipeline's first open stage when that stage is archived).
     *
     * @param array{agent_id?: ?int, on_behalf_of?: ?int} $meta
     * @return array<string, mixed>
     */
    public function reopen(int $tenantId, DealViewer $viewer, int $id, ?int $actor, array $meta = []): array
    {
        $row = $this->visibleRow($tenantId, $viewer, $id);
        if ($row['status'] === 'open') {
            return $this->get($tenantId, $viewer, $id);
        }
        $pipelineId = (int) $row['pipeline_id'];
        $stageId = (int) $row['stage_id'];
        $stage = $this->pipelines->stage($tenantId, $stageId);
        if ($stage['archived_at'] !== null) {
            $stageId = $this->pipelines->firstStageId($tenantId, $pipelineId);
        }
        $this->db->transaction(function () use ($tenantId, $id, $row, $pipelineId, $stageId, $actor, $meta): void {
            $this->db->run(
                "UPDATE crm_deals SET status = 'open', stage_id = :stage_id, closed_at = NULL, closed_by_profile_id = NULL,
                        lost_reason_id = NULL, lost_note = '', rank = :rank, stage_entered_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                  WHERE tenant_id = :tenant_id AND id = :id AND status <> 'open'",
                [':stage_id' => $stageId, ':rank' => $this->rankAtEnd($tenantId, $stageId), ':tenant_id' => $tenantId, ':id' => $id]
            );
            $this->recordMove($tenantId, $id, $pipelineId, $pipelineId, (int) $row['stage_id'], $stageId, (string) $row['status'], 'open', (int) $row['value_minor'], (string) $row['currency'], null, $actor, $meta);
            $this->event(Events::CRM_DEAL_REOPENED, $tenantId, $id, $actor, ['from_status' => (string) $row['status']]);
        });

        return $this->get($tenantId, $viewer, $id);
    }

    /** Hides a deal made by mistake from the board and lists; it can come back. */
    /** @return array<string, mixed> */
    public function archive(int $tenantId, DealViewer $viewer, int $id, bool $archived): array
    {
        $this->visibleRow($tenantId, $viewer, $id);
        $this->db->run(
            'UPDATE crm_deals SET archived_at = ' . ($archived ? 'CURRENT_TIMESTAMP' : 'NULL') . ', updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        );

        return $this->get($tenantId, $viewer, $id);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $row
     * @param array{agent_id?: ?int, on_behalf_of?: ?int} $meta
     * @return array<string, mixed>
     */
    private function close(int $tenantId, DealViewer $viewer, array $row, string $status, int $value, ?int $reasonId, string $note, ?int $actor, array $meta): array
    {
        $id = (int) $row['id'];
        $this->closing($tenantId, $row, $status, $value, $reasonId, $actor);
        $this->db->transaction(function () use ($tenantId, $id, $row, $status, $value, $reasonId, $note, $actor, $meta): void {
            $closed = $this->db->run(
                "UPDATE crm_deals SET status = :status, value_minor = :value, lost_reason_id = :reason, lost_note = :note,
                        closed_at = CURRENT_TIMESTAMP, closed_by_profile_id = :actor, updated_at = CURRENT_TIMESTAMP,
                        win_route_id = NULL, win_value_minor = NULL
                  WHERE tenant_id = :tenant_id AND id = :id AND status = 'open'",
                [':status' => $status, ':value' => $value, ':reason' => $reasonId, ':note' => $note, ':actor' => $actor, ':tenant_id' => $tenantId, ':id' => $id]
            );
            if ($closed->rowCount() === 0) {
                // Somebody closed it at the same moment: one line in its history, one event.
                throw new CrmRejectedException('This deal was closed by someone else meanwhile; open it again', 409, ['code' => 'closed']);
            }
            $this->recordMove($tenantId, $id, (int) $row['pipeline_id'], (int) $row['pipeline_id'], (int) $row['stage_id'], (int) $row['stage_id'], 'open', $status, $value, (string) $row['currency'], $reasonId, $actor, $meta);
            $this->event($status === 'won' ? Events::CRM_DEAL_WON : Events::CRM_DEAL_LOST, $tenantId, $id, $actor, $status === 'lost' ? ['lost_reason_id' => $reasonId, 'lost_note' => $note] : []);
        });

        return $this->get($tenantId, $viewer, $id);
    }

    /**
     * Refuses a close that is not possible, or that a plugin vetoes.
     *
     * @param array<string, mixed> $row
     */
    private function closing(int $tenantId, array $row, string $status, int $value, ?int $reasonId, ?int $actor): void
    {
        if ($row['status'] !== 'open') {
            throw new CrmRejectedException('This deal is already ' . $row['status'] . '. Reopen it first.', 409, ['code' => 'closed']);
        }
        try {
            $this->hooks?->dispatch(Events::CRM_DEAL_CLOSING, [
                'tenant_id' => $tenantId, 'deal_id' => (int) $row['id'], 'number' => (string) $row['number'],
                'pipeline_id' => (int) $row['pipeline_id'], 'from_stage_id' => (int) $row['stage_id'], 'to_status' => $status,
                'lost_reason_id' => $reasonId, 'value_minor' => $value, 'currency' => (string) $row['currency'], 'acting_profile_id' => $actor,
            ]);
        } catch (HookVetoException $e) {
            throw new CrmRejectedException($e->reason(), 409, ['code' => 'vetoed']);
        }
    }

    /** @param array{agent_id?: ?int, on_behalf_of?: ?int} $meta */
    private function recordMove(int $tenantId, int $dealId, ?int $fromPipeline, int $toPipeline, ?int $fromStage, int $toStage, ?string $fromStatus, string $toStatus, int $value, string $currency, ?int $reasonId, ?int $actor, array $meta): void
    {
        $this->db->insert(
            'INSERT INTO crm_deal_moves (tenant_id, deal_id, from_pipeline_id, to_pipeline_id, from_stage_id, to_stage_id, from_status, to_status,
                    value_minor, currency, lost_reason_id, moved_by_profile_id, agent_id, on_behalf_of_profile_id)
             VALUES (:tenant_id, :deal_id, :from_pipeline, :to_pipeline, :from_stage, :to_stage, :from_status, :to_status,
                    :value, :currency, :reason, :actor, :agent_id, :on_behalf_of)',
            [
                ':tenant_id' => $tenantId, ':deal_id' => $dealId, ':from_pipeline' => $fromPipeline, ':to_pipeline' => $toPipeline,
                ':from_stage' => $fromStage, ':to_stage' => $toStage, ':from_status' => $fromStatus, ':to_status' => $toStatus,
                ':value' => $value, ':currency' => $currency, ':reason' => $reasonId, ':actor' => $actor,
                ':agent_id' => InventoryDb::int($meta['agent_id'] ?? null), ':on_behalf_of' => InventoryDb::int($meta['on_behalf_of'] ?? null),
            ]
        );
    }

    /** @return array<string, mixed> the deal's row, if this viewer may see it */
    private function visibleRow(int $tenantId, DealViewer $viewer, int $id): array
    {
        [$visible, $params] = $viewer->where();
        $row = $this->db->one(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::FROM . ' WHERE d.tenant_id = :tenant_id AND d.id = :id' . $visible,
            $params + [':tenant_id' => $tenantId, ':id' => $id]
        );

        return $row ?? throw CrmRejectedException::notFound('Deal');
    }

    private function openStageOf(int $tenantId, int $pipelineId, int $stageId): int
    {
        $row = $this->db->one(
            'SELECT id FROM crm_stages WHERE tenant_id = :tenant_id AND id = :id AND pipeline_id = :pipeline_id AND archived_at IS NULL',
            [':tenant_id' => $tenantId, ':id' => $stageId, ':pipeline_id' => $pipelineId]
        );
        if ($row === null) {
            throw CrmRejectedException::field('stage_id', 'Choose an open stage of the deal\'s pipeline', code: 'choose_stage');
        }

        return $stageId;
    }

    private function rankAtEnd(int $tenantId, int $stageId): string
    {
        $last = $this->db->one(
            "SELECT rank FROM crm_deals WHERE tenant_id = :tenant_id AND stage_id = :stage_id AND status = 'open' ORDER BY rank DESC LIMIT 1",
            [':tenant_id' => $tenantId, ':stage_id' => $stageId]
        );

        return $this->safeBetween($tenantId, $stageId, is_string($last['rank'] ?? null) ? $last['rank'] : null, null);
    }

    /**
     * The key for a card dropped between `$beforeId` and `$afterId` (the
     * cards just above and just below it) in `$stageId`.
     */
    private function rankBetween(int $tenantId, int $stageId, int $movingId, mixed $beforeId, mixed $afterId): string
    {
        $rankOf = function (mixed $other, string $field) use ($tenantId, $stageId, $movingId): ?string {
            if ($other === null) {
                return null;
            }
            $otherId = self::id($other, $field);
            if ($otherId === $movingId) {
                throw CrmRejectedException::field($field, "{$field} names another deal", code: 'board_changed');
            }
            $row = $this->db->one(
                "SELECT rank FROM crm_deals WHERE tenant_id = :tenant_id AND id = :id AND stage_id = :stage_id AND status = 'open'",
                [':tenant_id' => $tenantId, ':id' => $otherId, ':stage_id' => $stageId]
            ) ?? throw CrmRejectedException::field($field, "{$field} is an open deal in the stage it moves to", code: 'board_changed');

            return (string) $row['rank'];
        };
        $before = $rankOf($beforeId, 'before_id');
        $after = $rankOf($afterId, 'after_id');
        if ($before === null && $after === null) {
            return $this->rankAtEnd($tenantId, $stageId);
        }
        if ($before !== null && $after !== null && strcmp($before, $after) >= 0) {
            // The two were out of date with each other; land just after `before`.
            $after = null;
        }

        return $this->safeBetween($tenantId, $stageId, $before, $after);
    }

    /** A key between two, spreading the column's keys out first when they ran out of room. */
    private function safeBetween(int $tenantId, int $stageId, ?string $before, ?string $after): string
    {
        try {
            return Rank::between($before, $after);
        } catch (\OverflowException) {
            $this->spread($tenantId, $stageId);
            $last = $this->db->one(
                "SELECT rank FROM crm_deals WHERE tenant_id = :tenant_id AND stage_id = :stage_id AND status = 'open' ORDER BY rank DESC LIMIT 1",
                [':tenant_id' => $tenantId, ':stage_id' => $stageId]
            );

            return Rank::between(is_string($last['rank'] ?? null) ? $last['rank'] : null, null);
        }
    }

    private function spread(int $tenantId, int $stageId): void
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->db->all(
            "SELECT id FROM crm_deals WHERE tenant_id = :tenant_id AND stage_id = :stage_id AND status = 'open' ORDER BY rank, id",
            [':tenant_id' => $tenantId, ':stage_id' => $stageId]
        ));
        foreach (Rank::spread(count($ids)) as $i => $key) {
            $this->db->run('UPDATE crm_deals SET rank = :rank WHERE tenant_id = :tenant_id AND id = :id', [':rank' => $key, ':tenant_id' => $tenantId, ':id' => $ids[$i]]);
        }
    }

    /**
     * The main contact and company. A company as the main contact is also
     * the company; a person's company defaults to where they work.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function parties(int $tenantId, mixed $contactId, mixed $companyId): array
    {
        $contact = $contactId === null ? null : $this->contact($tenantId, self::id($contactId, 'contact_id'), 'contact_id');
        $company = null;
        if ($companyId !== null) {
            $company = $this->contact($tenantId, self::id($companyId, 'company_id'), 'company_id');
            if ($company['kind'] !== 'company') {
                throw CrmRejectedException::field('company_id', 'company_id is a contact marked as a company', code: 'choose_company');
            }
        } elseif ($contact !== null) {
            $company = $contact['kind'] === 'company' ? $contact
                : ($contact['company_id'] !== null ? $this->contact($tenantId, $contact['company_id'], 'contact_id') : null);
        }

        return [$contact['id'] ?? null, $company['id'] ?? null];
    }

    /** @return array{id: int, kind: string, company_id: ?int} */
    private function contact(int $tenantId, int $id, string $field): array
    {
        $row = $this->db->one(
            'SELECT id, kind, company_id FROM contacts WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw CrmRejectedException::field($field, 'Choose a contact of this workspace', code: 'choose_contact');

        return ['id' => (int) $row['id'], 'kind' => (string) $row['kind'], 'company_id' => InventoryDb::int($row['company_id'])];
    }

    /** @return list<array{contact_id: int, role: string}> */
    private function people(int $tenantId, mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX_PEOPLE) {
            throw CrmRejectedException::field('people', 'people is a list of up to ' . self::MAX_PEOPLE . ' contacts, each with contact_id and an optional role', code: 'people_many', values: ['max' => self::MAX_PEOPLE]);
        }
        $out = [];
        $seen = [];
        foreach ($raw as $i => $person) {
            if (!is_array($person)) {
                throw CrmRejectedException::field("people.{$i}", 'Each person has a contact_id');
            }
            $id = $this->contact($tenantId, self::id($person['contact_id'] ?? null, "people.{$i}.contact_id"), "people.{$i}.contact_id")['id'];
            $role = $person['role'] ?? '';
            if (!is_string($role) || mb_strlen($role) > 100) {
                throw CrmRejectedException::field("people.{$i}.role", 'role is text of up to 100 characters', code: 'text_long', values: ['max' => 100]);
            }
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = ['contact_id' => $id, 'role' => trim($role)];
        }

        return $out;
    }

    /** @param list<array{contact_id: int, role: string}> $people */
    private function writePeople(int $tenantId, int $dealId, array $people): void
    {
        foreach ($people as $position => $person) {
            $this->db->insert(
                'INSERT INTO crm_deal_contacts (tenant_id, deal_id, contact_id, role, position) VALUES (:tenant_id, :deal_id, :contact_id, :role, :position)',
                [':tenant_id' => $tenantId, ':deal_id' => $dealId, ':contact_id' => $person['contact_id'], ':role' => $person['role'], ':position' => $position]
            );
        }
    }

    private function member(int $tenantId, mixed $profileId, string $field): int
    {
        $id = self::id($profileId, $field);
        $row = $this->db->one(
            "SELECT 1 AS ok FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active' AND kind <> 'customer' LIMIT 1",
            [':tenant_id' => $tenantId, ':profile_id' => $id]
        );
        if ($row === null) {
            throw CrmRejectedException::field($field, 'Choose a person in this workspace', code: 'choose_person');
        }

        return $id;
    }

    /** @param array<string, mixed> $extra */
    private function event(string $event, int $tenantId, int $id, ?int $actor, array $extra = []): void
    {
        $row = $this->db->one(
            'SELECT id, number, title, pipeline_id, stage_id, status, value_minor, currency, owner_profile_id, contact_id, company_id
               FROM crm_deals WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        );
        if ($row === null) {
            return;
        }
        $payload = [
            'tenant_id' => $tenantId, 'deal_id' => $id, 'number' => (string) $row['number'], 'title' => (string) $row['title'],
            'pipeline_id' => (int) $row['pipeline_id'], 'stage_id' => (int) $row['stage_id'], 'status' => (string) $row['status'],
            'value_minor' => (int) $row['value_minor'], 'currency' => (string) $row['currency'],
            'owner_profile_id' => InventoryDb::int($row['owner_profile_id']), 'contact_id' => InventoryDb::int($row['contact_id']),
            'company_id' => InventoryDb::int($row['company_id']), 'acting_profile_id' => $actor,
        ] + $extra;
        $this->hooks?->dispatch($event, $payload);
        try {
            $this->hooks?->dispatchAsync($event . '.async', $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[crm] ' . $event . '.async could not be queued', $e);
        }
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function present(array $r): array
    {
        $probabilityBp = InventoryDb::int($r['probability_bp']) ?? (int) $r['stage_probability_bp'];
        $value = (int) $r['value_minor'];
        $staleDays = InventoryDb::int($r['stage_stale_after_days']);
        $quietSince = max((string) ($r['last_activity_at'] ?? ''), (string) $r['stage_entered_at']);
        $quietDays = $quietSince === '' ? 0 : max(0, (int) floor(($this->now()->getTimestamp() - strtotime($quietSince . ' UTC')) / 86400));
        $close = is_string($r['expected_close_on']) && $r['expected_close_on'] !== '' ? substr($r['expected_close_on'], 0, 10) : null;

        return [
            'id' => (int) $r['id'],
            'number' => (string) $r['number'],
            'title' => (string) $r['title'],
            'pipeline_id' => (int) $r['pipeline_id'],
            'pipeline_name' => (string) $r['pipeline_name'],
            'pipeline_names' => LocalizedText::decode($r['pipeline_names']),
            'stage_id' => (int) $r['stage_id'],
            'stage_name' => (string) $r['stage_name'],
            'stage_names' => LocalizedText::decode($r['stage_names']),
            'status' => (string) $r['status'],
            'value_minor' => $value,
            'currency' => (string) $r['currency'],
            'probability' => intdiv($probabilityBp, 100),
            'probability_set' => InventoryDb::int($r['probability_bp']) !== null,
            'weighted_minor' => self::divideRounded($value * $probabilityBp, 10000),
            'expected_close_on' => $close,
            'is_overdue' => $r['status'] === 'open' && $close !== null && $close < $this->now()->format('Y-m-d'),
            'owner_profile_id' => InventoryDb::int($r['owner_profile_id']),
            'owner_name' => is_string($r['owner_name']) && $r['owner_name'] !== '' ? $r['owner_name'] : null,
            'contact_id' => InventoryDb::int($r['contact_id']),
            'contact_name' => is_string($r['contact_name']) ? $r['contact_name'] : null,
            'contact_kind' => is_string($r['contact_kind']) ? $r['contact_kind'] : null,
            'company_id' => InventoryDb::int($r['company_id']),
            'company_name' => is_string($r['company_name']) ? $r['company_name'] : null,
            'lead_id' => InventoryDb::int($r['lead_id']),
            'source' => (string) $r['source'],
            'lost_reason_id' => InventoryDb::int($r['lost_reason_id']),
            'lost_note' => (string) $r['lost_note'],
            'closed_at' => is_string($r['closed_at']) ? $r['closed_at'] : null,
            'closed_by_profile_id' => InventoryDb::int($r['closed_by_profile_id']),
            'stage_entered_at' => (string) $r['stage_entered_at'],
            'last_activity_at' => is_string($r['last_activity_at']) ? $r['last_activity_at'] : null,
            'next_activity_at' => is_string($r['next_activity_at']) ? $r['next_activity_at'] : null,
            'quiet_days' => $quietDays,
            'is_stale' => $r['status'] === 'open' && $staleDays !== null && $quietDays > $staleDays,
            'rank' => (string) $r['rank'],
            'created_by_profile_id' => InventoryDb::int($r['created_by_profile_id']),
            'agent_id' => InventoryDb::int($r['agent_id']),
            'on_behalf_of_profile_id' => InventoryDb::int($r['on_behalf_of_profile_id']),
            'external_ref' => is_string($r['external_ref']) ? $r['external_ref'] : null,
            'owner_plugin' => is_string($r['owner_plugin']) ? $r['owner_plugin'] : null,
            'archived_at' => is_string($r['archived_at']) ? $r['archived_at'] : null,
            'win_pending' => InventoryDb::int($r['win_route_id'] ?? null) !== null,
            'win_route_id' => InventoryDb::int($r['win_route_id'] ?? null),
            'win_value_minor' => InventoryDb::int($r['win_value_minor'] ?? null),
            'created_at' => (string) $r['created_at'],
            'updated_at' => (string) $r['updated_at'],
        ];
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /** Half away from zero, for weighted values (never negative here). */
    private static function divideRounded(int $numerator, int $denominator): int
    {
        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }

    private static function title(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw CrmRejectedException::field('title', 'Give the deal a title', code: 'title_empty');
        }
        $value = trim($value);
        if (mb_strlen($value) > self::TITLE_MAX) {
            throw CrmRejectedException::field('title', 'A title is ' . self::TITLE_MAX . ' characters or fewer', code: 'text_long', values: ['max' => self::TITLE_MAX]);
        }

        return $value;
    }

    private static function value(mixed $value): int
    {
        if (!is_int($value) || $value < 0 || $value > self::VALUE_MAX) {
            throw CrmRejectedException::field('value_minor', 'value_minor is the amount in the currency\'s smallest unit (cents, fils), 0 or more', code: 'value_wrong');
        }

        return $value;
    }

    private static function currency(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Z]{3}$/', $value) !== 1) {
            throw CrmRejectedException::field('currency', 'currency is a three-letter code such as USD or JOD', code: 'currency_wrong');
        }

        return $value;
    }

    private static function probability(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value < 0 || $value > 100) {
            throw CrmRejectedException::field('probability', 'probability is a whole percentage from 0 to 100, or null to follow the stage', code: 'percentage');
        }

        return $value * 100;
    }

    private static function date(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw CrmRejectedException::field($field, "{$field} is a date written YYYY-MM-DD", code: 'choose_day');
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($d === false || $d->format('Y-m-d') !== $value) {
            throw CrmRejectedException::field($field, "{$field} is a date written YYYY-MM-DD", code: 'choose_day');
        }

        return $value;
    }

    private static function id(mixed $value, string $field): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', $value) === 1) {
            return (int) $value;
        }
        throw CrmRejectedException::field($field, "{$field} is an id");
    }
}
