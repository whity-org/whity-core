<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Accounting\MoneyReports;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\DatedReportSource;
use Whity\Core\Report\ReportColumn;

/**
 * Proposals sent to customers, by the day they went out (WHIT-1484, design
 * section 44 §12). Amounts are each in their own currency, never added up.
 *
 * @i18n-keys admin
 *   report.proposals.title = Proposals sent
 *   report.proposals.number = Number
 *   report.proposals.sent = Sent
 *   report.proposals.customer = Customer
 *   report.proposals.name = Title
 *   report.proposals.status = Status
 *   report.proposals.phases = Phases
 *   report.proposals.accepted = Phases accepted
 *   report.proposals.currency = Currency
 *   report.proposals.total = Total with tax
 *   report.proposals.status.sent = Sent
 *   report.proposals.status.partly_accepted = Partly accepted
 *   report.proposals.status.accepted = Accepted
 *   report.proposals.status.declined = Declined
 *   report.proposals.status.expired = Expired
 *   report.proposals.status.cancelled = Withdrawn
 */
final class ProposalsReportSource extends DatedReportSource
{
    public const KEY = 'proposals';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(string $language): string
    {
        return $this->t('report.proposals.title', 'Proposals sent');
    }

    public function columns(string $language): array
    {
        return [
            ReportColumn::text('number', $this->t('report.proposals.number', 'Number')),
            ReportColumn::date('sent', $this->t('report.proposals.sent', 'Sent')),
            ReportColumn::text('customer', $this->t('report.proposals.customer', 'Customer')),
            ReportColumn::text('title', $this->t('report.proposals.name', 'Title')),
            ReportColumn::text('status', $this->t('report.proposals.status', 'Status')),
            ReportColumn::number('phases', $this->t('report.proposals.phases', 'Phases')),
            ReportColumn::number('accepted', $this->t('report.proposals.accepted', 'Phases accepted')),
            ReportColumn::text('currency', $this->t('report.proposals.currency', 'Currency')),
            ReportColumn::amount('total', $this->t('report.proposals.total', 'Total with tax')),
        ];
    }

    public function rows(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, int $limit): array
    {
        return array_map(fn (array $r): array => [
            'number' => (string) $r['number'], 'sent' => substr((string) $r['sent_at'], 0, 10), 'customer' => (string) ($r['company_name'] ?? $r['contact_name']), 'title' => (string) $r['title'],
            'status' => match ((string) $r['status']) {
                'sent' => $this->t('report.proposals.status.sent', 'Sent'),
                'partly_accepted' => $this->t('report.proposals.status.partly_accepted', 'Partly accepted'),
                'accepted' => $this->t('report.proposals.status.accepted', 'Accepted'),
                'declined' => $this->t('report.proposals.status.declined', 'Declined'),
                'expired' => $this->t('report.proposals.status.expired', 'Expired'),
                default => $this->t('report.proposals.status.cancelled', 'Withdrawn'),
            },
            'phases' => (int) $r['phases'], 'accepted' => (int) $r['accepted'], 'currency' => (string) $r['currency'], 'total' => MoneyReports::decimal((int) $r['total_minor'], (string) $r['currency']),
        ], $this->db->all(
            'SELECT p.number, p.sent_at, p.title, p.status, p.currency, p.total_minor, c.name AS contact_name, co.name AS company_name,
                    (SELECT COUNT(*) FROM prop_phase_quotes f WHERE f.tenant_id = p.tenant_id AND f.proposal_id = p.id) AS phases,
                    (SELECT COUNT(*) FROM prop_phase_quotes f WHERE f.tenant_id = p.tenant_id AND f.proposal_id = p.id AND f.accepted_at IS NOT NULL) AS accepted
               FROM prop_proposals p
               JOIN contacts c ON c.tenant_id = p.tenant_id AND c.id = p.contact_id
               LEFT JOIN contacts co ON co.tenant_id = p.tenant_id AND co.id = p.company_id
              WHERE p.tenant_id = :tenant_id AND p.sent_at >= :from AND p.sent_at < :after
              ORDER BY p.sent_at DESC, p.id DESC LIMIT :limit',
            [':tenant_id' => $tenantId, ':from' => $this->from, ':after' => $this->afterTo(), ':limit' => $limit]
        ));
    }

    public function total(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu): int
    {
        return (int) ($this->db->one(
            'SELECT COUNT(*) AS n FROM prop_proposals p WHERE p.tenant_id = :tenant_id AND p.sent_at >= :from AND p.sent_at < :after',
            [':tenant_id' => $tenantId, ':from' => $this->from, ':after' => $this->afterTo()]
        )['n'] ?? 0);
    }

    public function requiredPermission(): string
    {
        return CorePermissions::PROPOSALS_READ;
    }
}
