<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Core\Contacts\ContactEvents;
use Whity\Core\Contacts\PhoneNumber;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Http\Validation\Field;
use Whity\Http\Validation\FieldValidator;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;

/**
 * Leads (WHIT-1457, design section 42 §5, register CR.3-CR.5; owner, 1 Dec
 * 2026, Q1: a separate Leads list).
 *
 * A lead is interest that is not checked yet: someone who sent a form, wrote
 * in a chat, was on a list or called. It is not a contact until it is
 * converted, so the address book stays clean.
 *
 * - CAPTURE by hand, by a plugin (`Leads::capture()`, idempotent by
 *   `external_ref`) or by an agent's accepted proposal. Each lead is checked
 *   against contacts and open leads by email and mobile; a match is shown on
 *   the lead (`duplicates`), never merged on its own.
 * - WORK: New, Contacted (by hand, or by logging a call or email on it), and
 *   finally Converted or Not a fit (with a short reason).
 * - CONVERT in one transaction: the person (a chosen contact, a match, or a
 *   new one), the company when there is a company name (matched by name or
 *   new; the person works there), and a deal unless asked not to. The lead
 *   keeps links to what it made, and its activities move with it to the
 *   deal and the person, so the deal's timeline starts with its history.
 *
 * WHO SEES WHAT: as deals (CR.16): with own-deals-only on, a person without
 * `deals:manage` sees the leads they own.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Leads
{
    public const STATUSES = ['new', 'contacted', 'converted', 'disqualified'];

    private const COLUMNS = 'l.*, po.display_name AS owner_name';

    /**
     * @param \Closure(int): string $defaultCurrency
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Deals $deals,
        private readonly \Closure $defaultCurrency,
        private readonly ?HookManager $hooks = null,
    ) {
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $filter `status`, `owner_profile_id`, `source`, `q`
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, DealViewer $viewer, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        [$visible, $params] = self::visible($viewer);
        $where = ['l.archived_at IS NULL'];
        $params[':tenant_id'] = $tenantId;
        if (($filter['status'] ?? null) !== null) {
            if (!in_array($filter['status'], self::STATUSES, true)) {
                throw CrmRejectedException::field('status', 'status is new, contacted, converted or disqualified');
            }
            $where[] = 'l.status = :status';
            $params[':status'] = $filter['status'];
        } else {
            // Open leads unless asked: converted and not-a-fit ones are history.
            $where[] = "l.status IN ('new', 'contacted')";
        }
        if (is_int($filter['owner_profile_id'] ?? null)) {
            $where[] = 'l.owner_profile_id = :owner';
            $params[':owner'] = $filter['owner_profile_id'];
        }
        if (is_string($filter['source'] ?? null) && $filter['source'] !== '') {
            $where[] = 'l.source = :source';
            $params[':source'] = $filter['source'];
        }
        if (is_string($filter['q'] ?? null) && trim($filter['q']) !== '') {
            $q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($filter['q']))) . '%';
            $where[] = "(LOWER(l.name) LIKE :q ESCAPE '\\' OR LOWER(l.company_name) LIKE :q2 ESCAPE '\\' OR LOWER(l.email) LIKE :q3 ESCAPE '\\' OR l.mobile LIKE :q4 ESCAPE '\\')";
            $params += [':q' => $q, ':q2' => $q, ':q3' => $q, ':q4' => $q];
        }
        $sql = ' FROM crm_leads l LEFT JOIN profiles po ON po.id = l.owner_profile_id WHERE l.tenant_id = :tenant_id AND ' . implode(' AND ', $where) . $visible;
        $total = (int) ($this->db->one('SELECT COUNT(*) AS n' . $sql, $params)['n'] ?? 0);
        $rows = $this->db->all(
            'SELECT ' . self::COLUMNS . $sql . ' ORDER BY l.created_at DESC, l.id DESC LIMIT :limit OFFSET :offset',
            $params + [':limit' => max(1, min(500, $limit)), ':offset' => max(0, $offset)]
        );

        return ['data' => array_map(static fn (array $r): array => self::present($r), $rows), 'total' => $total];
    }

    /** @return array<string, mixed> the lead, with its possible duplicates */
    public function get(int $tenantId, DealViewer $viewer, int $id): array
    {
        $lead = self::present($this->row($tenantId, $viewer, $id));
        $lead['duplicates'] = $lead['status'] === 'converted' ? [] : $this->duplicates($tenantId, $lead['email'], $lead['mobile'], $id);

        return $lead;
    }

    /**
     * Contacts and open leads with this email or mobile.
     *
     * @return list<array{type: string, id: int, name: string, match: string}>
     */
    public function duplicates(int $tenantId, string $email, string $mobile, ?int $exceptLeadId = null): array
    {
        $out = [];
        foreach (['email' => $email, 'mobile' => $mobile] as $key => $value) {
            if ($value === '') {
                continue;
            }
            foreach ($this->db->all(
                "SELECT id, name FROM contacts WHERE tenant_id = :tenant_id AND {$key} = :value AND archived_at IS NULL LIMIT 5",
                [':tenant_id' => $tenantId, ':value' => $value]
            ) as $c) {
                $out['contact:' . $c['id']] ??= ['type' => 'contact', 'id' => (int) $c['id'], 'name' => (string) $c['name'], 'match' => $key];
            }
            foreach ($this->db->all(
                "SELECT id, name FROM crm_leads WHERE tenant_id = :tenant_id AND {$key} = :value AND status IN ('new', 'contacted') AND archived_at IS NULL AND id <> :except LIMIT 5",
                [':tenant_id' => $tenantId, ':value' => $value, ':except' => $exceptLeadId ?? 0]
            ) as $l) {
                $out['lead:' . $l['id']] ??= ['type' => 'lead', 'id' => (int) $l['id'], 'name' => (string) $l['name'], 'match' => $key];
            }
        }

        return array_values($out);
    }

    // ── writing ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $data `name`, `company_name`, `email`, `mobile`, `phone`, `interest`, `estimated_value_minor`, `currency`, `owner_profile_id`
     * @param array<string, mixed> $meta `source`, `source_ref`, `external_ref`, `agent_id`, `on_behalf_of`, `owner_plugin`
     * @return array{lead: array<string, mixed>, repeated: bool}
     */
    public function capture(int $tenantId, DealViewer $viewer, ?int $actor, array $data, array $meta = []): array
    {
        $ref = $meta['external_ref'] ?? null;
        if ($ref !== null && (!is_string($ref) || $ref === '' || strlen($ref) > 128)) {
            throw CrmRejectedException::field('external_ref', 'external_ref is text of up to 128 characters');
        }
        if (is_string($ref)) {
            $done = $this->db->one('SELECT id FROM crm_leads WHERE tenant_id = :tenant_id AND external_ref = :ref', [':tenant_id' => $tenantId, ':ref' => $ref]);
            if ($done !== null) {
                return ['lead' => $this->get($tenantId, DealViewer::everyone(), (int) $done['id']), 'repeated' => true];
            }
        }
        $source = $meta['source'] ?? 'manual';
        if (!is_string($source) || preg_match('/^[a-z0-9][a-z0-9_.-]{0,59}$/', $source) !== 1) {
            throw CrmRejectedException::field('source', 'source is a short key such as manual, form or a plugin\'s name');
        }
        $sourceRef = $meta['source_ref'] ?? null;
        if ($sourceRef !== null && (!is_string($sourceRef) || strlen($sourceRef) > 128)) {
            throw CrmRejectedException::field('source_ref', 'source_ref is text of up to 128 characters');
        }
        $fields = $this->fields($tenantId, $data, true);
        $owner = array_key_exists('owner_profile_id', $data) && $data['owner_profile_id'] !== null
            ? $this->member($tenantId, $data['owner_profile_id'])
            : ($actor ?? InventoryDb::int($meta['on_behalf_of'] ?? null));

        $id = $this->db->insert(
            'INSERT INTO crm_leads (tenant_id, name, company_name, email, mobile, phone, interest, estimated_value_minor, currency, source, source_ref,
                    owner_profile_id, created_by_profile_id, agent_id, on_behalf_of_profile_id, external_ref, owner_plugin)
             VALUES (:tenant_id, :name, :company, :email, :mobile, :phone, :interest, :value, :currency, :source, :source_ref,
                    :owner, :actor, :agent_id, :on_behalf_of, :ref, :owner_plugin)',
            [
                ':tenant_id' => $tenantId, ':name' => $fields['name'], ':company' => $fields['company_name'], ':email' => $fields['email'],
                ':mobile' => $fields['mobile'], ':phone' => $fields['phone'], ':interest' => $fields['interest'],
                ':value' => $fields['estimated_value_minor'], ':currency' => $fields['currency'] ?? ($this->defaultCurrency)($tenantId),
                ':source' => $source, ':source_ref' => $sourceRef, ':owner' => $owner, ':actor' => $actor,
                ':agent_id' => InventoryDb::int($meta['agent_id'] ?? null), ':on_behalf_of' => InventoryDb::int($meta['on_behalf_of'] ?? null),
                ':ref' => $ref, ':owner_plugin' => is_string($meta['owner_plugin'] ?? null) ? $meta['owner_plugin'] : null,
            ]
        );
        $this->event(Events::CRM_LEAD_CREATED, $tenantId, $id, $actor);

        return ['lead' => $this->get($tenantId, DealViewer::everyone(), $id), 'repeated' => false];
    }

    /**
     * Changes an open lead's details, owner or status (new or contacted).
     *
     * @param array<string, mixed> $changes the capture fields, `owner_profile_id`, `status` (`new`, `contacted`)
     * @return array<string, mixed>
     */
    public function update(int $tenantId, DealViewer $viewer, int $id, array $changes, ?int $actor): array
    {
        $row = $this->row($tenantId, $viewer, $id);
        if (!in_array($row['status'], ['new', 'contacted'], true)) {
            throw new CrmRejectedException('This lead is ' . ($row['status'] === 'converted' ? 'converted' : 'marked not a fit') . '; it no longer changes.', 409, ['code' => 'closed', 'kind' => 'lead']);
        }
        $fields = $this->fields($tenantId, $changes + [
            'name' => $row['name'], 'company_name' => $row['company_name'], 'email' => $row['email'], 'mobile' => $row['mobile'],
            'phone' => $row['phone'], 'interest' => $row['interest'], 'estimated_value_minor' => (int) $row['estimated_value_minor'], 'currency' => $row['currency'],
        ], false);
        $status = $row['status'];
        if (array_key_exists('status', $changes)) {
            if (!in_array($changes['status'], ['new', 'contacted'], true)) {
                throw CrmRejectedException::field('status', 'status is new or contacted here; convert it, or mark it not a fit');
            }
            $status = $changes['status'];
        }
        $owner = InventoryDb::int($row['owner_profile_id']);
        if (array_key_exists('owner_profile_id', $changes)) {
            $new = $changes['owner_profile_id'] === null ? null : $this->member($tenantId, $changes['owner_profile_id']);
            if ($new !== $owner && !$viewer->canManage && ($owner === null || $owner !== $viewer->profileId)) {
                throw CrmRejectedException::field('owner_profile_id', 'Only the lead\'s owner or a manager can hand it to someone else', 403, code: 'not_the_owner');
            }
            $owner = $new;
        }
        $this->db->run(
            'UPDATE crm_leads SET name = :name, company_name = :company, email = :email, mobile = :mobile, phone = :phone, interest = :interest,
                    estimated_value_minor = :value, currency = :currency, status = :status, owner_profile_id = :owner, updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id',
            [
                ':name' => $fields['name'], ':company' => $fields['company_name'], ':email' => $fields['email'], ':mobile' => $fields['mobile'],
                ':phone' => $fields['phone'], ':interest' => $fields['interest'], ':value' => $fields['estimated_value_minor'],
                ':currency' => $fields['currency'] ?? (string) $row['currency'], ':status' => $status, ':owner' => $owner,
                ':tenant_id' => $tenantId, ':id' => $id,
            ]
        );

        // Handed to someone else, it may now be out of the viewer's sight: they still get the answer.
        return $this->get($tenantId, DealViewer::everyone(), $id);
    }

    /** A call or email logged on a new lead marks it contacted. */
    public function touched(int $tenantId, int $leadId): void
    {
        $this->db->run(
            "UPDATE crm_leads SET status = 'contacted', updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id AND status = 'new'",
            [':tenant_id' => $tenantId, ':id' => $leadId]
        );
    }

    /** @return array<string, mixed> */
    public function disqualify(int $tenantId, DealViewer $viewer, int $id, string $reason, ?int $actor): array
    {
        $row = $this->row($tenantId, $viewer, $id);
        if (!in_array($row['status'], ['new', 'contacted'], true)) {
            throw new CrmRejectedException('This lead is already closed', 409, ['code' => 'closed', 'kind' => 'lead']);
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw CrmRejectedException::field('reason', 'Say in a few words why it is not a fit', code: 'why_not_fit');
        }
        $updated = $this->db->run(
            "UPDATE crm_leads SET status = 'disqualified', disqualify_reason = :reason, updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id AND status IN ('new', 'contacted')",
            [':reason' => $reason, ':tenant_id' => $tenantId, ':id' => $id]
        );
        if ($updated->rowCount() !== 1) {
            throw new CrmRejectedException('This lead is already closed', 409, ['code' => 'closed', 'kind' => 'lead']);
        }
        $this->event(Events::CRM_LEAD_DISQUALIFIED, $tenantId, $id, $actor, ['reason' => $reason]);

        return $this->get($tenantId, $viewer, $id);
    }

    /**
     * Converts a lead in one transaction (CR.5).
     *
     * @param array<string, mixed> $choices `contact_id` (use this person; else a match by email or mobile; else a new one), `company_id` (use this company; else one by the lead's company name; else a new one, when there is a name), `create_deal` (true by default), `deal` (`title`, `pipeline_id`, `stage_id`, `value_minor`, `currency`, `expected_close_on`, `owner_profile_id`)
     * @return array{lead: array<string, mixed>, contact_id: int, company_id: ?int, deal_id: ?int}
     */
    public function convert(int $tenantId, DealViewer $viewer, int $id, array $choices, ?int $actor): array
    {
        $lead = $this->row($tenantId, $viewer, $id);
        if (!in_array($lead['status'], ['new', 'contacted'], true)) {
            throw new CrmRejectedException('This lead is already closed', 409, ['code' => 'closed', 'kind' => 'lead']);
        }
        try {
            $this->hooks?->dispatch(Events::CRM_LEAD_CONVERTING, [
                'tenant_id' => $tenantId, 'lead_id' => $id, 'source' => (string) $lead['source'],
                'owner_profile_id' => InventoryDb::int($lead['owner_profile_id']), 'acting_profile_id' => $actor,
            ]);
        } catch (HookVetoException $e) {
            throw new CrmRejectedException($e->reason(), 409, ['code' => 'vetoed']);
        }
        $createDeal = ($choices['create_deal'] ?? true) !== false;
        $dealData = is_array($choices['deal'] ?? null) ? $choices['deal'] : [];

        // The contacts this adds or changes, told once it is saved.
        $added = $changed = [];
        $result = $this->db->transaction(function () use ($tenantId, $viewer, $id, $choices, $createDeal, $dealData, $actor, &$added, &$changed): array {
            // One at a time: whoever comes second finds the lead closed.
            if ($this->db->isPostgres()) {
                $this->db->one('SELECT id FROM crm_leads WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE', [':tenant_id' => $tenantId, ':id' => $id]);
            }
            $lead = $this->row($tenantId, $viewer, $id);
            if (!in_array($lead['status'], ['new', 'contacted'], true)) {
                throw new CrmRejectedException('This lead is already closed', 409, ['code' => 'closed', 'kind' => 'lead']);
            }
            $companyId = $this->companyFor($tenantId, $lead, $choices['company_id'] ?? null, $actor, $added);
            $contactId = $this->personFor($tenantId, $lead, $choices['contact_id'] ?? null, $companyId, $actor, $added, $changed);
            $dealId = null;
            if ($createDeal) {
                $deal = $this->deals->create($tenantId, $viewer, $actor, [
                    'title' => is_string($dealData['title'] ?? null) && trim($dealData['title']) !== '' ? $dealData['title']
                        : ((string) $lead['interest'] !== '' ? mb_substr((string) $lead['interest'], 0, 200) : (string) $lead['name']),
                    'value_minor' => array_key_exists('value_minor', $dealData) ? $dealData['value_minor'] : (int) $lead['estimated_value_minor'],
                    'currency' => $dealData['currency'] ?? (string) $lead['currency'],
                    'contact_id' => $contactId,
                    'company_id' => $companyId,
                    'owner_profile_id' => $dealData['owner_profile_id'] ?? InventoryDb::int($lead['owner_profile_id']),
                ] + array_intersect_key($dealData, array_flip(['pipeline_id', 'stage_id', 'expected_close_on'])), ['source' => 'lead']);
                $dealId = (int) $deal['deal']['id'];
                $this->db->run('UPDATE crm_deals SET lead_id = :lead_id WHERE tenant_id = :tenant_id AND id = :id', [':lead_id' => $id, ':tenant_id' => $tenantId, ':id' => $dealId]);
            }
            // The lead's activities move with it: the deal's timeline starts with its history.
            $this->db->run(
                'UPDATE crm_activities SET contact_id = :contact_id, deal_id = COALESCE(deal_id, :deal_id), updated_at = CURRENT_TIMESTAMP
                  WHERE tenant_id = :tenant_id AND lead_id = :lead_id',
                [':contact_id' => $contactId, ':deal_id' => $dealId, ':tenant_id' => $tenantId, ':lead_id' => $id]
            );
            $this->db->run(
                "UPDATE crm_leads SET status = 'converted', contact_id = :contact_id, deal_id = :deal_id, converted_at = CURRENT_TIMESTAMP,
                        converted_by_profile_id = :actor, updated_at = CURRENT_TIMESTAMP
                  WHERE tenant_id = :tenant_id AND id = :id",
                [':contact_id' => $contactId, ':deal_id' => $dealId, ':actor' => $actor, ':tenant_id' => $tenantId, ':id' => $id]
            );

            return ['contact_id' => $contactId, 'company_id' => $companyId, 'deal_id' => $dealId];
        });
        if ($this->hooks !== null) {
            $contacts = new ContactEvents($this->hooks);
            foreach ($added as $contact) {
                $contacts->created($tenantId, $contact, $actor);
            }
            foreach ($changed as $contact) {
                $contacts->updated($tenantId, $contact, $actor);
            }
        }
        $this->event(Events::CRM_LEAD_CONVERTED, $tenantId, $id, $actor, $result);

        return ['lead' => $this->get($tenantId, DealViewer::everyone(), $id)] + $result;
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $lead
     * @param list<int> $added
     */
    private function companyFor(int $tenantId, array $lead, mixed $chosen, ?int $actor, array &$added): ?int
    {
        if ($chosen !== null) {
            $row = is_int($chosen) ? $this->db->one(
                "SELECT id FROM contacts WHERE tenant_id = :tenant_id AND id = :id AND kind = 'company' AND archived_at IS NULL",
                [':tenant_id' => $tenantId, ':id' => $chosen]
            ) : null;

            return $row === null ? throw CrmRejectedException::field('company_id', 'Choose a company of this workspace', code: 'choose_company') : (int) $row['id'];
        }
        $name = trim((string) $lead['company_name']);
        if ($name === '') {
            return null;
        }
        $found = $this->db->one(
            "SELECT id FROM contacts WHERE tenant_id = :tenant_id AND kind = 'company' AND LOWER(name) = :name AND archived_at IS NULL ORDER BY id LIMIT 1",
            [':tenant_id' => $tenantId, ':name' => mb_strtolower($name)]
        );
        if ($found !== null) {
            return (int) $found['id'];
        }

        return $added[] = $this->db->insert(
            "INSERT INTO contacts (tenant_id, name, kind, is_customer, is_supplier, created_by_profile_id, created_at, updated_at)
             VALUES (:tenant_id, :name, 'company', :customer, :supplier, :actor, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
            [':tenant_id' => $tenantId, ':name' => $name, ':customer' => true, ':supplier' => false, ':actor' => $actor]
        );
    }

    /**
     * @param array<string, mixed> $lead
     * @param list<int> $added
     * @param list<int> $changed
     */
    private function personFor(int $tenantId, array $lead, mixed $chosen, ?int $companyId, ?int $actor, array &$added, array &$changed): int
    {
        if ($chosen !== null) {
            $row = is_int($chosen) ? $this->db->one(
                'SELECT id, company_id FROM contacts WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL',
                [':tenant_id' => $tenantId, ':id' => $chosen]
            ) : null;
            if ($row === null) {
                throw CrmRejectedException::field('contact_id', 'Choose a contact of this workspace', code: 'choose_contact');
            }
            $id = (int) $row['id'];
        } else {
            $match = null;
            foreach (['email', 'mobile'] as $key) {
                if ((string) $lead[$key] !== '') {
                    $match ??= $this->db->one(
                        "SELECT id, company_id FROM contacts WHERE tenant_id = :tenant_id AND {$key} = :value AND kind = 'person' AND archived_at IS NULL ORDER BY id LIMIT 1",
                        [':tenant_id' => $tenantId, ':value' => (string) $lead[$key]]
                    );
                }
            }
            if ($match !== null) {
                $id = (int) $match['id'];
                $row = $match;
            } else {
                $id = $added[] = $this->db->insert(
                    "INSERT INTO contacts (tenant_id, name, kind, email, mobile, phone, company_id, is_customer, is_supplier, created_by_profile_id, created_at, updated_at)
                     VALUES (:tenant_id, :name, 'person', :email, :mobile, :phone, :company_id, :customer, :supplier, :actor, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
                    [
                        ':tenant_id' => $tenantId, ':name' => (string) $lead['name'], ':email' => (string) $lead['email'], ':mobile' => (string) $lead['mobile'],
                        ':phone' => (string) $lead['phone'], ':company_id' => $companyId, ':customer' => true, ':supplier' => false, ':actor' => $actor,
                    ]
                );

                return $id;
            }
        }
        // An existing person with no company yet works where the lead said.
        if ($companyId !== null && $row['company_id'] === null && $id !== $companyId) {
            $this->db->run('UPDATE contacts SET company_id = :company_id, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', [':company_id' => $companyId, ':tenant_id' => $tenantId, ':id' => $id]);
            $changed[] = $id;
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{name: string, company_name: string, email: string, mobile: string, phone: string, interest: string, estimated_value_minor: int, currency: ?string}
     */
    private function fields(int $tenantId, array $data, bool $new): array
    {
        $text = static function (mixed $value, string $field, int $max, bool $required = false): string {
            if ($value === null) {
                $value = '';
            }
            if (!is_string($value) || mb_strlen(trim($value)) > $max) {
                throw CrmRejectedException::field($field, "{$field} is text of up to {$max} characters", code: 'text_long', values: ['max' => $max]);
            }
            if ($required && trim($value) === '') {
                throw CrmRejectedException::field($field, 'Give the lead a name', code: 'lead_name');
            }

            return trim($value);
        };
        $name = $text($data['name'] ?? null, 'name', 200, true);
        $email = $text($data['email'] ?? null, 'email', 320);
        if ($email !== '') {
            $check = FieldValidator::check(['email' => $email], ['email' => Field::email()]);
            if (!$check->ok()) {
                throw CrmRejectedException::field('email', 'That email address doesn\'t look right', code: 'email_wrong');
            }
            $email = $check->value('email');
        }
        $tidy = static function (mixed $value, string $field) use ($text): string {
            $raw = $text($value, $field, 40);
            if ($raw === '') {
                return '';
            }

            return PhoneNumber::tidy($raw)['value'] ?? throw CrmRejectedException::field($field, 'That number doesn\'t look right', code: 'phone_wrong');
        };
        $value = $data['estimated_value_minor'] ?? 0;
        if (!is_int($value) || $value < 0) {
            throw CrmRejectedException::field('estimated_value_minor', 'estimated_value_minor is the amount in the currency\'s smallest unit, 0 or more', code: 'value_wrong');
        }
        $currency = $data['currency'] ?? null;
        if ($currency !== null && (!is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1)) {
            throw CrmRejectedException::field('currency', 'currency is a three-letter code such as USD or JOD', code: 'currency_wrong');
        }
        unset($tenantId, $new);

        return [
            'name' => $name,
            'company_name' => $text($data['company_name'] ?? null, 'company_name', 200),
            'email' => $email,
            'mobile' => $tidy($data['mobile'] ?? null, 'mobile'),
            'phone' => $tidy($data['phone'] ?? null, 'phone'),
            'interest' => $text($data['interest'] ?? null, 'interest', 1000),
            'estimated_value_minor' => $value,
            'currency' => $currency,
        ];
    }

    private function member(int $tenantId, mixed $profileId): int
    {
        if (!is_int($profileId) || $profileId <= 0 || $this->db->one(
            "SELECT 1 AS ok FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active' AND kind <> 'customer' LIMIT 1",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) === null) {
            throw CrmRejectedException::field('owner_profile_id', 'Choose a person in this workspace', code: 'choose_person');
        }

        return $profileId;
    }

    /** @return array<string, mixed> */
    private function row(int $tenantId, DealViewer $viewer, int $id): array
    {
        [$visible, $params] = self::visible($viewer);

        return $this->db->one(
            'SELECT ' . self::COLUMNS . ' FROM crm_leads l LEFT JOIN profiles po ON po.id = l.owner_profile_id
              WHERE l.tenant_id = :tenant_id AND l.id = :id' . $visible,
            $params + [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw CrmRejectedException::notFound('Lead');
    }

    /** @return array{0: string, 1: array<string, int>} */
    private static function visible(DealViewer $viewer): array
    {
        return $viewer->seesAll ? ['', []] : [' AND l.owner_profile_id = :viewer_lead_owner', [':viewer_lead_owner' => $viewer->profileId ?? 0]];
    }

    /** @param array<string, mixed> $extra */
    private function event(string $event, int $tenantId, int $id, ?int $actor, array $extra = []): void
    {
        $row = $this->db->one(
            'SELECT source, status, owner_profile_id, contact_id, deal_id FROM crm_leads WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        );
        if ($row === null) {
            return;
        }
        $payload = $extra + [
            'tenant_id' => $tenantId, 'lead_id' => $id, 'source' => (string) $row['source'], 'status' => (string) $row['status'],
            'owner_profile_id' => InventoryDb::int($row['owner_profile_id']), 'contact_id' => InventoryDb::int($row['contact_id']),
            'deal_id' => InventoryDb::int($row['deal_id']), 'acting_profile_id' => $actor,
        ];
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
    private static function present(array $r): array
    {
        $at = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;

        return [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'company_name' => (string) $r['company_name'],
            'email' => (string) $r['email'],
            'mobile' => (string) $r['mobile'],
            'phone' => (string) $r['phone'],
            'interest' => (string) $r['interest'],
            'estimated_value_minor' => (int) $r['estimated_value_minor'],
            'currency' => (string) $r['currency'],
            'source' => (string) $r['source'],
            'source_ref' => is_string($r['source_ref']) ? $r['source_ref'] : null,
            'status' => (string) $r['status'],
            'owner_profile_id' => InventoryDb::int($r['owner_profile_id']),
            'owner_name' => is_string($r['owner_name'] ?? null) && $r['owner_name'] !== '' ? $r['owner_name'] : null,
            'disqualify_reason' => (string) $r['disqualify_reason'],
            'contact_id' => InventoryDb::int($r['contact_id']),
            'deal_id' => InventoryDb::int($r['deal_id']),
            'converted_at' => $at($r['converted_at']),
            'created_by_profile_id' => InventoryDb::int($r['created_by_profile_id']),
            'agent_id' => InventoryDb::int($r['agent_id']),
            'on_behalf_of_profile_id' => InventoryDb::int($r['on_behalf_of_profile_id']),
            'external_ref' => is_string($r['external_ref']) ? $r['external_ref'] : null,
            'owner_plugin' => is_string($r['owner_plugin']) ? $r['owner_plugin'] : null,
            'created_at' => (string) $r['created_at'],
            'updated_at' => (string) $r['updated_at'],
        ];
    }
}
