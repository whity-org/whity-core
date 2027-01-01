<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Db\DbBool;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\NumberForms;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Money\Currency;
use Whity\Core\Sales\Quotes;
use Whity\Core\Sales\SalesRejectedException;
use Whity\Core\Security\PublicToken;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\Sql\SequenceAllocator;

/**
 * Proposals (WHIT-1479, design section 44 §5, §10, register PQ.5-PQ.9,
 * PQ.19-PQ.21; owner, 2 Dec 2026, "Accept all").
 *
 * 1. A DRAFT starts blank, from a template or from an earlier proposal
 *    (today's versions and rate, the old one untouched). Picking an option
 *    also picks what it needs and takes out what it replaces; options marked
 *    always included can't be taken out. The price is worked out again by
 *    {@see ProposalPricer} on every look.
 * 2. SENDING freezes the items and their prices, takes the credits and makes
 *    one quote per phase ({@see Quotes}), so the quote's approval route,
 *    number, expiry and invoice apply unchanged. A sent proposal never
 *    changes: clone it instead.
 * 3. Each phase is accepted or declined on its own. The proposal's status
 *    follows its quotes ({@see quoteChanged()}); a phase that is declined,
 *    expires or is withdrawn gives its credits back.
 *
 * A quote line's price can't be below zero, so a line is the option at what
 * the customer pays, with the hours, shared work and credit in words; the
 * proposal's own page and paper show the columns.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Proposals
{
    public const STATUSES = ['draft', 'waiting_approval', 'sent', 'partly_accepted', 'accepted', 'declined', 'expired', 'cancelled'];
    public const LANGUAGES = ['en', 'ar', 'both'];
    /** Annex A prints up to four rows an option, and a printed table holds 500. */
    private const MAX_ITEMS = 100;

    private const TAX_OVER = 'The sales tax of this proposal is archived or not valid today; choose another tax';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /**
     * @param \Closure(int, string, string): int $taxRate workspace, tax category, date => the sales tax in basis points
     * @param (\Closure(): \DateTimeImmutable)|null $now UTC now
     * @param (\Closure(int, string, string): array{over: bool, rates: list<array<string, mixed>>})|null $taxChoices workspace, tax category, date => {@see \Whity\Core\Accounting\Taxes::saleChoices()}
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Catalog $catalog,
        private readonly PriceBook $priceBook,
        private readonly Rates $rates,
        private readonly Quotes $quotes,
        private readonly Deals $deals,
        private readonly SequenceAllocator $sequences,
        private readonly \Closure $taxRate,
        private readonly ?HookManager $hooks = null,
        ?\Closure $now = null,
        private readonly ?\Closure $taxChoices = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * Newest first, without items.
     *
     * @param array{status?: ?string, contact_id?: ?int, deal_id?: ?int, q?: ?string} $filter
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $this->syncDue($tenantId);
        $where = 'p.tenant_id = :tenant_id';
        $params = [':tenant_id' => $tenantId];
        if (($filter['status'] ?? null) !== null) {
            if (!in_array($filter['status'], self::STATUSES, true)) {
                throw ProposalsRejectedException::field('status', 'status is one of ' . implode(', ', self::STATUSES));
            }
            $where .= ' AND p.status = :status';
            $params[':status'] = $filter['status'];
        }
        if (($filter['contact_id'] ?? null) !== null) {
            $where .= ' AND (p.contact_id = :contact_id OR p.company_id = :company_id)';
            $params += [':contact_id' => $filter['contact_id'], ':company_id' => $filter['contact_id']];
        }
        if (($filter['deal_id'] ?? null) !== null) {
            $where .= ' AND p.deal_id = :deal_id';
            $params[':deal_id'] = $filter['deal_id'];
        }
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . mb_strtolower(addcslashes($q, '%_\\')) . '%';
            $where .= " AND (LOWER(p.title) LIKE :q_title ESCAPE '\\' OR LOWER(p.number) LIKE :q_number ESCAPE '\\' OR LOWER(c.name) LIKE :q_name ESCAPE '\\')";
            $params += [':q_title' => $like, ':q_number' => $like, ':q_name' => $like];
        }
        $from = ' FROM prop_proposals p JOIN contacts c ON c.tenant_id = p.tenant_id AND c.id = p.contact_id
                  LEFT JOIN contacts co ON co.tenant_id = p.tenant_id AND co.id = p.company_id
                  LEFT JOIN profiles u ON u.id = p.created_by_profile_id WHERE ' . $where;
        $total = (int) ($this->db->one('SELECT COUNT(*) AS n' . $from, $params)['n'] ?? 0);
        $rows = $this->db->all(
            'SELECT p.*, c.name AS contact_name, co.name AS company_name, u.display_name AS created_by_name,
                    (SELECT COUNT(*) FROM prop_phase_quotes f WHERE f.tenant_id = p.tenant_id AND f.proposal_id = p.id) AS phase_count,
                    (SELECT COUNT(*) FROM prop_phase_quotes f WHERE f.tenant_id = p.tenant_id AND f.proposal_id = p.id AND f.accepted_at IS NOT NULL) AS accepted_count'
            . $from . ' ORDER BY p.id DESC LIMIT :limit OFFSET :offset',
            $params + [':limit' => max(1, min(200, $limit)), ':offset' => max(0, $offset)]
        );

        return ['data' => array_map(static fn (array $r): array => self::head($r) + [
            'phase_count' => (int) $r['phase_count'], 'accepted_count' => (int) $r['accepted_count'],
        ], $rows), 'total' => $total];
    }

    /**
     * A proposal, or a link to its questions, as this person sees it: without
     * the title of a deal they don't.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function seenBy(int $tenantId, array $record, DealViewer $viewer): array
    {
        return array_replace($record, ['deal_title' => $viewer->dealTitle($this->db, $tenantId, $record['deal_id'])]);
    }

    /**
     * A proposal with its items, prices, contracts, running costs and, for a
     * draft, what still stops it from going out (`problems`) and what has
     * moved on since (`outdated`).
     *
     * @return array<string, mixed>
     */
    public function get(int $tenantId, int $id): array
    {
        $row = $this->row($tenantId, $id);
        if (in_array($row['status'], ['sent', 'partly_accepted'], true)) {
            $this->sync($tenantId, $id);
            $row = $this->row($tenantId, $id);
        }

        return $this->view($tenantId, $row);
    }

    // ── drafting ─────────────────────────────────────────────────────────

    /**
     * Starts a draft from one of `template_id`, `from_proposal_id` or
     * `catalog_id` (blank, with what the catalog always includes).
     *
     * @param array<string, mixed> $data `title`, `contact_id` or `deal_id`, `language`, `valid_until`, and where it starts; with `change_request`, an accepted `from_proposal_id` gives its customer and deal and no options; with `template_id`, `answers` to its questions (question key => the keys of the chosen answers)
     * @param array{agent_id?: ?int, on_behalf_of?: ?int, idempotency_key?: ?string, owner_plugin?: ?string, answered_by?: string, answer_note?: string} $meta `answered_by` is the customer, when they answered
     * @return array{proposal: array<string, mixed>, repeated: bool, skipped: list<string>}
     */
    public function create(int $tenantId, ?int $actor, array $data, array $meta = [], ?DealViewer $viewer = null): array
    {
        $key = $meta['idempotency_key'] ?? null;
        if ($key !== null) {
            if ($key === '' || strlen($key) > 128) {
                throw ProposalsRejectedException::field('idempotency_key', 'idempotency_key is text of up to 128 characters');
            }
            $done = $this->db->one('SELECT id FROM prop_proposals WHERE tenant_id = :tenant_id AND idempotency_key = :key', [':tenant_id' => $tenantId, ':key' => $key]);
            if ($done !== null) {
                return ['proposal' => $this->get($tenantId, (int) $done['id']), 'repeated' => true, 'skipped' => []];
            }
        }
        $template = null;
        $from = null;
        $change = false;
        if (($data['template_id'] ?? null) !== null) {
            if (!is_int($data['template_id'])) {
                throw ProposalsRejectedException::field('template_id', 'Choose a template', code: 'choose_template');
            }
            $template = $this->catalog->template($tenantId, $data['template_id']);
            if ($template['archived_at'] !== null) {
                throw ProposalsRejectedException::field('template_id', 'This template is archived', code: 'template_archived');
            }
            $catalogId = (int) $template['catalog_id'];
        } elseif (($data['from_proposal_id'] ?? null) !== null) {
            if (!is_int($data['from_proposal_id'])) {
                throw ProposalsRejectedException::field('from_proposal_id', 'Choose a proposal to start from', code: 'choose_proposal');
            }
            $from = $this->row($tenantId, $data['from_proposal_id']);
            $catalogId = (int) $from['catalog_id'];
            $change = self::yes($data['change_request'] ?? false, 'change_request') === 'true';
            if ($change && !in_array($from['status'], ['accepted', 'partly_accepted'], true)) {
                throw ProposalsRejectedException::field('from_proposal_id', 'A change request is to a proposal the customer accepted', code: 'change_accepted');
            }
            if ($change) {
                // The same customer and deal, whatever was asked.
                $data = ['contact_id' => (int) $from['contact_id'], 'deal_id' => InventoryDb::int($from['deal_id'])] + $data;
            }
        } elseif (is_int($data['catalog_id'] ?? null)) {
            $catalogId = $data['catalog_id'];
        } else {
            throw ProposalsRejectedException::field('catalog_id', 'Choose a template, an earlier proposal or a catalog to start from', code: 'choose_source');
        }
        $answered = null;
        if (($data['answers'] ?? null) !== null) {
            if ($template === null) {
                throw ProposalsRejectedException::field('answers', 'Answers are to a template\'s questions');
            }
            $answered = GuidedQuestions::answered($template['questions'], $data['answers']);
            $template['picks'] = GuidedQuestions::picks($template['picks'], $template['questions'], $answered);
        }
        $catalog = $this->catalog->catalog($tenantId, $catalogId, true);
        if ($catalog['archived_at'] !== null) {
            throw ProposalsRejectedException::field('catalog_id', 'This catalog is archived', code: 'catalog_archived');
        }
        $who = $this->customer($tenantId, $data + ($from === null ? [] : ['contact_id' => (int) $from['contact_id']]), $viewer);
        $title = $data['title'] ?? null;
        if ($title === null || (is_string($title) && trim($title) === '')) {
            $title = $who['deal_title'] ?? $from['title'] ?? $template['name'] ?? $catalog['name'];
        }
        $days = (int) ($template['valid_days'] ?? 10);
        $today = $this->today();
        $rate = $this->rates->current($tenantId, $catalogId);

        $skipped = [];
        $id = $this->db->transaction(function () use ($tenantId, $actor, $data, $meta, $key, $template, $from, $catalog, $catalogId, $who, $title, $days, $today, $rate, $change, $answered, &$skipped): int {
            $id = $this->db->insert(
                "INSERT INTO prop_proposals (tenant_id, title, status, catalog_id, template_id, cloned_from_id, change_of_id, contact_id, company_id, deal_id, currency,
                        rate_id, rate_minor, tax_category, language, ask_signature, valid_until, terms, payment_terms, deposit_bp, cost_inputs, idempotency_key, owner_plugin,
                        created_by_profile_id, agent_id, on_behalf_of_profile_id, created_at, updated_at)
                 VALUES (:tenant_id, :title, 'draft', :catalog_id, :template_id, :cloned_from_id, :change_of_id, :contact_id, :company_id, :deal_id, :currency,
                        :rate_id, :rate_minor, :tax_category, :language, :ask_signature, :valid_until, :terms, :payment_terms, :deposit_bp, :cost_inputs, :key, :plugin,
                        :actor, :agent_id, :on_behalf_of, :now, :now2)",
                [
                    ':tenant_id' => $tenantId, ':title' => self::title($title), ':catalog_id' => $catalogId, ':template_id' => $template['id'] ?? null,
                    ':cloned_from_id' => $from === null ? null : (int) $from['id'],
                    ':change_of_id' => $change ? (int) $from['id'] : null, ':contact_id' => $who['contact_id'], ':company_id' => $who['company_id'],
                    ':deal_id' => $who['deal_id'], ':currency' => $catalog['currency'], ':rate_id' => $rate['id'] ?? null, ':rate_minor' => $rate['rate_minor'] ?? null,
                    ':tax_category' => (string) ($from['tax_category'] ?? 'standard'),
                    ':language' => self::language($data['language'] ?? $from['language'] ?? 'en'),
                    ':ask_signature' => self::yes($data['ask_signature'] ?? ($from !== null && DbBool::of($from['ask_signature'])), 'ask_signature'),
                    ':valid_until' => self::date($data['valid_until'] ?? $today->modify('+' . $days . ' days')->format('Y-m-d'), $today),
                    ':terms' => $template === null ? ($from['terms'] ?? null) : ProposalText::encode($template['terms']),
                    ':payment_terms' => $template === null ? ($from['payment_terms'] ?? null) : ProposalText::encode($template['payment_terms']),
                    ':deposit_bp' => (int) ($template['deposit_bp'] ?? $from['deposit_bp'] ?? 5000),
                    ':cost_inputs' => $template === null ? ($from['cost_inputs'] ?? null) : (string) json_encode($template['cost_inputs'], JSON_UNESCAPED_UNICODE),
                    ':key' => $key, ':plugin' => $meta['owner_plugin'] ?? null, ':actor' => $actor, ':agent_id' => $meta['agent_id'] ?? null,
                    ':on_behalf_of' => $meta['on_behalf_of'] ?? null, ':now' => $this->stamp(), ':now2' => $this->stamp(),
                ]
            );
            $options = $this->pickable($catalog);
            foreach ($options as $option) {
                if (!$change && $option['current']['always_included']) {
                    $this->pick($tenantId, $id, $option, 'always');
                }
            }
            foreach ($this->startingPicks($tenantId, $template, $change ? null : $from, $catalog) as $pick) {
                $option = $options[$pick['option_id']] ?? null;
                if ($option === null) {
                    $skipped[] = $pick['name'];
                    continue;
                }
                try {
                    $this->addWithNeeds($tenantId, $id, $option, $options);
                } catch (ProposalsRejectedException $e) {
                    if ($answered === null) {
                        throw $e;
                    }
                    // An answer can ask for what can't be together; the person finishing the draft is told.
                    $skipped[] = $pick['name'];
                    continue;
                }
                if ($pick['minutes'] !== null && $option['current']['pricing'] === 'hours' && $pick['minutes'] !== $option['current']['default_minutes']) {
                    $this->db->run(
                        'UPDATE prop_proposal_items SET minutes = :minutes, adjust_reason = :reason WHERE tenant_id = :tenant_id AND proposal_id = :id AND option_id = :option_id',
                        [':minutes' => $pick['minutes'], ':reason' => $pick['reason'], ':tenant_id' => $tenantId, ':id' => $id, ':option_id' => $option['id']]
                    );
                }
            }
            if ($answered !== null) {
                $this->change($tenantId, $id, ['setup' => (string) json_encode([
                    'answered_by' => $meta['answered_by'] ?? null, 'note' => $meta['answer_note'] ?? '', 'questions' => $answered, 'skipped' => array_values(array_unique($skipped)),
                ], JSON_UNESCAPED_UNICODE)]);
            }
            $this->store($tenantId, $id);

            return $id;
        });

        return ['proposal' => $this->get($tenantId, $id), 'repeated' => false, 'skipped' => array_values(array_unique($skipped))];
    }

    /**
     * @param array<string, mixed> $changes `title`, `contact_id`, `deal_id`, `language`, `ask_signature`, `valid_until`, `terms`, `payment_terms`, `notes`, `tax_category`, `provider_quoted`, `deposit_bp`, `cost_inputs`
     * @return array<string, mixed>
     */
    public function update(int $tenantId, int $id, array $changes, ?DealViewer $viewer = null): array
    {
        $row = $this->draft($tenantId, $id);
        $set = [];
        if (array_key_exists('title', $changes)) {
            $set['title'] = self::title($changes['title']);
        }
        if (array_key_exists('contact_id', $changes) || array_key_exists('deal_id', $changes)) {
            $who = $this->customer($tenantId, $changes + ['contact_id' => (int) $row['contact_id'], 'deal_id' => InventoryDb::int($row['deal_id'])], $viewer);
            $set += ['contact_id' => $who['contact_id'], 'company_id' => $who['company_id'], 'deal_id' => $who['deal_id']];
        }
        if (array_key_exists('language', $changes)) {
            $set['language'] = self::language($changes['language']);
        }
        if (array_key_exists('ask_signature', $changes)) {
            $set['ask_signature'] = self::yes($changes['ask_signature'], 'ask_signature');
        }
        if (array_key_exists('valid_until', $changes)) {
            $set['valid_until'] = self::date($changes['valid_until'], $this->today());
        }
        foreach (['terms' => 10000, 'payment_terms' => 2000] as $field => $max) {
            if (array_key_exists($field, $changes)) {
                $set[$field] = ProposalText::encode(ProposalText::optional($changes[$field], $field, $max));
            }
        }
        if (array_key_exists('notes', $changes)) {
            $notes = $changes['notes'] ?? '';
            if (!is_string($notes) || mb_strlen($notes) > 2000) {
                throw ProposalsRejectedException::field('notes', 'The notes are at most 2,000 characters', code: 'text_long', more: ['max' => 2000]);
            }
            $set['notes'] = trim($notes);
        }
        if (array_key_exists('tax_category', $changes)) {
            $category = $changes['tax_category'];
            if (!is_string($category) || preg_match('/^(?=.{1,40}$)(code:)?[a-z0-9_.-]+$/D', $category) !== 1) {
                throw ProposalsRejectedException::field('tax_category', 'Choose a tax category', code: 'choose_tax');
            }
            $set['tax_category'] = $category;
        }
        if (array_key_exists('provider_quoted', $changes)) {
            $ids = $changes['provider_quoted'];
            if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, static fn (mixed $v): bool => !is_int($v)) !== []) {
                throw ProposalsRejectedException::field('provider_quoted', 'provider_quoted is a list of price book entries');
            }
            $set['provider_quoted'] = (string) json_encode(array_values(array_unique($ids)));
        }
        if (array_key_exists('deposit_bp', $changes)) {
            $set['deposit_bp'] = self::deposit($changes['deposit_bp']);
        }
        if (array_key_exists('cost_inputs', $changes)) {
            $set['cost_inputs'] = (string) json_encode(RunningCostPlan::inputs($changes['cost_inputs']), JSON_UNESCAPED_UNICODE);
        }
        $this->db->transaction(function () use ($tenantId, $id, $set): void {
            if ($set !== []) {
                $this->change($tenantId, $id, $set);
            }
            $this->store($tenantId, $id);
        });

        return $this->get($tenantId, $id);
    }

    /**
     * Picks an option, with what it needs, in place of what it replaces.
     *
     * @param array<string, mixed> $data `option_id`, `minutes`, `adjust_reason`
     * @return array{proposal: array<string, mixed>, added: list<string>, removed: list<string>}
     */
    public function addItem(int $tenantId, int $id, array $data): array
    {
        $row = $this->draft($tenantId, $id);
        $options = $this->pickable($this->catalog->catalog($tenantId, (int) $row['catalog_id']));
        $option = is_int($data['option_id'] ?? null) ? ($options[$data['option_id']] ?? null) : null;
        if ($option === null) {
            throw ProposalsRejectedException::field('option_id', 'Choose a published option of this catalog', code: 'choose_option');
        }
        $changed = $this->db->transaction(function () use ($tenantId, $id, $option, $options, $data): array {
            $this->draft($tenantId, $id, true);
            $changed = $this->addWithNeeds($tenantId, $id, $option, $options);
            if (($data['minutes'] ?? null) !== null) {
                $this->adjust($tenantId, $id, $option['id'], ['minutes' => $data['minutes'], 'adjust_reason' => $data['adjust_reason'] ?? '']);
            }
            $this->store($tenantId, $id);

            return $changed;
        });

        return ['proposal' => $this->get($tenantId, $id)] + $changed;
    }

    /**
     * Changes a picked option for this customer: its hours (with a reason
     * when they differ from the usual ones), or a credit left out (with a
     * reason; null brings it back).
     *
     * @param array<string, mixed> $changes `minutes`, `adjust_reason`, `credit_removed_reason`
     * @return array<string, mixed>
     */
    public function changeItem(int $tenantId, int $id, int $optionId, array $changes): array
    {
        $this->draft($tenantId, $id);
        $this->db->transaction(function () use ($tenantId, $id, $optionId, $changes): void {
            $this->draft($tenantId, $id, true);
            $this->adjust($tenantId, $id, $optionId, $changes);
            $this->store($tenantId, $id);
        });

        return $this->get($tenantId, $id);
    }

    /**
     * Takes an option out. When others need it, it asks first (409 `needed`,
     * naming them) unless `$withDependents`; what was only there because of it
     * goes too.
     *
     * @return array{proposal: array<string, mixed>, added: list<string>, removed: list<string>}
     */
    public function removeItem(int $tenantId, int $id, int $optionId, bool $withDependents = false): array
    {
        $row = $this->draft($tenantId, $id);
        $items = $this->itemRows($tenantId, $row);
        $picked = [];
        foreach ($items as $item) {
            $picked[$item['option_id']] = $item;
        }
        if (!isset($picked[$optionId])) {
            throw ProposalsRejectedException::notFound('Option');
        }
        if ($picked[$optionId]['version']['always_included']) {
            throw ProposalsRejectedException::conflict('This is part of every proposal and can\'t be taken out', 'always_included');
        }
        $gone = [$optionId => true];
        $dependents = [];
        do {
            $before = count($gone);
            foreach ($picked as $otherId => $other) {
                if (!isset($gone[$otherId]) && $this->unmetNeeds($other['version'], array_diff_key($picked, $gone)) !== []) {
                    $gone[$otherId] = true;
                    $dependents[] = $other;
                }
            }
        } while (count($gone) > $before);
        foreach ($dependents as $other) {
            if ($other['version']['always_included']) {
                throw ProposalsRejectedException::conflict($other['version']['name'] . ' is part of every proposal and needs this', 'always_included');
            }
        }
        if ($dependents !== [] && !$withDependents) {
            throw new ProposalsRejectedException(
                'Needed by ' . implode(', ', array_map(static fn (array $o): string => $o['version']['name'], $dependents)) . '. Taking it out takes them out too.',
                409,
                ['code' => 'needed', 'needed_by' => array_map(static fn (array $o): array => ['option_id' => $o['option_id'], 'names' => $o['version']['names']], $dependents)]
            );
        }
        // What was only added because something now gone needed it.
        do {
            $before = count($gone);
            $left = array_diff_key($picked, $gone);
            $needed = [];
            foreach ($left as $other) {
                foreach ($other['version']['requires'] as $need) {
                    $needed[$need['option_id']] = true;
                }
            }
            foreach ($left as $otherId => $other) {
                if ($other['added_by_rule'] === 'requires' && !isset($needed[$otherId])) {
                    $gone[$otherId] = true;
                }
            }
        } while (count($gone) > $before);

        $this->db->transaction(function () use ($tenantId, $id, $gone): void {
            $this->draft($tenantId, $id, true);
            foreach (array_keys($gone) as $goneId) {
                $this->unpick($tenantId, $id, $goneId);
            }
            $this->store($tenantId, $id);
        });

        return [
            'proposal' => $this->get($tenantId, $id), 'added' => [],
            'removed' => array_map(static fn (int $goneId): string => (string) $picked[$goneId]['version']['name'], array_keys($gone)),
        ];
    }

    /**
     * Moves a draft to the rate and the option versions in force now, or only
     * one of the two. Hours a person adjusted stay; the rest take the new
     * version's.
     *
     * @return array<string, mixed>
     */
    public function refresh(int $tenantId, int $id, bool $rate = true, bool $versions = true): array
    {
        $row = $this->draft($tenantId, $id);
        $catalog = $this->catalog->catalog($tenantId, (int) $row['catalog_id']);
        $this->db->transaction(function () use ($tenantId, $id, $row, $catalog, $rate, $versions): void {
            $this->draft($tenantId, $id, true);
            if ($rate) {
                $current = $this->rates->current($tenantId, (int) $row['catalog_id']);
                $this->change($tenantId, $id, ['rate_id' => $current['id'] ?? null, 'rate_minor' => $current['rate_minor'] ?? null]);
            }
            if ($versions) {
                $options = $this->pickable($catalog);
                foreach ($this->itemRows($tenantId, $row) as $item) {
                    $current = $options[$item['option_id']]['current'] ?? null;
                    if ($current === null || $current['id'] === $item['option_version_id']) {
                        continue;
                    }
                    $this->db->run(
                        'UPDATE prop_proposal_items SET option_version_id = :version_id, minutes = :minutes, feature_key = :feature, updated_at = CURRENT_TIMESTAMP
                          WHERE tenant_id = :tenant_id AND id = :id',
                        [
                            ':version_id' => $current['id'], ':minutes' => $item['adjusted'] && $current['pricing'] === 'hours' ? $item['minutes'] : $current['default_minutes'],
                            ':feature' => $current['feature_key'], ':tenant_id' => $tenantId, ':id' => $item['id'],
                        ]
                    );
                }
                // What the new versions need, and what is always included now.
                foreach ($options as $option) {
                    if ($option['current']['always_included']) {
                        $this->addWithNeeds($tenantId, $id, $option, $options, 'always');
                    }
                }
                foreach ($this->itemRows($tenantId, $row) as $item) {
                    if (isset($options[$item['option_id']])) {
                        $this->addNeeds($tenantId, $id, $options[$item['option_id']], $options);
                    }
                }
            }
            $this->store($tenantId, $id);
        });

        return $this->get($tenantId, $id);
    }

    // ── sending ──────────────────────────────────────────────────────────

    /**
     * Sends a draft: freezes it and makes a quote per phase. When the
     * workspace approves its quotes first, they go on their route and the
     * proposal waits; sending it again once they are approved sends it out.
     *
     * The raw tokens of the customer's link and of the scope link printed on
     * the paper are answered once.
     *
     * @return array{proposal: array<string, mixed>, sent: bool, token: ?string, scope_token: ?string}
     */
    public function send(int $tenantId, int $id, ?int $actor, bool $confirmStale = false): array
    {
        $row = $this->row($tenantId, $id);
        if ($row['status'] === 'waiting_approval') {
            return $this->sendApproved($tenantId, $id, $actor);
        }
        $row = $this->draft($tenantId, $id);
        $view = $this->view($tenantId, $row);
        if ($view['problems'] !== []) {
            throw new ProposalsRejectedException($view['problems'][0]['message'], 422, ['code' => $view['problems'][0]['code'], 'problems' => $view['problems']]);
        }
        $stale = array_values(array_filter($view['running_costs'], static fn (array $c): bool => $c['stale'] && !$c['provider_quoted']));
        if ($stale !== [] && !$confirmStale) {
            throw new ProposalsRejectedException(
                'Some provider prices were checked more than ' . PriceBook::STALE_DAYS . ' days ago. Check them again, or send as they are.',
                409,
                ['code' => 'stale_prices', 'entries' => array_map(static fn (array $c): array => ['price_entry_id' => $c['price_entry_id'], 'provider' => $c['provider'], 'items' => $c['items'], 'checked_on' => $c['checked_on']], $stale)]
            );
        }
        try {
            $this->hooks?->dispatch(Events::PROPOSALS_PROPOSAL_SENDING, [
                'tenant_id' => $tenantId, 'proposal_id' => $id, 'title' => $view['title'], 'contact_id' => $view['contact_id'], 'deal_id' => $view['deal_id'],
                'currency' => $view['currency'], 'total_minor' => $view['totals']['total_minor'], 'valid_until' => $view['valid_until'], 'acting_profile_id' => $actor,
                'items' => array_map(static fn (array $i): array => ['key' => $i['key'], 'minutes' => $i['minutes'], 'price_minor' => $i['price_minor']], $view['items']),
            ]);
        } catch (HookVetoException $e) {
            throw ProposalsRejectedException::conflict($e->reason(), 'vetoed');
        }

        return $this->selling(fn (): array => $this->db->transaction(function () use ($tenantId, $id, $actor): array {
            $this->draft($tenantId, $id, true);
            // Priced once more under the lock, so what goes out is what is stored.
            $this->store($tenantId, $id);
            $row = $this->row($tenantId, $id);
            $view = $this->view($tenantId, $row);
            if ($view['tax_over']) { // Archived since it was looked at.
                throw ProposalsRejectedException::field('tax_category', self::TAX_OVER, code: 'tax_over');
            }
            $number = is_string($row['number']) && $row['number'] !== '' ? $row['number'] : sprintf('PRP-%04d', $this->sequences->next($tenantId, 'sales:proposal'));
            $this->change($tenantId, $id, [
                'number' => $number, 'rules' => (string) json_encode($view['rules']), 'tax_bp' => $view['tax_bp'],
                'running_costs' => (string) json_encode($view['running_costs'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $approval = $this->quotes->needsApproval($tenantId);
            $ready = true;
            foreach ($view['contracts'] as $position => $contract) {
                $items = array_values(array_filter($view['items'], static fn (array $i): bool => $i['contract'] === $contract['key']));
                $quote = $this->quotes->create($tenantId, $actor, [
                    'contact_id' => $view['contact_id'], 'valid_until' => $view['valid_until'], 'currency' => $view['currency'],
                    'notes' => $number . ' · ' . ($contract['names']['en'] ?? $view['title']), 'terms' => $this->quoteTerms($view),
                    'lines' => $this->quoteLines($view, $contract, $items),
                ], ['proposal_id' => $id, 'deal_id' => $view['deal_id'], 'agent_id' => $view['agent_id'], 'on_behalf_of' => $view['on_behalf_of_profile_id']])['quote'];
                $phaseId = $this->db->insert(
                    'INSERT INTO prop_phase_quotes (tenant_id, proposal_id, group_id, position, names, totals, quote_id) VALUES (:tenant_id, :id, :group_id, :position, :names, :totals, :quote_id)',
                    [
                        ':tenant_id' => $tenantId, ':id' => $id, ':group_id' => $contract['group_id'], ':position' => $position + 1, ':names' => ProposalText::encode($contract['names']),
                        ':totals' => (string) json_encode($contract['totals']), ':quote_id' => $quote['id'],
                    ]
                );
                foreach ($items as $item) {
                    $this->db->run(
                        'UPDATE prop_proposal_items SET phase_quote_id = :phase_id, group_id = :group_id, group_names = :group_names WHERE tenant_id = :tenant_id AND id = :id',
                        [':phase_id' => $phaseId, ':group_id' => $item['group_id'], ':group_names' => ProposalText::encode($item['group_names']), ':tenant_id' => $tenantId, ':id' => $item['id']]
                    );
                    if ($item['credit'] !== null) {
                        $this->takeCredit($tenantId, $item['credit']['source_item_id'], $item['id'], $item['credit_minor']);
                    }
                }
                if ($approval) {
                    $ready = $this->quotes->submit($tenantId, $quote['id'], $actor, true)['status'] === 'ready' && $ready;
                }
            }
            if (!$ready) {
                $this->change($tenantId, $id, ['status' => 'waiting_approval', 'submitted_at' => $this->stamp()]);

                return ['proposal' => $this->get($tenantId, $id), 'sent' => false, 'token' => null, 'scope_token' => null];
            }

            return $this->out($tenantId, $id, $actor);
        }));
    }

    /**
     * Back to a draft while its quotes wait for approval (or were sent back):
     * they are withdrawn, and the proposal can change again.
     *
     * @return array<string, mixed>
     */
    public function reopen(int $tenantId, int $id, ?int $actor): array
    {
        if ($this->row($tenantId, $id)['status'] !== 'waiting_approval') {
            throw ProposalsRejectedException::conflict('Only a proposal waiting for approval goes back to a draft. To change a sent one, start a new one from it.', 'not_waiting');
        }
        $this->selling(fn (): bool => $this->db->transaction(function () use ($tenantId, $id, $actor): bool {
            $quotes = $this->phaseRows($tenantId, $id);
            $this->releaseCredits($tenantId, $id, null);
            $this->db->run('UPDATE prop_proposal_items SET phase_quote_id = NULL WHERE tenant_id = :tenant_id AND proposal_id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
            $this->db->run('DELETE FROM prop_phase_quotes WHERE tenant_id = :tenant_id AND proposal_id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
            $this->change($tenantId, $id, ['status' => 'draft', 'submitted_at' => null, 'rules' => null, 'running_costs' => null]);
            foreach ($quotes as $q) {
                if (in_array($q['quote_status'], ['draft', 'waiting_approval', 'ready'], true)) {
                    $this->quotes->cancel($tenantId, (int) $q['quote_id'], $actor, true);
                }
            }
            $this->store($tenantId, $id);

            return true;
        }));

        return $this->get($tenantId, $id);
    }

    /**
     * Withdraws a proposal: a draft, or every phase the customer has not
     * decided yet. Phases already accepted stay.
     *
     * @return array<string, mixed>
     */
    public function cancel(int $tenantId, int $id, ?int $actor): array
    {
        $row = $this->row($tenantId, $id);
        if (!in_array($row['status'], ['draft', 'waiting_approval', 'sent', 'partly_accepted'], true)) {
            throw ProposalsRejectedException::conflict('This proposal is already ' . str_replace('_', ' ', (string) $row['status']), (string) $row['status']);
        }
        $this->selling(fn (): bool => $this->db->transaction(function () use ($tenantId, $id, $actor, $row): bool {
            $open = array_filter($this->phaseRows($tenantId, $id), static fn (array $q): bool => in_array($q['quote_status'], ['draft', 'waiting_approval', 'ready', 'sent'], true));
            if (in_array($row['status'], ['draft', 'waiting_approval'], true)) {
                $this->releaseCredits($tenantId, $id, null);
                $this->change($tenantId, $id, ['status' => 'cancelled', 'cancelled_at' => $this->stamp()]);
            } elseif ($open === []) {
                throw ProposalsRejectedException::conflict('The customer has decided every phase', 'decided');
            }
            foreach ($open as $q) {
                $this->quotes->cancel($tenantId, (int) $q['quote_id'], $actor, true);
            }

            return true;
        }));
        $this->sync($tenantId, $id);

        return $this->get($tenantId, $id);
    }

    /** A new customer link for a proposal that has gone out; the old one stops working. */
    public function newLink(int $tenantId, int $id): string
    {
        $row = $this->row($tenantId, $id);
        if ($row['sent_at'] === null) {
            throw ProposalsRejectedException::conflict('Only a proposal that has gone out has a link', 'not_sent');
        }
        $token = PublicToken::make(32);
        $this->change($tenantId, $id, ['public_token_hash' => PublicToken::hash($token)]);

        return $token;
    }

    /** The paper it went out as, kept once. */
    public function keepDocument(int $tenantId, int $id, int $documentId): void
    {
        $this->db->run(
            'UPDATE prop_proposals SET document_id = :document_id WHERE tenant_id = :tenant_id AND id = :id AND sent_at IS NOT NULL AND document_id IS NULL',
            [':document_id' => $documentId, ':tenant_id' => $tenantId, ':id' => $id]
        );
    }

    // ── deciding ─────────────────────────────────────────────────────────

    /**
     * The customer's answer on one phase, by name. `$actor` is the person who
     * recorded it, or null when the customer answered online.
     *
     * @return array<string, mixed>
     */
    public function decide(int $tenantId, int $id, int $phaseId, bool $accepted, string $name, string $reason, ?int $actor, bool $online): array
    {
        $this->row($tenantId, $id);
        $phase = $this->db->one(
            'SELECT quote_id FROM prop_phase_quotes WHERE tenant_id = :tenant_id AND proposal_id = :id AND id = :phase_id',
            [':tenant_id' => $tenantId, ':id' => $id, ':phase_id' => $phaseId]
        ) ?? throw ProposalsRejectedException::notFound('Phase');
        $this->selling(fn (): array => $this->quotes->decide($tenantId, (int) $phase['quote_id'], $accepted, $name, $reason, $actor, $online, true));
        $this->sync($tenantId, $id);

        return $this->get($tenantId, $id);
    }

    /** A quote was accepted, declined, withdrawn or expired: its proposal follows. Does nothing for other quotes. */
    public function quoteChanged(int $tenantId, int $quoteId): void
    {
        $phase = $this->db->one('SELECT proposal_id FROM prop_phase_quotes WHERE tenant_id = :tenant_id AND quote_id = :quote_id', [':tenant_id' => $tenantId, ':quote_id' => $quoteId]);
        if ($phase !== null) {
            $this->sync($tenantId, (int) $phase['proposal_id']);
        }
    }

    /**
     * Brings a sent proposal up to its quotes: phases accepted or closed, the
     * credits of closed ones given back, and its own status. Safe to run any
     * number of times.
     */
    private function sync(int $tenantId, int $id): void
    {
        $row = $this->row($tenantId, $id);
        if ($row['sent_at'] === null) {
            return;
        }
        $events = [];
        $this->db->transaction(function () use ($tenantId, $id, $row, &$events): void {
            $states = [];
            foreach ($this->phaseRows($tenantId, $id) as $phase) {
                $status = (string) $phase['quote_status'];
                if ($status === 'sent' && (string) $phase['valid_until'] < $this->today()->format('Y-m-d')) {
                    $status = (string) $this->quotes->publicView($tenantId, (int) $phase['quote_id'])['status'];
                }
                $state = in_array($status, ['accepted', 'converted'], true) ? 'accepted' : $status;
                $states[] = $state;
                $payload = [
                    'tenant_id' => $tenantId, 'proposal_id' => $id, 'number' => (string) $row['number'], 'phase_id' => (int) $phase['id'],
                    'phase' => ProposalText::decode($phase['names']), 'quote_id' => (int) $phase['quote_id'], 'contact_id' => (int) $row['contact_id'],
                    'deal_id' => InventoryDb::int($row['deal_id']), 'total_minor' => (int) $phase['total_minor'], 'currency' => (string) $row['currency'],
                    'decided_by_name' => (string) $phase['decided_by_name'], 'acting_profile_id' => InventoryDb::int($phase['decided_by_profile_id']),
                ];
                if ($state === 'accepted') {
                    if ($this->mark($tenantId, (int) $phase['id'], 'accepted_at')) {
                        (new ProposalTimeCodes($this->db))->open($tenantId, $id, (int) $phase['id']);
                        $events[] = [Events::PROPOSALS_PHASE_ACCEPTED, $payload];
                    }
                } elseif ($state !== 'sent' && $this->mark($tenantId, (int) $phase['id'], 'closed_at')) {
                    $this->releaseCredits($tenantId, $id, (int) $phase['id']);
                    if ($state === 'declined') {
                        $events[] = [Events::PROPOSALS_PHASE_DECLINED, $payload + ['reason' => (string) $phase['decline_reason']]];
                    }
                }
            }
            $accepted = in_array('accepted', $states, true);
            $next = match (true) {
                $states !== [] && array_unique($states) === ['accepted'] => 'accepted',
                $accepted => 'partly_accepted',
                in_array('sent', $states, true) => 'sent',
                in_array('declined', $states, true) => 'declined',
                in_array('expired', $states, true) => 'expired',
                default => 'cancelled',
            };
            if ($next !== $row['status']) {
                $this->change($tenantId, $id, ['status' => $next] + ($next === 'cancelled' ? ['cancelled_at' => $this->stamp()] : []));
            }
        });
        foreach ($events as [$event, $payload]) {
            $this->event($event, $payload);
        }
    }

    /** Proposals whose quotes have been decided or have run out since: the daily expiry runs without this service. */
    private function syncDue(int $tenantId): void
    {
        foreach ($this->db->all(
            "SELECT DISTINCT p.id FROM prop_proposals p
               JOIN prop_phase_quotes f ON f.tenant_id = p.tenant_id AND f.proposal_id = p.id
               JOIN sales_quotes q ON q.tenant_id = f.tenant_id AND q.id = f.quote_id
              WHERE p.tenant_id = :tenant_id AND p.status IN ('sent', 'partly_accepted') AND f.accepted_at IS NULL AND f.closed_at IS NULL
                AND (q.status <> 'sent' OR q.valid_until < :today)
              ORDER BY p.id LIMIT 100",
            [':tenant_id' => $tenantId, ':today' => $this->today()->format('Y-m-d')]
        ) as $r) {
            $this->sync($tenantId, (int) $r['id']);
        }
    }

    private function mark(int $tenantId, int $phaseId, string $column): bool
    {
        $column = $column === 'accepted_at' ? 'accepted_at' : 'closed_at';

        return $this->db->run(
            'UPDATE prop_phase_quotes SET ' . $column . ' = :now WHERE tenant_id = :tenant_id AND id = :id AND accepted_at IS NULL AND closed_at IS NULL',
            [':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $phaseId]
        )->rowCount() === 1;
    }

    // ── sending helpers ──────────────────────────────────────────────────

    /** @return array{proposal: array<string, mixed>, sent: bool, token: ?string, scope_token: ?string} */
    private function sendApproved(int $tenantId, int $id, ?int $actor): array
    {
        $statuses = array_column($this->phaseRows($tenantId, $id), 'quote_status');
        if (array_intersect($statuses, ['draft', 'cancelled']) !== []) {
            throw ProposalsRejectedException::conflict('A phase was sent back by its approvers. Go back to the draft, change it and send it again.', 'sent_back');
        }
        if (in_array('waiting_approval', $statuses, true)) {
            throw ProposalsRejectedException::conflict('This proposal is still waiting for approval', 'waiting_approval');
        }

        return $this->selling(fn (): array => $this->db->transaction(fn (): array => $this->out($tenantId, $id, $actor)));
    }

    /**
     * Every phase's quote goes out, and the proposal with them.
     *
     * @return array{proposal: array<string, mixed>, sent: bool, token: ?string, scope_token: ?string}
     */
    private function out(int $tenantId, int $id, ?int $actor): array
    {
        foreach ($this->phaseRows($tenantId, $id) as $phase) {
            $this->quotes->send($tenantId, (int) $phase['quote_id'], $actor, true);
        }
        $token = PublicToken::make(32);
        $scope = PublicToken::make(32);
        $this->change($tenantId, $id, [
            'status' => 'sent', 'sent_at' => $this->stamp(), 'sent_by_profile_id' => $actor,
            'public_token_hash' => PublicToken::hash($token), 'scope_token_hash' => PublicToken::hash($scope),
        ]);
        $proposal = $this->get($tenantId, $id);
        $this->event(Events::PROPOSALS_PROPOSAL_SENT, [
            'tenant_id' => $tenantId, 'proposal_id' => $id, 'number' => $proposal['number'], 'title' => $proposal['title'], 'contact_id' => $proposal['contact_id'],
            'deal_id' => $proposal['deal_id'], 'currency' => $proposal['currency'], 'total_minor' => $proposal['totals']['total_minor'],
            'valid_until' => $proposal['valid_until'], 'quote_ids' => array_column($proposal['contracts'], 'quote_id'), 'acting_profile_id' => $actor,
        ]);

        return ['proposal' => $proposal, 'sent' => true, 'token' => $token, 'scope_token' => $scope];
    }

    private function takeCredit(int $tenantId, int $sourceItemId, int $itemId, int $amount): void
    {
        try {
            $this->db->run(
                'INSERT INTO prop_credit_uses (tenant_id, source_item_id, item_id, amount_minor) VALUES (:tenant_id, :source, :item, :amount)',
                [':tenant_id' => $tenantId, ':source' => $sourceItemId, ':item' => $itemId, ':amount' => $amount]
            );
        } catch (\PDOException $e) {
            if (InventoryDb::isUniqueViolation($e)) {
                throw ProposalsRejectedException::conflict('Another proposal just used one of these credits. Look at the prices again and send.', 'credit_used');
            }
            throw $e;
        }
    }

    private function releaseCredits(int $tenantId, int $id, ?int $phaseId): void
    {
        $this->db->run(
            'DELETE FROM prop_credit_uses WHERE tenant_id = :tenant_id AND item_id IN (
                SELECT i.id FROM prop_proposal_items i WHERE i.tenant_id = :items_tenant_id AND i.proposal_id = :id' . ($phaseId === null ? '' : ' AND i.phase_quote_id = :phase_id') . ')',
            [':tenant_id' => $tenantId, ':items_tenant_id' => $tenantId, ':id' => $id] + ($phaseId === null ? [] : [':phase_id' => $phaseId])
        );
    }

    /**
     * @param array<string, mixed> $view
     * @param array<string, mixed> $contract
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function quoteLines(array $view, array $contract, array $items): array
    {
        $ar = $view['language'] === 'ar';
        $money = static fn (int $minor): string => Currency::display($minor, (string) $view['currency']);
        $tax = ['tax_bp' => $view['tax_bp'], 'tax_category' => $view['tax_category']];
        $lines = [];
        foreach ($items as $item) {
            $names = $item['version']['names'];
            $name = $view['language'] === 'both' ? ($names['en'] ?? '') . ' / ' . ($names['ar'] ?? '') : self::in($names, $ar ? 'ar' : 'en');
            $parts = [];
            if ($item['version']['pricing'] === 'hours') {
                $hours = rtrim(rtrim(number_format($item['minutes'] / 60, 2, '.', ''), '0'), '.');
                $parts[] = $ar ? NumberForms::fill('{hours: one ساعة واحدة | two ساعتان | few # ساعات | other # ساعة}', ['hours' => $hours], 'ar') : $hours . ' hours';
            }
            if ($item['reuse_minor'] > 0) {
                $parts[] = ($ar ? 'عمل مشترك ' : 'shared work ') . "\u{2212}" . $money($item['reuse_minor']);
            }
            if ($item['credit_minor'] > 0) {
                $parts[] = ($ar ? 'رصيد عن عمل سابق ' : 'credit for earlier work ') . "\u{2212}" . $money($item['credit_minor']);
            }
            $detail = $parts === [] ? '' : ' (' . implode($ar ? '، ' : ', ', $parts) . ')';
            $lines[] = ['description' => mb_substr($name, 0, 500 - mb_strlen($detail)) . $detail, 'quantity' => '1', 'price_minor' => $item['price_minor']] + $tax;
        }
        if ($contract['totals']['care_minor'] > 0) {
            $lines[] = ['description' => $ar ? 'السنة الأولى من العناية' : 'First year of care', 'quantity' => '1', 'price_minor' => $contract['totals']['care_minor']] + $tax;
        }

        return $lines;
    }

    /** @param array<string, mixed> $view */
    private function quoteTerms(array $view): string
    {
        $lang = $view['language'] === 'ar' ? 'ar' : 'en';

        return mb_substr(trim(self::in($view['payment_terms'], $lang) . "\n\n" . self::in($view['terms'], $lang)), 0, 4000);
    }

    /**
     * Runs work on the proposal's quotes; a quote's refusal is the proposal's.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function selling(callable $work): mixed
    {
        try {
            return $work();
        } catch (SalesRejectedException $e) {
            throw new ProposalsRejectedException($e->clientMessage, $e->status, $e->extra);
        }
    }

    // ── picking ──────────────────────────────────────────────────────────

    /**
     * The options a proposal can have: published and not archived, by id.
     *
     * @param array<string, mixed> $catalog
     * @return array<int, array<string, mixed>>
     */
    private function pickable(array $catalog): array
    {
        $groups = array_column(array_filter($catalog['groups'], static fn (array $g): bool => $g['archived_at'] === null), 'id', 'id');
        $out = [];
        foreach ($catalog['options'] as $option) {
            if ($option['current'] !== null && $option['archived_at'] === null && isset($groups[$option['group_id']])) {
                $out[$option['id']] = $option;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $template
     * @param array<string, mixed>|null $from
     * @param array<string, mixed> $catalog
     * @return list<array{option_id: int, name: string, minutes: ?int, reason: string}>
     */
    private function startingPicks(int $tenantId, ?array $template, ?array $from, array $catalog): array
    {
        $picks = [];
        if ($template !== null) {
            $byKey = array_column($catalog['options'], null, 'key');
            foreach ($template['picks'] as $pick) {
                $option = $byKey[$pick['key']] ?? null;
                $picks[] = [
                    'option_id' => (int) ($option['id'] ?? 0), 'name' => (string) ($option['current']['name'] ?? $pick['key']),
                    'minutes' => InventoryDb::int($pick['minutes'] ?? null), 'reason' => mb_substr((string) $template['name'], 0, 300),
                ];
            }
        }
        if ($from !== null) {
            foreach ($this->itemRows($tenantId, $from) as $item) {
                // What only came along because something needed it is worked out again.
                if ($item['added_by_rule'] === 'requires' && !$item['adjusted']) {
                    continue;
                }
                $picks[] = [
                    'option_id' => $item['option_id'], 'name' => (string) $item['version']['name'],
                    'minutes' => $item['adjusted'] ? $item['minutes'] : null, 'reason' => $item['adjust_reason'],
                ];
            }
        }

        return $picks;
    }

    /**
     * @param array<string, mixed> $option
     * @param array<int, array<string, mixed>> $options
     * @return array{added: list<string>, removed: list<string>}
     */
    private function addWithNeeds(int $tenantId, int $id, array $option, array $options, ?string $rule = null): array
    {
        $picked = $this->pickedIds($tenantId, $id);
        if (isset($picked[$option['id']])) {
            if ($rule === null && $picked[$option['id']] === 'requires') {
                // Asked for by name now, so it stays when what needed it goes.
                $this->db->run(
                    'UPDATE prop_proposal_items SET added_by_rule = NULL WHERE tenant_id = :tenant_id AND proposal_id = :id AND option_id = :option_id',
                    [':tenant_id' => $tenantId, ':id' => $id, ':option_id' => $option['id']]
                );
            }

            return ['added' => [], 'removed' => []];
        }
        $removed = [];
        foreach (array_keys($picked) as $otherId) {
            if (!isset($options[$otherId]) || !self::eitherOr($option, $options[$otherId])) {
                continue;
            }
            if ($options[$otherId]['current']['always_included']) {
                throw ProposalsRejectedException::conflict($options[$otherId]['current']['name'] . ' is part of every proposal, so this can\'t take its place', 'always_included');
            }
            $this->unpick($tenantId, $id, $otherId);
            $removed[] = (string) $options[$otherId]['current']['name'];
        }
        $this->pick($tenantId, $id, $option, $rule);
        $added = [(string) $option['current']['name']];

        return ['added' => array_merge($added, $this->addNeeds($tenantId, $id, $option, $options)), 'removed' => $removed];
    }

    /**
     * Adds what an option needs, and what that needs, unless something picked
     * already takes its place.
     *
     * @param array<string, mixed> $option
     * @param array<int, array<string, mixed>> $options
     * @return list<string> the names added
     */
    private function addNeeds(int $tenantId, int $id, array $option, array $options): array
    {
        $added = [];
        $queue = [$option];
        while ($queue !== []) {
            $current = array_shift($queue);
            $picked = array_intersect_key($options, $this->pickedIds($tenantId, $id));
            foreach ($current['current']['requires'] as $need) {
                $needed = $options[$need['option_id']] ?? null;
                if ($needed === null || isset($picked[$needed['id']]) || array_filter($picked, static fn (array $p): bool => self::eitherOr($p, $needed)) !== []) {
                    continue;
                }
                $this->pick($tenantId, $id, $needed, 'requires');
                $picked[$needed['id']] = $needed;
                $added[] = (string) $needed['current']['name'];
                $queue[] = $needed;
            }
        }

        return $added;
    }

    /**
     * Two options of which a proposal has at most one.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function eitherOr(array $a, array $b): bool
    {
        return in_array($b['id'], array_column($a['current']['replaces'], 'option_id'), true)
            || in_array($a['id'], array_column($b['current']['replaces'], 'option_id'), true);
    }

    /**
     * What a version needs that is not there, itself or by its either-or partner.
     *
     * @param array<string, mixed> $version
     * @param array<int, array<string, mixed>> $picked items by option id
     * @return list<int>
     */
    private function unmetNeeds(array $version, array $picked): array
    {
        $unmet = [];
        foreach ($version['requires'] as $need) {
            if (isset($picked[$need['option_id']])) {
                continue;
            }
            foreach ($picked as $other) {
                if (in_array($need['option_id'], array_column($other['version']['replaces'], 'option_id'), true)) {
                    continue 2;
                }
            }
            $unmet[] = (int) $need['option_id'];
        }

        return $unmet;
    }

    /** @return array<int, string> option id => why it was added ('' when picked by name) */
    private function pickedIds(int $tenantId, int $id): array
    {
        $out = [];
        foreach ($this->db->all('SELECT option_id, added_by_rule FROM prop_proposal_items WHERE tenant_id = :tenant_id AND proposal_id = :id', [':tenant_id' => $tenantId, ':id' => $id]) as $r) {
            $out[(int) $r['option_id']] = (string) $r['added_by_rule'];
        }

        return $out;
    }

    /** @param array<string, mixed> $option */
    private function pick(int $tenantId, int $id, array $option, ?string $rule): void
    {
        if (count($this->pickedIds($tenantId, $id)) >= self::MAX_ITEMS) {
            throw ProposalsRejectedException::field('option_id', 'A proposal has at most ' . self::MAX_ITEMS . ' options', code: 'options_many', more: ['max' => self::MAX_ITEMS]);
        }
        $version = $option['current'];
        $this->db->run(
            'INSERT INTO prop_proposal_items (tenant_id, proposal_id, option_id, option_version_id, group_id, minutes, added_by_rule, feature_key)
             VALUES (:tenant_id, :id, :option_id, :version_id, :group_id, :minutes, :rule, :feature) ON CONFLICT DO NOTHING',
            [
                ':tenant_id' => $tenantId, ':id' => $id, ':option_id' => $option['id'], ':version_id' => $version['id'], ':group_id' => $option['group_id'],
                ':minutes' => $version['default_minutes'], ':rule' => $rule, ':feature' => $version['feature_key'],
            ]
        );
    }

    private function unpick(int $tenantId, int $id, int $optionId): void
    {
        $this->db->run('DELETE FROM prop_proposal_items WHERE tenant_id = :tenant_id AND proposal_id = :id AND option_id = :option_id', [':tenant_id' => $tenantId, ':id' => $id, ':option_id' => $optionId]);
    }

    /** @param array<string, mixed> $changes */
    private function adjust(int $tenantId, int $id, int $optionId, array $changes): void
    {
        $item = $this->db->one(
            'SELECT i.id, i.minutes, i.adjust_reason, v.pricing, v.default_minutes FROM prop_proposal_items i
               JOIN prop_option_versions v ON v.tenant_id = i.tenant_id AND v.id = i.option_version_id
              WHERE i.tenant_id = :tenant_id AND i.proposal_id = :id AND i.option_id = :option_id',
            [':tenant_id' => $tenantId, ':id' => $id, ':option_id' => $optionId]
        ) ?? throw ProposalsRejectedException::notFound('Option');
        $minutes = $changes['minutes'] ?? (int) $item['minutes'];
        if (array_key_exists('minutes', $changes)) {
            if ($item['pricing'] !== 'hours') {
                throw ProposalsRejectedException::field('minutes', 'This option has a fixed price, not hours', code: 'fixed_price');
            }
            if (!is_int($minutes) || $minutes < 1 || $minutes > 600000) {
                throw ProposalsRejectedException::field('minutes', 'Type the time this takes, more than 0', code: 'needs_time');
            }
        }
        $reason = self::reason($changes['adjust_reason'] ?? $item['adjust_reason'], 'adjust_reason');
        if ($minutes === (int) $item['default_minutes']) {
            $reason = '';
        } elseif ($reason === '') {
            throw ProposalsRejectedException::field('adjust_reason', 'Say why the hours differ for this customer', code: 'why_hours');
        }
        $set = 'minutes = :minutes, adjust_reason = :reason';
        $params = [':minutes' => $minutes, ':reason' => $reason, ':tenant_id' => $tenantId, ':id' => (int) $item['id']];
        if (array_key_exists('credit_removed_reason', $changes)) {
            $removed = $changes['credit_removed_reason'] === null ? null : self::reason($changes['credit_removed_reason'], 'credit_removed_reason');
            if ($removed === '') {
                throw ProposalsRejectedException::field('credit_removed_reason', 'Say why the credit is left out', code: 'why_credit');
            }
            $set .= ', credit_removed_reason = :removed';
            $params[':removed'] = $removed;
        }
        $this->db->run('UPDATE prop_proposal_items SET ' . $set . ', updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', $params);
    }

    // ── working out ──────────────────────────────────────────────────────

    /**
     * A proposal's items in catalog order, each with its version.
     *
     * @param array<string, mixed> $row
     * @return list<array<string, mixed>>
     */
    private function itemRows(int $tenantId, array $row): array
    {
        $rows = $this->db->all(
            'SELECT i.*, o.key, o.current_version_id, o.archived_at AS option_archived_at, o.position AS option_position, o.group_id AS live_group_id,
                    g.position AS group_position, g.is_phase, g.names AS live_group_names, g.name AS live_group_name, v.default_minutes
               FROM prop_proposal_items i
               JOIN prop_options o ON o.tenant_id = i.tenant_id AND o.id = i.option_id
               JOIN prop_groups g ON g.tenant_id = o.tenant_id AND g.id = o.group_id
               JOIN prop_option_versions v ON v.tenant_id = i.tenant_id AND v.id = i.option_version_id
              WHERE i.tenant_id = :tenant_id AND i.proposal_id = :id
              ORDER BY ' . (self::frozen($row) ? 'i.position, i.id' : 'g.position, g.id, o.position, o.id'),
            [':tenant_id' => $tenantId, ':id' => (int) $row['id']]
        );
        $versions = $this->catalog->versions($tenantId, array_map(static fn (array $r): int => (int) $r['option_version_id'], $rows));

        return array_map(static function (array $r) use ($row, $versions): array {
            $version = $versions[(int) $r['option_version_id']];
            $names = ProposalText::decode($r['live_group_names']);
            $names = $names === [] ? ['en' => (string) $r['live_group_name']] : $names;
            $frozen = self::frozen($row);

            return [
                'id' => (int) $r['id'],
                'option_id' => (int) $r['option_id'],
                'key' => (string) $r['key'],
                'option_version_id' => (int) $r['option_version_id'],
                'version' => $version,
                'group_id' => $frozen ? InventoryDb::int($r['group_id']) : (int) $r['live_group_id'],
                'group_names' => $frozen ? ProposalText::decode($r['group_names']) : $names,
                'is_phase' => DbBool::of($r['is_phase']),
                'default_minutes' => (int) $r['default_minutes'],
                'minutes' => (int) $r['minutes'],
                'adjusted' => (int) $r['minutes'] !== (int) $r['default_minutes'],
                'adjust_reason' => (string) $r['adjust_reason'],
                'credit_removed_reason' => is_string($r['credit_removed_reason']) ? $r['credit_removed_reason'] : null,
                'added_by_rule' => is_string($r['added_by_rule']) && $r['added_by_rule'] !== '' ? $r['added_by_rule'] : null,
                'newer_version' => !$frozen && $r['option_archived_at'] === null && InventoryDb::int($r['current_version_id']) !== (int) $r['option_version_id'],
                'phase_quote_id' => InventoryDb::int($r['phase_quote_id']),
                'list_price_minor' => (int) $r['list_price_minor'],
                'reuse_of_item_id' => InventoryDb::int($r['reuse_of_item_id']),
                'reuse_minor' => (int) $r['reuse_minor'],
                'credit_minor' => (int) $r['credit_minor'],
                'price_minor' => (int) $r['price_minor'],
            ];
        }, $rows);
    }

    /**
     * Once it is on its way out, a proposal shows what was stored, not what the catalog says now.
     *
     * @param array<string, mixed> $row
     */
    private static function frozen(array $row): bool
    {
        return $row['status'] !== 'draft' && $row['rules'] !== null;
    }

    /**
     * Which contract each item belongs to: its phase, a heading's items the
     * phase before them, and everything one contract when no phase is picked.
     *
     * @param list<array<string, mixed>> $items
     * @return array{0: array<int, int>, 1: list<array{key: int, group_id: ?int, names: array<string, string>}>}
     */
    private static function contracts(array $items): array
    {
        $phases = [];
        foreach ($items as $item) {
            if ($item['is_phase'] && $item['group_id'] !== null) {
                $phases[$item['group_id']] = ['key' => $item['group_id'], 'group_id' => $item['group_id'], 'names' => $item['group_names']];
            }
        }
        if ($phases === []) {
            return [array_fill_keys(array_column($items, 'id'), 0), $items === [] ? [] : [['key' => 0, 'group_id' => null, 'names' => []]]];
        }
        $of = [];
        $current = array_key_first($phases);
        foreach ($items as $item) {
            if ($item['group_id'] !== null && isset($phases[$item['group_id']])) {
                $current = $item['group_id'];
            }
            $of[$item['id']] = $current;
        }

        return [$of, array_values($phases)];
    }

    /**
     * Earlier work this customer paid for and has no credit from yet: items
     * of accepted phases whose invoices are all paid in full.
     *
     * @param array<string, mixed> $row
     * @return array<int, array{item_id: int, feature_key: string, paid_minor: int, proposal_id: int, number: string}>
     */
    private function creditSources(int $tenantId, array $row): array
    {
        $out = [];
        foreach ($this->db->all(
            "SELECT i.id, i.feature_key, i.price_minor, p.id AS proposal_id, p.number
               FROM prop_proposal_items i
               JOIN prop_proposals p ON p.tenant_id = i.tenant_id AND p.id = i.proposal_id
               JOIN prop_phase_quotes f ON f.tenant_id = i.tenant_id AND f.id = i.phase_quote_id
               JOIN sales_quotes q ON q.tenant_id = f.tenant_id AND q.id = f.quote_id
              WHERE i.tenant_id = :tenant_id AND p.id <> :id AND p.currency = :currency AND i.feature_key IS NOT NULL AND i.price_minor > 0
                AND (p.contact_id = :contact_id OR p.company_id = :company_id) AND q.status IN ('accepted', 'converted')
                AND EXISTS (SELECT 1 FROM sales_quote_conversions v WHERE v.tenant_id = q.tenant_id AND v.quote_id = q.id AND v.target = 'invoice')
                AND NOT EXISTS (SELECT 1 FROM sales_quote_conversions v LEFT JOIN acc_invoices n ON n.tenant_id = v.tenant_id AND n.id = v.target_id
                                 WHERE v.tenant_id = q.tenant_id AND v.quote_id = q.id AND v.target = 'invoice' AND (n.status IS NULL OR n.status <> 'paid'))
                AND NOT EXISTS (SELECT 1 FROM acc_invoices n WHERE n.tenant_id = q.tenant_id AND n.quote_id = q.id AND n.kind = 'sale' AND n.status <> 'paid')
                AND NOT EXISTS (SELECT 1 FROM prop_credit_uses u WHERE u.tenant_id = i.tenant_id AND u.source_item_id = i.id)",
            [
                ':tenant_id' => $tenantId, ':id' => (int) $row['id'], ':currency' => (string) $row['currency'],
                ':contact_id' => (int) $row['contact_id'], ':company_id' => InventoryDb::int($row['company_id']) ?? 0,
            ]
        ) as $r) {
            $out[(int) $r['id']] = [
                'item_id' => (int) $r['id'], 'feature_key' => (string) $r['feature_key'], 'paid_minor' => (int) $r['price_minor'],
                'proposal_id' => (int) $r['proposal_id'], 'number' => (string) $r['number'],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $items
     * @param array<int, int> $of
     * @return array<string, mixed> the pricer's answer with `rules`, `tax_bp` and `sources`
     */
    private function worked(int $tenantId, array $row, array $items, array $of): array
    {
        $catalog = $this->db->one(
            'SELECT round_to_minor, reuse_share_bp, credit_cap_bp, care_bp FROM prop_catalogs WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => (int) $row['catalog_id']]
        ) ?? throw ProposalsRejectedException::notFound('Catalog');
        $rules = [
            'round_to_minor' => (int) $catalog['round_to_minor'], 'reuse_share_bp' => (int) $catalog['reuse_share_bp'],
            'credit_cap_bp' => (int) $catalog['credit_cap_bp'], 'care_bp' => InventoryDb::int($catalog['care_bp']),
        ];
        $taxBp = ($this->taxRate)($tenantId, (string) $row['tax_category'], $this->today()->format('Y-m-d'));
        $sources = $this->creditSources($tenantId, $row);

        return ProposalPricer::price($rules, InventoryDb::int($row['rate_minor']), $taxBp, array_map(static fn (array $i): array => [
            'id' => $i['id'], 'contract' => $of[$i['id']], 'pricing' => $i['version']['pricing'], 'minutes' => $i['minutes'],
            'fixed_price_minor' => $i['version']['fixed_price_minor'], 'feature_key' => $i['version']['feature_key'],
            'credit_removed' => $i['credit_removed_reason'] !== null,
        ], $items), array_values(array_map(static fn (array $s): array => ['item_id' => $s['item_id'], 'feature_key' => $s['feature_key'], 'paid_minor' => $s['paid_minor']], $sources)))
            + ['rules' => $rules, 'tax_bp' => $taxBp, 'sources' => $sources];
    }

    /** Writes a draft's prices and totals, so lists and sent proposals read what was worked out. */
    private function store(int $tenantId, int $id): void
    {
        $row = $this->row($tenantId, $id);
        $items = $this->itemRows($tenantId, $row);
        [$of] = self::contracts($items);
        $worked = $this->worked($tenantId, $row, $items, $of);
        foreach ($items as $position => $item) {
            $p = $worked['items'][$item['id']];
            $this->db->run(
                'UPDATE prop_proposal_items SET position = :position, list_price_minor = :list, reuse_of_item_id = :reuse_of, reuse_minor = :reuse,
                        credit_minor = :credit, price_minor = :price WHERE tenant_id = :tenant_id AND id = :id',
                [
                    ':position' => $position + 1, ':list' => $p['list_price_minor'], ':reuse_of' => $p['reuse_of_item_id'], ':reuse' => $p['reuse_minor'],
                    ':credit' => $p['credit_minor'], ':price' => $p['price_minor'], ':tenant_id' => $tenantId, ':id' => $item['id'],
                ]
            );
        }
        $this->change($tenantId, $id, [
            'net_minor' => $worked['totals']['net_minor'], 'tax_minor' => $worked['totals']['tax_minor'], 'total_minor' => $worked['totals']['total_minor'],
        ]);
    }

    /**
     * What the providers charge, from the picked options. One subscription
     * serves every option that needs it, so the largest quantity counts;
     * things priced by use add up.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function runningCosts(int $tenantId, array $row, array $items): array
    {
        $quoted = json_decode((string) $row['provider_quoted'], true);
        $quoted = is_array($quoted) ? array_map('intval', $quoted) : [];
        $inputs = RunningCostPlan::stored($row['cost_inputs']);
        $expected = array_column($inputs['sizes'], 'amount', 'unit');
        $lineOf = [];
        $out = [];
        foreach ($items as $item) {
            foreach ($item['version']['costs'] as $cost) {
                $entryId = $lineOf[$cost['price_entry_id']] ?? $cost['price_entry_id'];
                if (!isset($out[$entryId])) {
                    $entry = $this->priceBook->get($tenantId, $entryId);
                    // Once its size is expected, whichever size an option names is one line: the one that fits.
                    $sizes = isset($expected[$entry['capacity_unit']]) ? $this->priceBook->sizes($tenantId, $entryId) : [$entry];
                    foreach ($sizes as $size) {
                        $lineOf[$size['id']] = $entryId;
                    }
                    $out[$entryId] = [
                        'sizes' => $sizes, 'price_entry_id' => $entryId, 'provider' => $entry['provider'], 'items' => $entry['items'], 'unit' => $entry['unit'],
                        'quantity' => 0, 'quantity_notes' => [], 'price_minor' => $entry['price_minor'], 'currency' => $entry['currency'],
                        'free_quantity' => $entry['free_quantity'], 'free_unit' => $entry['free_unit'], 'intro_months' => $entry['intro_months'],
                        'renewal_price_minor' => $entry['renewal_price_minor'], 'source_url' => $entry['source_url'], 'checked_on' => $entry['checked_on'],
                        'stale' => $entry['stale'] && !$entry['missing_price'], 'missing_price' => $entry['missing_price'],
                        'provider_quoted' => array_intersect(array_column($sizes, 'id'), $quoted) !== [], 'options' => [],
                    ];
                }
                $byUse = in_array($out[$entryId]['unit'], ['per_1000', 'per_unit'], true);
                $out[$entryId]['quantity'] = $byUse ? $out[$entryId]['quantity'] + $cost['quantity'] : max($out[$entryId]['quantity'], $cost['quantity']);
                if ($cost['quantity_note'] !== []) {
                    $out[$entryId]['quantity_notes'][] = $cost['quantity_note'];
                }
                $out[$entryId]['options'][] = $item['version']['names'];
            }
        }

        return RunningCostPlan::plan(array_values($out), $inputs);
    }

    // ── presenting ───────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function view(int $tenantId, array $row): array
    {
        $items = $this->itemRows($tenantId, $row);
        $frozen = self::frozen($row);
        $head = self::head($row);
        if ($frozen) {
            $rules = json_decode((string) $row['rules'], true) ?: [];
            $costs = RunningCostPlan::frozen(array_values(json_decode((string) $row['running_costs'], true) ?: []));
            $uses = $this->creditUses($tenantId, (int) $row['id']);
            $contracts = [];
            $totals = [];
            foreach ($this->phaseRows($tenantId, (int) $row['id']) as $phase) {
                $sums = array_map('intval', json_decode((string) $phase['totals'], true) ?: []);
                foreach ($sums as $name => $sum) {
                    $totals[$name] = ($totals[$name] ?? 0) + $sum;
                }
                $contracts[] = [
                    'key' => (int) $phase['id'], 'phase_id' => (int) $phase['id'], 'group_id' => InventoryDb::int($phase['group_id']), 'names' => ProposalText::decode($phase['names']),
                    'totals' => $sums, 'quote_id' => (int) $phase['quote_id'], 'quote_number' => is_string($phase['quote_number']) ? $phase['quote_number'] : null,
                    'status' => $phase['quote_status'] === 'converted' ? 'accepted' : (string) $phase['quote_status'],
                    'decided_by_name' => (string) $phase['decided_by_name'], 'decided_at' => is_string($phase['decided_at']) ? $phase['decided_at'] : null,
                    'decided_online' => DbBool::of($phase['decided_online']), 'decline_reason' => (string) $phase['decline_reason'],
                    'annex_document_id' => InventoryDb::int($phase['annex_document_id']), 'delivered_at' => is_string($phase['delivered_at']) ? $phase['delivered_at'] : null,
                ];
            }
            foreach ($items as $i => $item) {
                $items[$i]['contract'] = (int) $item['phase_quote_id'];
                $items[$i]['credit'] = $uses[$item['id']] ?? null;
            }
            $outdated = ['rate' => false, 'versions' => 0];
            $problems = [];
            $taxBp = (int) $row['tax_bp'];
            $taxes = ['over' => false, 'rates' => []];
        } else {
            [$of, $contracts] = self::contracts($items);
            $worked = $this->worked($tenantId, $row, $items, $of);
            $rules = $worked['rules'];
            $taxBp = $worked['tax_bp'];
            $totals = $worked['totals'];
            foreach ($items as $i => $item) {
                $p = $worked['items'][$item['id']];
                $source = $p['credit_source_item_id'] === null ? null : $worked['sources'][$p['credit_source_item_id']];
                unset($p['credit_source_item_id']);
                $items[$i] = $p + $item;
                $items[$i]['contract'] = $of[$item['id']];
                $items[$i]['credit'] = $source === null ? null : ['source_item_id' => $source['item_id'], 'proposal_id' => $source['proposal_id'], 'number' => $source['number']];
            }
            $contracts = array_map(static fn (array $c): array => $c + [
                'phase_id' => null, 'totals' => $worked['contracts'][$c['key']], 'quote_id' => null, 'quote_number' => null, 'status' => 'draft',
                'decided_by_name' => '', 'decided_at' => null, 'decided_online' => false, 'decline_reason' => '', 'annex_document_id' => null, 'delivered_at' => null,
            ], $contracts);
            $costs = $this->runningCosts($tenantId, $row, $items);
            $rate = $this->rates->current($tenantId, (int) $row['catalog_id']);
            $outdated = [
                'rate' => ($rate['id'] ?? null) !== InventoryDb::int($row['rate_id']),
                'versions' => count(array_filter($items, static fn (array $i): bool => $i['newer_version'])),
            ];
            $taxes = $this->taxChoices === null ? ['over' => false, 'rates' => []] : ($this->taxChoices)($tenantId, (string) $row['tax_category'], $this->today()->format('Y-m-d'));
            $problems = $row['status'] === 'draft' ? $this->problems($row, $items, $costs, $taxes['over']) : [];
        }

        return $head + [
            'catalog_name' => (string) $row['catalog_name'], 'catalog_names' => ProposalText::decode($row['catalog_names']),
            'deal_title' => DealViewer::everyone()->dealTitle($this->db, $tenantId, InventoryDb::int($row['deal_id'])), 'contact_email' => (string) ($row['contact_email'] ?? ''),
            'template_id' => InventoryDb::int($row['template_id']), 'cloned_from_id' => InventoryDb::int($row['cloned_from_id']),
            'rate_id' => InventoryDb::int($row['rate_id']), 'rate_minor' => InventoryDb::int($row['rate_minor']), 'rules' => $rules,
            'tax_category' => (string) $row['tax_category'], 'tax_bp' => $taxBp, 'tax_over' => $taxes['over'], 'tax_rates' => $taxes['rates'], 'terms' => ProposalText::decode($row['terms']),
            'payment_terms' => ProposalText::decode($row['payment_terms']), 'notes' => (string) $row['notes'],
            'items' => array_map(static fn (array $i): array => array_diff_key($i, ['phase_quote_id' => 1, 'is_phase' => 1]), $items),
            'contracts' => $contracts, 'totals' => $totals, 'running_costs' => $costs, 'cost_inputs' => RunningCostPlan::stored($row['cost_inputs']),
            'cost_plan' => RunningCostPlan::totals($costs), 'deposit_bp' => (int) $row['deposit_bp'], 'change_of' => $this->changeOf($tenantId, $row), 'setup' => is_string($row['setup']) ? json_decode($row['setup'], true) : null, 'outdated' => $outdated, 'problems' => $problems,
            'ready_to_send' => $row['status'] === 'waiting_approval' && array_unique(array_column($contracts, 'status')) === ['ready'],
            'sent_back' => $row['status'] === 'waiting_approval' && array_intersect(array_column($contracts, 'status'), ['draft', 'cancelled']) !== [],
        ];
    }

    /**
     * What stops a draft from going out, most useful first.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $costs
     * @return list<array{code: string, message: string}>
     */
    private function problems(array $row, array $items, array $costs, bool $taxOver): array
    {
        $problems = [];
        $add = static function (string $code, string $message) use (&$problems): void {
            $problems[] = ['code' => $code, 'message' => $message];
        };
        if ($items === []) {
            $add('no_items', 'Pick at least one option');
        }
        if ($row['rate_minor'] === null && array_filter($items, static fn (array $i): bool => $i['version']['pricing'] === 'hours') !== []) {
            $add('no_rate', 'Set the hourly rate for this catalog first, then use it here');
        }
        if ($taxOver) {
            $add('tax_over', self::TAX_OVER);
        }
        if (!DbBool::of($row['is_customer'])) {
            $add('not_a_customer', $row['contact_name'] . ' is not marked as a customer; mark them as one on their contact page first');
        }
        if (substr((string) $row['valid_until'], 0, 10) < $this->today()->format('Y-m-d')) {
            $add('valid_until', 'The valid-until date has passed; choose a later one');
        }
        foreach ($costs as $cost) {
            if ($cost['missing_price'] && !$cost['provider_quoted']) {
                $add('price_missing', $cost['provider'] . ': fill in its price in the price book, or mark it as quoted by the provider');
            }
            if ($cost['too_small'] && !$cost['provider_quoted']) {
                $add('no_size', $cost['provider'] . ': no size in the price book is large enough; add a larger one, or mark it as quoted by the provider');
            }
        }
        $languages = $row['language'] === 'both' ? ['en', 'ar'] : [(string) $row['language']];
        foreach (['terms' => 'terms', 'payment_terms' => 'payment terms'] as $field => $label) {
            $text = ProposalText::decode($row[$field]);
            foreach ($languages as $lang) {
                if ($text !== [] && trim($text[$lang] ?? '') === '') {
                    $add('terms_language', 'Write the ' . $label . ' in ' . ($lang === 'ar' ? 'Arabic' : 'English') . ' too, the customer\'s language');
                }
            }
        }

        return $problems;
    }

    /** @return array<int, array{source_item_id: int, proposal_id: int, number: string}> by the item that got the credit */
    private function creditUses(int $tenantId, int $id): array
    {
        $out = [];
        foreach ($this->db->all(
            'SELECT u.item_id, u.source_item_id, p.id AS proposal_id, p.number FROM prop_credit_uses u
               JOIN prop_proposal_items i ON i.tenant_id = u.tenant_id AND i.id = u.item_id
               JOIN prop_proposal_items s ON s.tenant_id = u.tenant_id AND s.id = u.source_item_id
               JOIN prop_proposals p ON p.tenant_id = s.tenant_id AND p.id = s.proposal_id
              WHERE u.tenant_id = :tenant_id AND i.proposal_id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) as $r) {
            $out[(int) $r['item_id']] = ['source_item_id' => (int) $r['source_item_id'], 'proposal_id' => (int) $r['proposal_id'], 'number' => (string) $r['number']];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function head(array $r): array
    {
        $at = static fn (string $column): ?string => is_string($r[$column]) && $r[$column] !== '' ? $r[$column] : null;

        return [
            'id' => (int) $r['id'],
            'number' => $at('number'),
            'title' => (string) $r['title'],
            'status' => (string) $r['status'],
            'catalog_id' => (int) $r['catalog_id'],
            'contact_id' => (int) $r['contact_id'],
            'contact_name' => (string) $r['contact_name'],
            'company_id' => InventoryDb::int($r['company_id']),
            'company_name' => is_string($r['company_name']) ? $r['company_name'] : null,
            'deal_id' => InventoryDb::int($r['deal_id']),
            'currency' => (string) $r['currency'],
            'total_minor' => (int) $r['total_minor'],
            'language' => (string) $r['language'],
            'ask_signature' => DbBool::of($r['ask_signature']),
            'document_id' => InventoryDb::int($r['document_id']),
            'valid_until' => substr((string) $r['valid_until'], 0, 10),
            'created_by_profile_id' => InventoryDb::int($r['created_by_profile_id']),
            'created_by_name' => is_string($r['created_by_name']) ? $r['created_by_name'] : null,
            'agent_id' => InventoryDb::int($r['agent_id']),
            'on_behalf_of_profile_id' => InventoryDb::int($r['on_behalf_of_profile_id']),
            'submitted_at' => $at('submitted_at'),
            'sent_at' => $at('sent_at'),
            'cancelled_at' => $at('cancelled_at'),
            'created_at' => (string) $r['created_at'],
            'updated_at' => (string) $r['updated_at'],
        ];
    }

    // ── rows and checks ──────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function row(int $tenantId, int $id): array
    {
        return $this->db->one(
            'SELECT p.*, c.name AS contact_name, c.email AS contact_email, c.is_customer, co.name AS company_name, u.display_name AS created_by_name,
                    k.name AS catalog_name, k.names AS catalog_names
               FROM prop_proposals p
               JOIN contacts c ON c.tenant_id = p.tenant_id AND c.id = p.contact_id
               JOIN prop_catalogs k ON k.tenant_id = p.tenant_id AND k.id = p.catalog_id
               LEFT JOIN contacts co ON co.tenant_id = p.tenant_id AND co.id = p.company_id
               LEFT JOIN profiles u ON u.id = p.created_by_profile_id
              WHERE p.tenant_id = :tenant_id AND p.id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw ProposalsRejectedException::notFound('Proposal');
    }

    /**
     * The proposal, which must still be a draft.
     *
     * @return array<string, mixed>
     */
    private function draft(int $tenantId, int $id, bool $lock = false): array
    {
        if ($lock && $this->db->isPostgres()) {
            $this->db->one('SELECT id FROM prop_proposals WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE', [':tenant_id' => $tenantId, ':id' => $id]);
        }
        $row = $this->row($tenantId, $id);
        if ($row['status'] !== 'draft') {
            throw ProposalsRejectedException::conflict(
                $row['status'] === 'waiting_approval'
                    ? 'This proposal is waiting for approval. Go back to the draft to change it.'
                    : 'This proposal has gone out and never changes. Start a new one from it instead.',
                'not_draft'
            );
        }

        return $row;
    }

    /** @return list<array<string, mixed>> the proposal's phases with their quotes */
    private function phaseRows(int $tenantId, int $id): array
    {
        return $this->db->all(
            'SELECT f.*, q.status AS quote_status, q.number AS quote_number, q.valid_until, q.total_minor, q.decided_by_name, q.decided_by_profile_id,
                    q.decided_online, q.decided_at, q.decline_reason
               FROM prop_phase_quotes f JOIN sales_quotes q ON q.tenant_id = f.tenant_id AND q.id = f.quote_id
              WHERE f.tenant_id = :tenant_id AND f.proposal_id = :id ORDER BY f.position, f.id',
            [':tenant_id' => $tenantId, ':id' => $id]
        );
    }

    /** @param array<string, int|string|null> $set columns of prop_proposals, named here in code */
    private function change(int $tenantId, int $id, array $set): void
    {
        $sql = [];
        $params = [':tenant_id' => $tenantId, ':id' => $id, ':changed_at' => $this->stamp()];
        foreach ($set as $column => $value) {
            $sql[] = $column . ' = :set_' . $column;
            $params[':set_' . $column] = $value;
        }
        $this->db->run('UPDATE prop_proposals SET ' . implode(', ', $sql) . ', updated_at = :changed_at WHERE tenant_id = :tenant_id AND id = :id', $params);
    }

    /**
     * Who the proposal is for, from a contact, a deal, or both (which must
     * then be the same customer).
     *
     * @param array<string, mixed> $data
     * @return array{contact_id: int, company_id: ?int, deal_id: ?int, deal_title: ?string}
     */
    public function customer(int $tenantId, array $data, ?DealViewer $viewer): array
    {
        $deal = null;
        if (($data['deal_id'] ?? null) !== null) {
            try {
                $deal = is_int($data['deal_id']) ? $this->deals->get($tenantId, $viewer ?? DealViewer::everyone(), $data['deal_id']) : null;
            } catch (CrmRejectedException) {
                $deal = null;
            }
            if ($deal === null) {
                throw ProposalsRejectedException::field('deal_id', 'Choose a deal of this workspace', code: 'choose_deal');
            }
        }
        $contactId = $data['contact_id'] ?? $deal['contact_id'] ?? $deal['company_id'] ?? null;
        $contact = is_int($contactId) ? $this->db->one(
            'SELECT id, kind, company_id, archived_at FROM contacts WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $contactId]
        ) : null;
        if ($contact === null || $contact['archived_at'] !== null) {
            throw ProposalsRejectedException::field('contact_id', 'Choose who the proposal is for', code: 'choose_contact');
        }
        $companyId = $contact['kind'] === 'company' ? (int) $contact['id'] : InventoryDb::int($contact['company_id']);
        $theirs = array_filter([$deal['contact_id'] ?? null, $deal['company_id'] ?? null], static fn (mixed $v): bool => $v !== null);
        if ($theirs !== [] && array_intersect([(int) $contact['id'], $companyId], $theirs) === []) {
            throw ProposalsRejectedException::field('contact_id', 'The deal is with another customer', code: 'other_customer');
        }

        return ['contact_id' => (int) $contact['id'], 'company_id' => $companyId, 'deal_id' => $deal['id'] ?? null, 'deal_title' => $deal['title'] ?? null];
    }

    private static function title(mixed $title): string
    {
        if (!is_string($title) || trim($title) === '' || mb_strlen(trim($title)) > 200) {
            throw ProposalsRejectedException::field('title', 'Give the proposal a title, up to 200 characters', code: 'proposal_title');
        }

        return trim($title);
    }

    public static function language(mixed $language): string
    {
        if (!in_array($language, self::LANGUAGES, true)) {
            throw ProposalsRejectedException::field('language', 'language is en, ar or both');
        }

        return $language;
    }

    private static function date(mixed $date, \DateTimeImmutable $today): string
    {
        $parsed = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw ProposalsRejectedException::field('valid_until', 'valid_until is a date such as 2026-12-21', code: 'choose_day');
        }
        if ($date < $today->format('Y-m-d') || $date > $today->modify('+1 year')->format('Y-m-d')) {
            throw ProposalsRejectedException::field('valid_until', 'Choose a day from today to a year from now', code: 'valid_range');
        }

        return $date;
    }

    private static function reason(mixed $reason, string $field): string
    {
        if (!is_string($reason) || mb_strlen(trim($reason)) > 300) {
            throw ProposalsRejectedException::field($field, 'The reason is at most 300 characters', code: 'text_long', more: ['max' => 300]);
        }

        return trim($reason);
    }

    /** @param array<string, string> $text */
    private static function in(array $text, string $lang): string
    {
        return $text[$lang] ?? $text['en'] ?? (string) reset($text);
    }

    /** The share paid when a phase is accepted, in basis points; the rest is paid on its delivery. */
    private static function deposit(mixed $value): int
    {
        if (!is_int($value) || $value < 0 || $value > 10000) {
            throw ProposalsRejectedException::field('deposit_bp', 'What is paid on accepting is 0 to 100%', code: 'percentage');
        }

        return $value;
    }

    /**
     * The accepted proposal this one changes.
     *
     * @param array<string, mixed> $row
     * @return array{id: int, number: string, title: string}|null
     */
    private function changeOf(int $tenantId, array $row): ?array
    {
        $of = $row['change_of_id'] === null ? null : $this->db->one(
            'SELECT id, number, title FROM prop_proposals WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => (int) $row['change_of_id']]
        );

        return $of === null ? null : ['id' => (int) $of['id'], 'number' => (string) $of['number'], 'title' => (string) $of['title']];
    }

    /** A yes or no, as a database boolean. */
    private static function yes(mixed $value, string $field): string
    {
        if (!is_bool($value)) {
            throw ProposalsRejectedException::field($field, $field . ' is true or false');
        }

        return $value ? 'true' : 'false';
    }

    private function today(): \DateTimeImmutable
    {
        return ($this->now)()->setTime(0, 0);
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
}
