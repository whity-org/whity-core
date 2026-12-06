<?php

declare(strict_types=1);

namespace Whity\Core\Accounting\Print;

use PDO;
use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Document\DocumentSourceRepository;
use Whity\Core\Document\DocumentSourceVersionRepository;
use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Document\Issuing\DocumentIssueRefused;
use Whity\Core\Document\Issuing\IssueInput;
use Whity\Core\Document\Issuing\StarterTemplates;
use Whity\Core\Document\Issuing\TemplateIssuing;

/**
 * Printing sales invoices and credit notes (WHIT-1542, design section 32
 * §9.3), the way quotes and proposals print
 * ({@see \Whity\Core\Sales\Print\QuoteDocuments}).
 *
 * An invoice prints from the workspace's template, seeded and published the
 * first time one prints ({@see InvoiceStarter}), in English, Arabic or both;
 * from then on it is the workspace's to change in the editor. Each copy is
 * issued through the one issuing path as the person printing, so it is
 * numbered, kept and verifiable, and never changes (FP rules).
 *
 * An issued invoice's lines never change, but what is paid and still due
 * does, and so does its e-invoice reference: a copy is made again only when
 * one of those changed, otherwise printing returns the copy already made. The
 * latest copy is the invoice's printed copy (`acc_invoices.document_id`),
 * which the customer area hands out.
 */
final class InvoiceDocuments
{
    public const LANGUAGES = ['en', 'ar', 'both'];

    private readonly StarterTemplates $templates;

    /**
     * @param \Closure(): TemplateIssuing $issuing built when first needed
     * @param (\Closure(int, int): (array{bytes: string, content_type: string}|null))|null $pdf
     *        tenant id, document id => the document's latest PDF
     */
    public function __construct(
        private readonly PDO $db,
        DocumentSourceRepository $sources,
        DocumentSourceVersionRepository $versions,
        private readonly \Closure $issuing,
        private readonly ?\Closure $pdf = null,
    ) {
        $this->templates = new StarterTemplates($db, $sources, $versions);
    }

    /** The workspace's template for a kind (invoice, credit) in a language, seeded and published when it has none. */
    public function templateId(int $tenantId, string $kind, string $lang): int
    {
        $kind = $kind === 'credit' ? 'credit' : 'invoice';
        $lang = in_array($lang, self::LANGUAGES, true) ? $lang : 'en';

        return $this->templates->ensure($tenantId, InvoiceStarter::key($kind, $lang), static fn (): array => (new InvoiceStarter())->build($kind, $lang));
    }

    /**
     * Print an invoice or credit note in a language: the copy already made of
     * it as it stands now, or a new one.
     *
     * @return array{document_id: int, number: string|null, title: string, replayed: bool, pdf: array{bytes: string, content_type: string}|null}
     * @throws DocumentIssueRefused|AccountingRejectedException
     */
    public function print(ActingAs $actor, int $invoiceId, string $lang): array
    {
        $invoice = $this->invoice($actor->tenantId, $invoiceId);
        $lang = in_array($lang, self::LANGUAGES, true) ? $lang : 'en';
        $sourceId = $this->templateId($actor->tenantId, $invoice['kind'] === 'sale_credit' ? 'credit' : 'invoice', $lang);
        // The template's published version is part of what the paper is.
        $version = $this->templates->publishedVersion($actor->tenantId, $sourceId);
        $issued = ($this->issuing)()->issue($actor, new IssueInput(
            sourceId: $sourceId,
            record: InvoiceFieldProvider::RECORD_TYPE . ':' . $invoiceId,
            originKey: 'accounting/invoice/' . $invoiceId . '/' . $lang . '/' . $invoice['state'] . '/' . $sourceId . '.' . $version,
        ));
        $doc = $issued['document'];
        $id = (int) $doc['id'];
        if ($invoice['number'] !== null) {
            // A draft's working copy is never its printed copy.
            $this->db->prepare('UPDATE acc_invoices SET document_id = :document_id WHERE tenant_id = :tenant_id AND id = :id')
                ->execute([':document_id' => $id, ':tenant_id' => $actor->tenantId, ':id' => $invoiceId]);
        }
        $number = $doc['number'] ?? $doc['document_number'] ?? null;

        return [
            'document_id' => $id,
            'number' => is_string($number) && $number !== '' ? $number : null,
            'title' => (string) ($doc['title'] ?? ''),
            'replayed' => $issued['replayed'],
            'pdf' => $this->pdf !== null ? ($this->pdf)($actor->tenantId, $id) : null,
        ];
    }

    /**
     * The invoice's printed copy as it was last made, for whoever may see the
     * invoice but not print it (its customer). Null when none was made yet or
     * this instance keeps no PDFs.
     *
     * @return array{document_id: int, bytes: string, content_type: string}|null
     */
    public function kept(int $tenantId, int $invoiceId): ?array
    {
        $stmt = $this->db->prepare('SELECT document_id FROM acc_invoices WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $invoiceId]);
        $documentId = $stmt->fetchColumn();
        if (!is_numeric($documentId) || $this->pdf === null) {
            return null;
        }
        $pdf = ($this->pdf)($tenantId, (int) $documentId);

        return $pdf === null ? null : ['document_id' => (int) $documentId] + $pdf;
    }

    /**
     * The PDF an invoice's customer downloads from the customer area. The
     * customer may not issue documents, so a copy that no longer shows the
     * invoice as it stands (a payment came in since) is made again as the
     * person who issued the invoice, with that person's own permissions; when
     * that can't be done the copy last made is handed out.
     *
     * @param \Closure(int, int): ?ActingAs $actingAs workspace, person => acting as them, or null when they no longer may
     * @return array{bytes: string, content_type: string, number: string}|null
     */
    public function forCustomer(int $tenantId, int $invoiceId, string $lang, \Closure $actingAs): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT number, COALESCE(issued_by_profile_id, created_by_profile_id) AS issuer FROM acc_invoices
              WHERE tenant_id = :tenant_id AND id = :id AND kind IN ('sale', 'sale_credit') AND number IS NOT NULL"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $invoiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $number = (string) $row['number'];
        if (!$this->keptIsCurrent($tenantId, $invoiceId) && is_numeric($row['issuer'])) {
            try {
                $actor = $actingAs($tenantId, (int) $row['issuer']);
                $printed = $actor !== null ? $this->print($actor, $invoiceId, $lang) : null;
                if ($printed !== null && $printed['pdf'] !== null) {
                    return $printed['pdf'] + ['number' => $number];
                }
            } catch (\Throwable $e) {
                \Whity\Core\Log\ScrubbedErrorLog::failure('[InvoiceDocuments] a new copy of invoice ' . $invoiceId . ' for its customer could not be made', $e);
            }
        }
        $kept = $this->kept($tenantId, $invoiceId);

        return $kept === null ? null : ['bytes' => $kept['bytes'], 'content_type' => $kept['content_type'], 'number' => $number];
    }

    /**
     * Whether the kept copy shows the invoice as it stands now.
     */
    public function keptIsCurrent(int $tenantId, int $invoiceId): bool
    {
        $invoice = $this->invoice($tenantId, $invoiceId);
        $stmt = $this->db->prepare(
            'SELECT d.origin_key FROM acc_invoices i JOIN documents d ON d.tenant_id = i.tenant_id AND d.id = i.document_id
              WHERE i.tenant_id = :tenant_id AND i.id = :id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $invoiceId]);
        $origin = $stmt->fetchColumn();

        return is_string($origin) && str_contains($origin, '/' . $invoice['state'] . '/');
    }

    /**
     * The sales invoice or credit note, with a short mark of what can still
     * change on it: status, paid, credited and the e-invoice reference.
     *
     * @return array{kind: string, number: ?string, state: string}
     */
    private function invoice(int $tenantId, int $invoiceId): array
    {
        $stmt = $this->db->prepare(
            "SELECT kind, number, status, paid_minor, credited_minor, einvoice_status, einvoice_ref, updated_at
               FROM acc_invoices WHERE tenant_id = :tenant_id AND id = :id AND kind IN ('sale', 'sale_credit')"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $invoiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw AccountingRejectedException::notFound('Invoice');
        }
        $parts = [$row['status'], (int) $row['paid_minor'], (int) $row['credited_minor'], $row['einvoice_status'], $row['einvoice_ref']];
        if ($row['number'] === null) {
            // A draft changes as it is typed.
            $parts[] = (string) $row['updated_at'];
        }

        return [
            'kind' => (string) $row['kind'],
            'number' => is_string($row['number']) && $row['number'] !== '' ? $row['number'] : null,
            'state' => substr(hash('sha256', (string) json_encode($parts)), 0, 16),
        ];
    }
}
