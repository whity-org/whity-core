<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\DatedReportSource;
use Whity\Core\Report\ReportColumn;

/**
 * Every accepted option's estimated hours against the hours logged to it
 * (WHIT-1484, design section 44 §8), by the day its phase was accepted.
 *
 * @i18n-keys admin
 *   report.proposalHours.title = Estimated and logged hours
 *   report.proposalHours.number = Proposal
 *   report.proposalHours.customer = Customer
 *   report.proposalHours.option = Option
 *   report.proposalHours.accepted = Accepted
 *   report.proposalHours.estimated = Estimated hours
 *   report.proposalHours.logged = Logged hours
 *   report.proposalHours.difference = Difference
 *   report.proposalHours.finished = Finished
 */
final class ProposalHoursReportSource extends DatedReportSource
{
    public const KEY = 'proposal_hours';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(string $language): string
    {
        return $this->t('report.proposalHours.title', 'Estimated and logged hours');
    }

    public function columns(string $language): array
    {
        return [
            ReportColumn::text('number', $this->t('report.proposalHours.number', 'Proposal')),
            ReportColumn::text('customer', $this->t('report.proposalHours.customer', 'Customer')),
            ReportColumn::text('option', $this->t('report.proposalHours.option', 'Option')),
            ReportColumn::date('accepted', $this->t('report.proposalHours.accepted', 'Accepted')),
            ReportColumn::number('estimated', $this->t('report.proposalHours.estimated', 'Estimated hours')),
            ReportColumn::number('logged', $this->t('report.proposalHours.logged', 'Logged hours')),
            ReportColumn::number('difference', $this->t('report.proposalHours.difference', 'Difference')),
            ReportColumn::date('finished', $this->t('report.proposalHours.finished', 'Finished')),
        ];
    }

    public function rows(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, int $limit): array
    {
        return array_map(static fn (array $r): array => [
            'number' => (string) $r['number'], 'customer' => (string) ($r['company_name'] ?? $r['contact_name']), 'option' => (string) $r['option_name'],
            'accepted' => substr((string) $r['accepted_at'], 0, 10), 'estimated' => self::hours($r['minutes']), 'logged' => self::hours($r['logged']),
            'difference' => self::hours((int) $r['logged'] - (int) $r['minutes']), 'finished' => $r['closed_at'] === null ? null : substr((string) $r['closed_at'], 0, 10),
        ], $this->db->all(
            'SELECT p.number, c.name AS contact_name, co.name AS company_name, v.name AS option_name, f.accepted_at, i.minutes, t.closed_at,
                    (SELECT COALESCE(SUM(e.minutes), 0) FROM time_entries e WHERE e.tenant_id = i.tenant_id AND e.time_code_id = t.id) AS logged
               FROM prop_proposal_items i
               JOIN prop_phase_quotes f ON f.tenant_id = i.tenant_id AND f.id = i.phase_quote_id
               JOIN prop_proposals p ON p.tenant_id = i.tenant_id AND p.id = i.proposal_id
               JOIN prop_option_versions v ON v.tenant_id = i.tenant_id AND v.id = i.option_version_id
               JOIN contacts c ON c.tenant_id = p.tenant_id AND c.id = p.contact_id
               LEFT JOIN contacts co ON co.tenant_id = p.tenant_id AND co.id = p.company_id
               LEFT JOIN time_codes t ON t.tenant_id = i.tenant_id AND t.proposal_item_id = i.id
              WHERE i.tenant_id = :tenant_id AND f.accepted_at >= :from AND f.accepted_at < :after
              ORDER BY f.accepted_at DESC, i.position, i.id LIMIT :limit',
            [':tenant_id' => $tenantId, ':from' => $this->from, ':after' => $this->afterTo(), ':limit' => $limit]
        ));
    }

    public function total(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu): int
    {
        return (int) ($this->db->one(
            'SELECT COUNT(*) AS n FROM prop_proposal_items i JOIN prop_phase_quotes f ON f.tenant_id = i.tenant_id AND f.id = i.phase_quote_id
              WHERE i.tenant_id = :tenant_id AND f.accepted_at >= :from AND f.accepted_at < :after',
            [':tenant_id' => $tenantId, ':from' => $this->from, ':after' => $this->afterTo()]
        )['n'] ?? 0);
    }

    public function requiredPermission(): string
    {
        return CorePermissions::PROPOSALS_READ;
    }
}
