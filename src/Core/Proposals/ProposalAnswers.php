<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Document\Signing\InstanceSealKeys;
use Whity\Core\Document\Signing\SignatureAppearance;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Proposals\Print\ProposalDocuments;
use Whity\Core\Proposals\Print\ProposalFacts;
use Whity\Core\Security\PublicToken;
use Whity\Core\Storage\StoredFiles;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;

/**
 * The customer's answer to a proposal, phase by phase, and what is kept of it
 * (WHIT-1480, design section 44 §10.3, PQ.21).
 *
 * ONLINE, a phase is accepted by typing a name and ticking its line, and by
 * drawing a signature when the proposal asks for one. Kept with it: the words
 * ticked, the time, the address's hash, the hash of the issued PDF, and the
 * hash of the phase's scope, prices and terms. The whole is sealed with the
 * instance's key ({@see InstanceSealKeys}), so a later change shows.
 *
 * ON PAPER, a person records who signed, with the scan.
 *
 * A link is a random token of which only the hash is kept: one opens the
 * proposal to answer, the other only its scope (PQ.19).
 */
final class ProposalAnswers
{
    private const MAX_BYTES = 20 * 1024 * 1024;
    private const SEGMENT = 'proposals';

    /** @param (\Closure(): \DateTimeImmutable)|null $now UTC now */
    public function __construct(
        private readonly Proposals $proposals,
        private readonly InventoryDb $db,
        private readonly string $ipPepper,
        private readonly ?InstanceSealKeys $keys = null,
        private readonly ?ProposalDocuments $documents = null,
        private readonly ?StorageDriverInterface $storage = null,
        private readonly ?\Closure $now = null,
        /** Whose month names the Arabic terms use (WHIT-1837). */
        private readonly ?WorkspaceCountry $country = null,
    ) {
    }

    /**
     * The workspace and proposal a link opens, or null.
     *
     * @return array{tenant_id: int, proposal_id: int}|null
     */
    public function byToken(string $raw, bool $scope = false): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $raw) !== 1) {
            return null;
        }
        $column = $scope ? 'scope_token_hash' : 'public_token_hash';
        // @tenant-guard-ignore: the customer's proposal link — this read is what RESOLVES the tenant, from a 256-bit token stored only as its hash under a global unique index, on a path where the caller has no account. Every later read and write binds the tenant_id it returns. Mirrors Quotes::byToken().
        $row = $this->db->one('SELECT tenant_id, id FROM prop_proposals WHERE ' . $column . ' = :hash AND sent_at IS NOT NULL LIMIT 1', [':hash' => PublicToken::hash($raw)]);

        return $row === null ? null : ['tenant_id' => (int) $row['tenant_id'], 'proposal_id' => (int) $row['id']];
    }

    /**
     * What the customer sees: no ids of people, nothing kept for the team.
     *
     * @return array<string, mixed>
     */
    public function page(int $tenantId, int $id): array
    {
        $p = $this->proposals->get($tenantId, $id);
        $phases = [];
        foreach ($p['contracts'] as $c) {
            $phases[] = [
                'id' => $c['phase_id'], 'names' => $c['names'], 'status' => $c['status'], 'totals' => ProposalFacts::totals($c['totals'], (int) $p['tax_bp']),
                'options' => self::options($p, $c['key'], true), 'decided_by_name' => in_array($c['status'], ['accepted', 'declined'], true) ? $c['decided_by_name'] : '', 'decided_at' => $c['decided_at'],
            ];
        }

        return self::head($p) + [
            'currency' => $p['currency'], 'valid_until' => $p['valid_until'], 'ask_signature' => $p['ask_signature'], 'phases' => $phases,
            'totals' => ProposalFacts::totals($p['totals'], (int) $p['tax_bp']), 'running_costs' => array_map(static fn (array $c): array => [
                'provider' => $c['provider'], 'items' => $c['items'], 'price' => ProposalFacts::runningCost($c), 'source_url' => $c['provider_quoted'] ? '' : $c['source_url'],
                'checked_on' => $c['provider_quoted'] ? null : $c['checked_on'],
                'moves' => array_map(static fn (array $m): array => ['month' => $m['month'], 'items' => $m['items']], $c['moves']),
            ], $p['running_costs']),
            'cost_plan' => $p['cost_plan'],
            'terms' => ProposalFacts::terms($p, ($this->country ?? new WorkspaceCountry(null))->arabicMonths($tenantId)), 'has_pdf' => $p['document_id'] !== null && $this->documents?->kept($tenantId, $p['document_id']) !== null,
        ];
    }

    /**
     * The read-only scope the PDF's QR opens (PQ.19): what each option
     * includes, without prices or the customer.
     *
     * @return array<string, mixed>
     */
    public function scope(int $tenantId, int $id): array
    {
        $p = $this->proposals->get($tenantId, $id);

        return self::head($p, false) + ['phases' => array_map(static fn (array $c): array => [
            'id' => $c['phase_id'], 'names' => $c['names'], 'options' => self::options($p, $c['key'], false),
        ], $p['contracts'])];
    }

    /** @return array{bytes: string, content_type: string, number: string} */
    public function pdf(int $tenantId, int $id): array
    {
        $p = $this->proposals->get($tenantId, $id);
        $pdf = $p['document_id'] === null ? null : $this->documents?->pdf($tenantId, $p['document_id']);
        if ($pdf === null) {
            throw ProposalsRejectedException::notFound('PDF');
        }

        return ['bytes' => $pdf['bytes'], 'content_type' => $pdf['content_type'], 'number' => (string) $p['number']];
    }

    /**
     * The customer accepts a phase on their page, or signed in to their own
     * area (`$profileId`).
     *
     * @param array<string, mixed> $data `name`, `agreed` (true), `language` they read it in, `signature` (strokes) when the proposal asks for one
     * @return array<string, mixed> their page
     */
    public function accept(int $tenantId, int $id, int $phaseId, array $data, ?string $ip, ?int $profileId = null): array
    {
        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        if ($name === '' || mb_strlen($name) > 200) {
            throw ProposalsRejectedException::field('name', 'Type your name to accept');
        }
        if (($data['agreed'] ?? null) !== true) {
            throw ProposalsRejectedException::field('agreed', 'Tick that you accept the phase and its scope');
        }
        $p = $this->proposals->get($tenantId, $id);
        $phase = self::phase($p, $phaseId);
        $signature = null;
        if ($p['ask_signature']) {
            try {
                $signature = SignatureAppearance::normalise($data['signature'] ?? null);
            } catch (\InvalidArgumentException $e) {
                throw ProposalsRejectedException::field('signature', $e->getMessage());
            }
        }
        $pdf = $p['document_id'] === null ? null : $this->documents?->kept($tenantId, $p['document_id']);
        $this->answer($tenantId, $p, $phase, $name, null, [
            'how' => 'online', 'agreed' => self::consent(is_string($data['language'] ?? null) ? $data['language'] : '', $phase),
            'ip_hash' => $ip === null || $ip === '' ? null : hash_hmac('sha256', $ip, $this->ipPepper),
            'document_id' => $p['document_id'], 'document_sha256' => $pdf['sha256'] ?? null, 'signature' => $signature,
        ] + ($profileId === null ? [] : ['signed_in_profile_id' => $profileId]), null);

        return $this->page($tenantId, $id);
    }

    /** @return array<string, mixed> their page */
    public function decline(int $tenantId, int $id, int $phaseId, string $name, string $reason): array
    {
        $this->proposals->decide($tenantId, $id, $phaseId, false, $name, $reason, null, true);

        return $this->page($tenantId, $id);
    }

    /**
     * A person records that a phase was signed on paper, with the scan.
     *
     * @param array{bytes: string, filename: ?string} $file
     * @return array<string, mixed> the proposal
     */
    public function acceptOnPaper(int $tenantId, int $id, int $phaseId, string $name, array $file, int $actor): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 200) {
            throw ProposalsRejectedException::field('name', 'Type the name of who signed', code: 'signer_name');
        }
        $p = $this->proposals->get($tenantId, $id);
        $phase = self::phase($p, $phaseId);
        if ($this->storage === null) {
            throw new ProposalsRejectedException('Files can\'t be kept here right now.', 503, ['code' => 'no_storage']);
        }
        if ($file['bytes'] === '' || strlen($file['bytes']) > self::MAX_BYTES) {
            throw ProposalsRejectedException::field('file', 'The scan can be up to 20 MB', code: 'file_large');
        }
        [$type, $extension] = match (true) {
            str_starts_with($file['bytes'], '%PDF') => ['application/pdf', 'pdf'],
            str_starts_with($file['bytes'], "\xFF\xD8\xFF") => ['image/jpeg', 'jpg'],
            str_starts_with($file['bytes'], "\x89PNG") => ['image/png', 'png'],
            default => throw ProposalsRejectedException::field('file', 'Add the scan as a PDF, a JPG or a PNG', code: 'file_kind'),
        };
        if ($phase['status'] !== 'sent') {
            throw ProposalsRejectedException::conflict('This phase is already ' . str_replace('_', ' ', (string) $phase['status']), (string) $phase['status']);
        }
        try {
            $stored = StoredFiles::store($this->storage, $tenantId, self::SEGMENT, (string) $id, $file['bytes'], $type, $extension);
        } catch (StorageException) {
            throw new ProposalsRejectedException('The scan could not be kept. Try again.', 503, ['code' => 'no_storage']);
        }
        try {
            $this->db->transaction(function () use ($tenantId, $p, $phase, $name, $actor, $stored, $file): void {
                $fileId = StoredFiles::remember($this->db->pdo, $tenantId, StoredFiles::PROPOSAL_PAPER, $stored, $file['filename'], $actor);
                $this->answer($tenantId, $p, $phase, $name, $actor, ['how' => 'paper', 'scan_sha256' => $stored['checksum_sha256'], 'recorded_by_profile_id' => $actor, 'document_id' => $p['document_id']], $fileId);
            });
        } catch (\Throwable $e) {
            // Nobody points at the bytes now.
            try {
                $this->storage->delete($stored['storage_key']);
            } catch (StorageException) {
            }
            throw $e;
        }

        return $this->proposals->get($tenantId, $id);
    }

    /**
     * What was kept when a phase was accepted, and whether it is still as it was sealed.
     *
     * @return array{evidence: array<string, mixed>|null, sealed: bool, seal_valid: bool, seal_key_id: ?string, content_unchanged: ?bool, scan: array{filename: string, content_type: string, byte_size: int}|null}
     */
    public function evidence(int $tenantId, int $id, int $phaseId): array
    {
        $p = $this->proposals->get($tenantId, $id);
        self::phase($p, $phaseId);
        $row = $this->db->one(
            'SELECT f.evidence, f.seal, f.seal_key_id, s.filename, s.content_type, s.byte_size, s.id AS file_id FROM prop_phase_quotes f
               LEFT JOIN stored_files s ON s.tenant_id = f.tenant_id AND s.id = f.paper_file_id
              WHERE f.tenant_id = :tenant_id AND f.proposal_id = :id AND f.id = :phase_id',
            [':tenant_id' => $tenantId, ':id' => $id, ':phase_id' => $phaseId]
        ) ?? throw ProposalsRejectedException::notFound('Phase');
        $evidence = is_string($row['evidence']) ? json_decode($row['evidence'], true) : null;
        $sealed = is_string($row['seal']) && is_string($row['seal_key_id']) && is_string($row['evidence']);

        return [
            'evidence' => is_array($evidence) ? $evidence : null, 'sealed' => $sealed,
            'seal_valid' => $sealed && $this->keys?->verify((string) $row['evidence'], (string) $row['seal'], (string) $row['seal_key_id']) === true,
            'seal_key_id' => $sealed ? (string) $row['seal_key_id'] : null,
            'content_unchanged' => is_array($evidence) ? ($evidence['content_sha256'] ?? '') === ProposalFacts::contentHash($p, $phaseId) : null,
            'scan' => $row['file_id'] === null ? null : ['filename' => (string) ($row['filename'] ?? 'scan'), 'content_type' => (string) $row['content_type'], 'byte_size' => (int) $row['byte_size']],
        ];
    }

    /** @return array{bytes: string, content_type: string, filename: string} the scan of a phase signed on paper */
    public function scan(int $tenantId, int $id, int $phaseId): array
    {
        $row = $this->db->one(
            'SELECT s.storage_key, s.content_type, s.filename FROM prop_phase_quotes f JOIN stored_files s ON s.tenant_id = f.tenant_id AND s.id = f.paper_file_id
              WHERE f.tenant_id = :tenant_id AND f.proposal_id = :id AND f.id = :phase_id',
            [':tenant_id' => $tenantId, ':id' => $id, ':phase_id' => $phaseId]
        );
        if ($row === null || $this->storage === null) {
            throw ProposalsRejectedException::notFound('Scan');
        }

        return ['bytes' => $this->storage->get((string) $row['storage_key']), 'content_type' => (string) $row['content_type'], 'filename' => (string) ($row['filename'] ?? 'scan')];
    }

    // ── inside ───────────────────────────────────────────────────────────

    /**
     * Accepts a phase and keeps what proves it, both or neither.
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $phase
     * @param array<string, mixed> $more
     */
    private function answer(int $tenantId, array $p, array $phase, string $name, ?int $actor, array $more, ?int $fileId): void
    {
        $at = $this->now === null ? new \DateTimeImmutable('now', new \DateTimeZone('UTC')) : ($this->now)();
        $evidence = (string) json_encode([
            'v' => 1, 'proposal' => $p['number'], 'phase_id' => $phase['phase_id'], 'phase' => ProposalFacts::both($phase['names']), 'quote' => $phase['quote_number'],
            'total_minor' => $phase['totals']['total_minor'], 'currency' => $p['currency'], 'name' => $name, 'accepted_at' => $at->format('Y-m-d\TH:i:s\Z'),
            'content_sha256' => ProposalFacts::contentHash($p, $phase['phase_id']),
        ] + $more, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->db->transaction(function () use ($tenantId, $p, $phase, $name, $actor, $evidence, $fileId): void {
            $this->proposals->decide($tenantId, $p['id'], $phase['phase_id'], true, $name, '', $actor, $actor === null);
            $seal = $this->keys?->seal($evidence);
            $this->db->run(
                'UPDATE prop_phase_quotes SET evidence = :evidence, seal = :seal, seal_key_id = :key_id, paper_file_id = :file_id, annex_document_id = :document_id
                  WHERE tenant_id = :tenant_id AND proposal_id = :id AND id = :phase_id',
                [
                    ':evidence' => $evidence, ':seal' => $seal['seal'] ?? null, ':key_id' => $seal['key_id'] ?? null, ':file_id' => $fileId, ':document_id' => $p['document_id'],
                    ':tenant_id' => $tenantId, ':id' => $p['id'], ':phase_id' => $phase['phase_id'],
                ]
            );
        });
    }

    /**
     * The line the customer ticks, in the language they read it in.
     *
     * @param array<string, mixed> $phase
     */
    private static function consent(string $language, array $phase): string
    {
        $name = ProposalFacts::both($phase['names']);

        return $language === 'ar'
            ? 'أقبل ' . ($name['ar'] !== '' ? '«' . $name['ar'] . '»' : 'هذا العرض') . ' ونطاقه في الملحق أ وشروطه.'
            : 'I accept ' . ($name['en'] !== '' ? '"' . $name['en'] . '"' : 'this proposal') . ', its scope in Annex A and its terms.';
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function phase(array $p, int $phaseId): array
    {
        foreach ($p['contracts'] as $contract) {
            if ($contract['phase_id'] === $phaseId) {
                return $contract;
            }
        }
        throw ProposalsRejectedException::notFound('Phase');
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function head(array $p, bool $customer = true): array
    {
        return ['number' => $p['number'], 'title' => $p['title'], 'status' => $p['status'], 'language' => $p['language'], 'sent_at' => $p['sent_at']]
            + ($customer ? ['customer' => $p['company_name'] ?? $p['contact_name'], 'contact_name' => $p['contact_name']] : []);
    }

    /**
     * @param array<string, mixed> $p
     * @return list<array<string, mixed>>
     */
    private static function options(array $p, int $contract, bool $prices): array
    {
        $options = [];
        foreach ($p['items'] as $item) {
            if ($item['contract'] !== $contract) {
                continue;
            }
            $v = $item['version'];
            $options[] = ['names' => $v['names'], 'summary' => $v['summary'], 'includes' => $v['includes'], 'excludes' => $v['excludes'], 'limits' => $v['limits']]
                + ($prices ? [
                    'minutes' => $v['pricing'] === 'hours' ? $item['minutes'] : null, 'list_price_minor' => $item['list_price_minor'], 'reuse_minor' => $item['reuse_minor'],
                    'credit_minor' => $item['credit_minor'], 'price_minor' => $item['price_minor'],
                ] : []);
        }

        return $options;
    }
}
