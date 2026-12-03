<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\Print\ProposalFacts;
use Whity\Sdk\Hooks\Events;

/**
 * Paying for an accepted phase in two parts, and marking it as delivered
 * (WHIT-1486, design section 44 §11, register PQ.22).
 *
 * The share paid on accepting is the proposal's `deposit_bp`. Turning the
 * phase's quote into an invoice makes a draft for each part; a person checks
 * and issues each one. The part paid on delivery is dated when a person marks
 * the phase as delivered. Nothing is issued or sent here.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class ProposalWork
{
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /** @param (\Closure(): \DateTimeImmutable)|null $now UTC now */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Proposals $proposals,
        private readonly Invoices $invoices,
        private readonly ?HookManager $hooks = null,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * The parts a phase's quote is invoiced in, or null when the quote is not a phase's.
     *
     * @return non-empty-list<array{key: string, share_bp: int, note: string}>|null
     */
    public static function parts(InventoryDb $db, int $tenantId, int $quoteId): ?array
    {
        $row = $db->one(
            'SELECT p.number, p.title, p.language, p.deposit_bp, f.names FROM prop_phase_quotes f JOIN prop_proposals p ON p.tenant_id = f.tenant_id AND p.id = f.proposal_id
              WHERE f.tenant_id = :tenant_id AND f.quote_id = :quote_id',
            [':tenant_id' => $tenantId, ':quote_id' => $quoteId]
        );
        if ($row === null) {
            return null;
        }
        $names = ProposalFacts::both(ProposalText::decode($row['names']));
        $note = static function (string $en, string $ar) use ($row, $names): string {
            $lines = [];
            foreach ($row['language'] === 'both' ? ['en', 'ar'] : [(string) $row['language']] as $lang) {
                $lines[] = implode(' · ', array_filter([(string) $row['number'], $names[$lang === 'ar' ? 'ar' : 'en'] !== '' ? $names[$lang === 'ar' ? 'ar' : 'en'] : (string) $row['title'], $lang === 'ar' ? $ar : $en]));
            }

            return implode("\n", $lines);
        };
        $deposit = (int) $row['deposit_bp'];
        if ($deposit === 10000) {
            return [['key' => 'accepted', 'share_bp' => 10000, 'note' => $note('', '')]];
        }
        $rest = ProposalFacts::percent(10000 - $deposit);
        $delivery = ['key' => 'delivery', 'share_bp' => 10000 - $deposit, 'note' => $note($rest . ' on delivery', $rest . ' عند التسليم')];
        if ($deposit === 0) {
            return [$delivery];
        }
        $now = ProposalFacts::percent($deposit);

        return [['key' => 'accepted', 'share_bp' => $deposit, 'note' => $note($now . ' on accepting', $now . ' عند القبول')], $delivery];
    }

    /**
     * A person says the phase is delivered, or that it is not after all. The
     * draft of what is paid on delivery is dated today.
     *
     * @return array<string, mixed> the proposal
     */
    public function deliver(int $tenantId, int $proposalId, int $phaseId, bool $delivered, ?int $actor): array
    {
        $phase = $this->db->one(
            'SELECT f.quote_id, f.accepted_at, f.delivered_at, f.names, p.number, p.contact_id, p.deal_id FROM prop_phase_quotes f
               JOIN prop_proposals p ON p.tenant_id = f.tenant_id AND p.id = f.proposal_id
              WHERE f.tenant_id = :tenant_id AND f.proposal_id = :proposal_id AND f.id = :id',
            [':tenant_id' => $tenantId, ':proposal_id' => $proposalId, ':id' => $phaseId]
        ) ?? throw ProposalsRejectedException::notFound('Phase');
        if ($phase['accepted_at'] === null) {
            throw ProposalsRejectedException::conflict('The customer has to accept the phase first', 'not_accepted');
        }
        if (($phase['delivered_at'] !== null) === $delivered) {
            return $this->proposals->get($tenantId, $proposalId);
        }
        $invoice = $this->db->one(
            'SELECT id, status FROM acc_invoices WHERE tenant_id = :tenant_id AND external_ref = :ref',
            [':tenant_id' => $tenantId, ':ref' => 'quote:' . (int) $phase['quote_id'] . ':delivery']
        );
        if (!$delivered && $invoice !== null && !in_array($invoice['status'], ['draft', 'cancelled'], true)) {
            throw ProposalsRejectedException::conflict('The invoice for the delivery is no longer a draft. Credit it instead.', 'invoiced');
        }
        $at = ($this->now)()->format('Y-m-d H:i:s');
        $changed = $this->db->transaction(function () use ($tenantId, $phaseId, $delivered, $actor, $invoice, $at): bool {
            $changed = $this->db->run(
                'UPDATE prop_phase_quotes SET delivered_at = :at, delivered_by_profile_id = :actor WHERE tenant_id = :tenant_id AND id = :id AND delivered_at IS ' . ($delivered ? 'NULL' : 'NOT NULL'),
                [':at' => $delivered ? $at : null, ':actor' => $delivered ? $actor : null, ':tenant_id' => $tenantId, ':id' => $phaseId]
            )->rowCount() === 1;
            if ($changed && $delivered && $invoice !== null && $invoice['status'] === 'draft') {
                $this->dateToday($tenantId, (int) $invoice['id']);
            }

            return $changed;
        });
        if ($changed && $delivered) {
            $payload = [
                'tenant_id' => $tenantId, 'proposal_id' => $proposalId, 'number' => (string) $phase['number'], 'phase_id' => $phaseId, 'phase' => ProposalText::decode($phase['names']),
                'quote_id' => (int) $phase['quote_id'], 'contact_id' => (int) $phase['contact_id'], 'deal_id' => InventoryDb::int($phase['deal_id']),
                'invoice_id' => $invoice === null ? null : (int) $invoice['id'], 'acting_profile_id' => $actor,
            ];
            $this->hooks?->dispatch(Events::PROPOSALS_PHASE_DELIVERED, $payload);
            try {
                $this->hooks?->dispatchAsync(Events::PROPOSALS_PHASE_DELIVERED_ASYNC, $payload);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[proposals] ' . Events::PROPOSALS_PHASE_DELIVERED_ASYNC . ' could not be queued', $e);
            }
        }

        return $this->proposals->get($tenantId, $proposalId);
    }

    private function dateToday(int $tenantId, int $invoiceId): void
    {
        try {
            // Its own payment terms count from today.
            $terms = (int) $this->invoices->get($tenantId, $invoiceId)['payment_terms_days'];
            $this->invoices->update($tenantId, $invoiceId, ['issue_date' => '', 'payment_terms_days' => $terms]);
        } catch (AccountingRejectedException $e) {
            throw ProposalsRejectedException::conflict('The invoice for the delivery could not be dated: ' . $e->clientMessage, 'invoice');
        }
    }
}
