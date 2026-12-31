<?php

declare(strict_types=1);

namespace Whity\Core\Accounting;

use PDO;
use Whity\Core\Accounting\Print\InvoiceDocuments;
use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\MailAttachment;
use Whity\Core\Sales\TradingEmails;
use Whity\Http\Validation\Field;

/**
 * Sending an issued sales invoice to its customer by email (WHIT-1542,
 * design section 32 §5.2 step 3, EM.1 "Money"): its printed copy is made (or
 * the one already made is taken) and attached, and the email's one button
 * opens the invoice in the customer area. Each send is kept on the invoice
 * (`acc_invoice_sends`): to whom, in which language, with which copy, by whom.
 *
 * The address is the person's to change; it starts as the customer's email.
 * An agent's send is a proposal its person approves (a write with no undo,
 * owner decision 11), so by the time it runs here a person said yes.
 */
final class InvoiceSending
{
    /**
     * @param \Closure(int, int): ?string $viewLink workspace, invoice => its page in the customer area, or null when the workspace has none
     */
    public function __construct(
        private readonly PDO $db,
        private readonly ?InvoiceDocuments $documents,
        private readonly TradingEmails $emails,
        private readonly \Closure $viewLink,
    ) {
    }

    /**
     * @return array{emailed: true, document_id: ?int, send: array<string, mixed>}
     * @throws AccountingRejectedException
     */
    public function send(ActingAs $actor, int $invoiceId, string $to, string $lang, ?string $agent = null): array
    {
        $tenantId = $actor->tenantId;
        $invoice = $this->invoice($tenantId, $invoiceId);
        if ($invoice['kind'] !== 'sale') {
            throw AccountingRejectedException::coded('not_an_invoice', 'Only a sales invoice is sent this way; print a credit note and send it yourself.', 409)->because('not_an_invoice');
        }
        if (!in_array($invoice['status'], ['issued', 'partly_paid', 'paid'], true)) {
            throw AccountingRejectedException::coded('not_issued', 'Issue the invoice before you send it.', 409)->because('not_issued');
        }
        $to = trim($to);
        if ($to === '' || mb_strlen($to) > 254 || !Field::isEmail($to)) {
            throw AccountingRejectedException::field('to', 'Type the email address to send it to.')->because('email_invalid');
        }
        $lang = in_array($lang, InvoiceDocuments::LANGUAGES, true) ? $lang : 'en';

        $documentId = null;
        $attachment = null;
        if ($this->documents !== null) {
            try {
                $printed = $this->documents->print($actor, $invoiceId, $lang);
                $documentId = $printed['document_id'];
                if ($printed['pdf'] !== null) {
                    $attachment = new MailAttachment((string) $invoice['number'] . '.pdf', $printed['pdf']['content_type'], $printed['pdf']['bytes']);
                }
            } catch (\Throwable $e) {
                // The email goes without the PDF; the customer opens the invoice from its button.
                ScrubbedErrorLog::failure('[InvoiceSending] the paper of invoice ' . $invoiceId . ' could not be made', $e);
            }
        }

        // Written down first (WHIT-2032): an email that went out but couldn't be
        // noted was sent again when the person tried again.
        $insert = $this->db->prepare(
            'INSERT INTO acc_invoice_sends (tenant_id, invoice_id, sent_to, language, document_id, attached, sent_by_profile_id, agent_principal_id, sent_at)
             VALUES (:tenant_id, :invoice_id, :sent_to, :language, :document_id, :attached, :by, :agent, CURRENT_TIMESTAMP) RETURNING id'
        );
        $insert->execute([
            ':tenant_id' => $tenantId, ':invoice_id' => $invoiceId, ':sent_to' => $to, ':language' => $lang,
            ':document_id' => $documentId, ':attached' => $attachment !== null ? 1 : 0, ':by' => $actor->issuerId(), ':agent' => $agent,
        ]);
        $sendId = (int) $insert->fetchColumn();

        $view = ($this->viewLink)($tenantId, $invoiceId);
        $emailed = false;
        try {
            $emailed = $this->emails->invoice($tenantId, $to, [
                'number' => (string) $invoice['number'],
                'customer' => (string) $invoice['customer'],
                'total_minor' => (int) $invoice['total_minor'],
                'currency' => (string) $invoice['currency'],
                'due_date' => (string) ($invoice['due_date'] ?? $invoice['issue_date']),
            ], $view ?? '', null, $attachment, true, $lang);
        } finally {
            if (!$emailed) {
                $this->db->prepare('DELETE FROM acc_invoice_sends WHERE id = :id AND tenant_id = :tenant_id')->execute([':id' => $sendId, ':tenant_id' => $tenantId]);
            }
        }
        if (!$emailed) {
            throw AccountingRejectedException::coded('not_sent', 'The email could not be sent. Check the address, or that this workspace sends email, and try again.', 503)->because('not_sent');
        }

        $sends = $this->sends($tenantId, $invoiceId);

        return ['emailed' => true, 'document_id' => $documentId, 'send' => $sends[0]];
    }

    /**
     * When the invoice was sent, newest first.
     *
     * @return list<array{id: int, sent_to: string, language: string, document_id: ?int, attached: bool, sent_by_profile_id: ?int, sent_by_name: ?string, by_agent: bool, sent_at: string}>
     */
    public function sends(int $tenantId, int $invoiceId): array
    {
        $stmt = $this->db->prepare(
            'SELECT s.id, s.sent_to, s.language, s.document_id, s.attached, s.sent_by_profile_id, p.display_name, s.agent_principal_id, s.sent_at
               FROM acc_invoice_sends s LEFT JOIN profiles p ON p.id = s.sent_by_profile_id
              WHERE s.tenant_id = :tenant_id AND s.invoice_id = :invoice_id
              ORDER BY s.sent_at DESC, s.id DESC LIMIT 50'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':invoice_id' => $invoiceId]);

        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'sent_to' => (string) $r['sent_to'],
            'language' => (string) $r['language'],
            'document_id' => AccountingDb::int($r['document_id']),
            'attached' => in_array($r['attached'], [true, 1, '1', 't', 'true'], true),
            'sent_by_profile_id' => AccountingDb::int($r['sent_by_profile_id']),
            'sent_by_name' => is_string($r['display_name']) && $r['display_name'] !== '' ? $r['display_name'] : null,
            'by_agent' => is_string($r['agent_principal_id']) && $r['agent_principal_id'] !== '',
            'sent_at' => (string) $r['sent_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * The address a send starts with: the customer's email.
     */
    public function suggestedAddress(int $tenantId, int $invoiceId): ?string
    {
        $email = $this->invoice($tenantId, $invoiceId)['email'];

        return is_string($email) && trim($email) !== '' ? trim($email) : null;
    }

    /** @return array<string, mixed> */
    private function invoice(int $tenantId, int $invoiceId): array
    {
        $stmt = $this->db->prepare(
            "SELECT i.kind, i.number, i.status, i.currency, i.total_minor, i.issue_date, i.due_date, c.name AS customer, c.email
               FROM acc_invoices i JOIN contacts c ON c.tenant_id = i.tenant_id AND c.id = i.contact_id
              WHERE i.tenant_id = :tenant_id AND i.id = :id AND i.kind IN ('sale', 'sale_credit')"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $invoiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : throw AccountingRejectedException::notFound('Invoice');
    }
}
