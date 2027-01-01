<?php

declare(strict_types=1);

namespace Whity\Core\Proposals\Print;

use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Document\Issuing\DocumentIssueRefused;
use Whity\Core\Document\Issuing\IssueInput;
use Whity\Core\Document\Issuing\StarterTemplates;
use Whity\Core\Document\Issuing\TemplateIssuing;
use Whity\Core\Proposals\Proposals;
use Whity\Core\Proposals\ProposalsRejectedException;

/**
 * The paper a proposal goes out as (WHIT-1480, design section 44 §10.1), the
 * way quotes print ({@see \Whity\Core\Sales\Print\QuoteDocuments}): one
 * document in the customer's language or with both side by side, issued as
 * the person sending, stored with its hash and never changed. A draft prints
 * a working copy without the QR, made again when the draft changes.
 */
final class ProposalDocuments
{
    /**
     * @param \Closure(): TemplateIssuing $issuing built when first needed
     * @param \Closure(int, int): (array{storage_key: string, content_type: string, sha256: string}|null) $kept workspace, document => its latest PDF as it is kept
     * @param \Closure(string): string $bytes storage key => the file
     */
    public function __construct(
        private readonly Proposals $proposals,
        private readonly StarterTemplates $templates,
        private readonly \Closure $issuing,
        private readonly \Closure $kept,
        private readonly \Closure $bytes,
    ) {
    }

    /** The workspace's proposal template in a language (en, ar or both), seeded the first time. */
    public function templateId(int $tenantId, string $lang): int
    {
        return $this->templates->ensure($tenantId, ProposalStarter::key($lang), static fn (): array => (new ProposalStarter())->build($lang));
    }

    /**
     * Issues the copy that goes out, carrying the scope link's QR, and keeps it as the proposal's paper.
     *
     * @throws DocumentIssueRefused|ProposalsRejectedException
     */
    public function issueSent(ActingAs $actor, int $proposalId, string $scopeLink): int
    {
        $id = ProposalFieldProvider::withLink($actor->tenantId, $proposalId, $scopeLink, fn (): int => $this->issue($actor, $proposalId, 'sent'));
        $this->proposals->keepDocument($actor->tenantId, $proposalId, $id);

        return $id;
    }

    /**
     * The proposal's paper: the copy it went out as, or a working copy of a
     * draft. `pdf` is null where this instance can't make PDFs.
     *
     * @return array{document_id: int, pdf: array{bytes: string, content_type: string, sha256: string}|null}
     * @throws DocumentIssueRefused|ProposalsRejectedException
     */
    public function print(ActingAs $actor, int $proposalId): array
    {
        $p = $this->proposals->get($actor->tenantId, $proposalId);
        // Its tax being over is a change too, though the amounts may be the same.
        $drawn = [$p['updated_at'], $p['totals'], $p['items'], ...($p['tax_over'] ? ['tax_over'] : [])];
        $id = $p['document_id'] ?? $this->issue($actor, $proposalId, 'copy/' . substr(hash('sha256', (string) json_encode($drawn)), 0, 16));

        return ['document_id' => $id, 'pdf' => $this->pdf($actor->tenantId, $id)];
    }

    /** @return array{storage_key: string, content_type: string, sha256: string}|null the document's PDF as it is kept, when there is one */
    public function kept(int $tenantId, int $documentId): ?array
    {
        return ($this->kept)($tenantId, $documentId);
    }

    /** @return array{bytes: string, content_type: string, sha256: string}|null */
    public function pdf(int $tenantId, int $documentId): ?array
    {
        $kept = $this->kept($tenantId, $documentId);

        return $kept === null ? null : ['bytes' => ($this->bytes)($kept['storage_key']), 'content_type' => $kept['content_type'], 'sha256' => $kept['sha256']];
    }

    private function issue(ActingAs $actor, int $proposalId, string $copy): int
    {
        $sourceId = $this->templateId($actor->tenantId, $this->proposals->get($actor->tenantId, $proposalId)['language']);
        $issued = ($this->issuing)()->issue($actor, new IssueInput(
            sourceId: $sourceId,
            record: ProposalFieldProvider::RECORD_TYPE . ':' . $proposalId,
            originKey: 'proposals/proposal/' . $proposalId . '/' . $copy . '/' . $sourceId . '.' . $this->templates->publishedVersion($actor->tenantId, $sourceId),
        ));

        return (int) $issued['document']['id'];
    }
}
