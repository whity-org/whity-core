<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Crm\DealViewer;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Security\PublicToken;
use Whity\Sdk\Hooks\Events;

/**
 * A template's questions sent to a customer (WHIT-1488, design section 44 §12
 * P6). The link opens them without an account, for {@see self::DAYS} days;
 * only its hash is kept, and a new link stops the old one. The customer sees
 * the questions and nothing else: no prices, no options.
 *
 * Their answers make a DRAFT, once, for the person who sent the link, who
 * checks it and sends it like any other. Nothing goes out by itself.
 *
 * TENANT-OWNED: every statement binds `tenant_id`, except the lookup of a
 * link, which is what names the workspace.
 *
 * @phpstan-import-type Question from GuidedQuestions
 */
final class SetupLinks
{
    /** How long a link works. */
    public const DAYS = 14;

    private const CLOSED = 'This link is not valid any more. Ask the business that sent it for a new one.';

    private const SELECT = 'SELECT s.*, t.names AS template_names, c.name AS contact_name, c.email AS contact_email, d.title AS deal_title, u.display_name AS created_by_name
        FROM prop_setup_links s
        JOIN prop_templates t ON t.tenant_id = s.tenant_id AND t.id = s.template_id
        JOIN contacts c ON c.tenant_id = s.tenant_id AND c.id = s.contact_id
        LEFT JOIN crm_deals d ON d.tenant_id = s.tenant_id AND d.id = s.deal_id
        LEFT JOIN profiles u ON u.id = s.created_by_profile_id';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /** @param (\Closure(): \DateTimeImmutable)|null $now UTC now */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Catalog $catalog,
        private readonly Proposals $proposals,
        private readonly ?HookManager $hooks = null,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * One as this person sees it: without the title of a deal they don't.
     *
     * @param array<string, mixed> $setup
     * @return array<string, mixed>
     */
    public function seenBy(int $tenantId, array $setup, DealViewer $viewer): array
    {
        return $this->proposals->seenBy($tenantId, $setup, $viewer);
    }

    /**
     * Those the customer hasn't answered, newest first. One whose link has
     * expired is still here, for a new link.
     *
     * @return list<array<string, mixed>>
     */
    public function open(int $tenantId): array
    {
        return array_map($this->present(...), $this->db->all(
            self::SELECT . ' WHERE s.tenant_id = :tenant_id AND s.answered_at IS NULL AND s.withdrawn_at IS NULL ORDER BY s.id DESC LIMIT 200',
            [':tenant_id' => $tenantId]
        ));
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        return $this->present($this->row($tenantId, $id));
    }

    /**
     * @param array<string, mixed> $data `template_id`; `contact_id` or `deal_id`; `title`, `language`
     * @return array{setup: array<string, mixed>, token: string} the link's token is answered once
     */
    public function create(int $tenantId, ?int $actor, array $data, ?DealViewer $viewer = null): array
    {
        if (!is_int($data['template_id'] ?? null)) {
            throw ProposalsRejectedException::field('template_id', 'Choose a template', code: 'choose_template');
        }
        $template = $this->catalog->template($tenantId, $data['template_id']);
        if (!$this->askable($tenantId, $template)) {
            throw ProposalsRejectedException::field('template_id', 'This template has no questions to send', code: 'no_questions');
        }
        $who = $this->proposals->customer($tenantId, $data, $viewer);
        $title = $data['title'] ?? '';
        if (!is_string($title) || mb_strlen(trim($title)) > 200) {
            throw ProposalsRejectedException::field('title', 'The title is at most 200 characters', code: 'text_long', more: ['max' => 200]);
        }
        $token = PublicToken::make(32);
        $id = $this->db->insert(
            'INSERT INTO prop_setup_links (tenant_id, template_id, contact_id, deal_id, title, language, token_hash, expires_at, created_by_profile_id, created_at, updated_at)
             VALUES (:tenant_id, :template_id, :contact_id, :deal_id, :title, :language, :hash, :expires, :actor, :now, :now2)',
            [
                ':tenant_id' => $tenantId, ':template_id' => $template['id'], ':contact_id' => $who['contact_id'], ':deal_id' => $who['deal_id'], ':title' => trim($title),
                ':language' => Proposals::language($data['language'] ?? 'en'), ':hash' => PublicToken::hash($token), ':expires' => $this->expiry(), ':actor' => $actor,
                ':now' => $this->stamp(), ':now2' => $this->stamp(),
            ]
        );

        return ['setup' => $this->get($tenantId, $id), 'token' => $token];
    }

    /**
     * A new link, for {@see self::DAYS} days from now; the old one stops working.
     *
     * @return array{setup: array<string, mixed>, token: string}
     */
    public function newLink(int $tenantId, int $id): array
    {
        $this->waiting($tenantId, $id);
        $token = PublicToken::make(32);
        $this->db->run(
            'UPDATE prop_setup_links SET token_hash = :hash, expires_at = :expires, updated_at = :now WHERE tenant_id = :tenant_id AND id = :id',
            [':hash' => PublicToken::hash($token), ':expires' => $this->expiry(), ':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id]
        );

        return ['setup' => $this->get($tenantId, $id), 'token' => $token];
    }

    /** The customer's link stops working. */
    public function withdraw(int $tenantId, int $id): void
    {
        $this->waiting($tenantId, $id);
        $this->db->run(
            'UPDATE prop_setup_links SET withdrawn_at = :at, updated_at = :now WHERE tenant_id = :tenant_id AND id = :id AND answered_at IS NULL',
            [':at' => $this->stamp(), ':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id]
        );
    }

    // ── the customer's side ──────────────────────────────────────────────

    /**
     * The workspace and questions a link opens, or null when it is unknown,
     * withdrawn or expired. An answered one still opens, to say so.
     *
     * @return array{tenant_id: int, setup_id: int}|null
     */
    public function byToken(string $raw): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $raw) !== 1) {
            return null;
        }
        // @tenant-guard-ignore: the customer's link — this read is what RESOLVES the tenant, from a 256-bit token stored only as its hash under a global unique index, on a path where the caller has no account. Every later read and write binds the tenant_id it returns. Mirrors ProposalAnswers::byToken().
        $row = $this->db->one('SELECT tenant_id, id, expires_at, withdrawn_at, answered_at FROM prop_setup_links WHERE token_hash = :hash LIMIT 1', [':hash' => PublicToken::hash($raw)]);
        if ($row === null || $row['withdrawn_at'] !== null || ($row['answered_at'] === null && $this->expired($row['expires_at']))) {
            return null;
        }

        return ['tenant_id' => (int) $row['tenant_id'], 'setup_id' => (int) $row['id']];
    }

    /**
     * What the customer sees: the questions, without what an answer adds.
     *
     * @return array<string, mixed>
     */
    public function page(int $tenantId, int $id): array
    {
        $row = $this->row($tenantId, $id);
        $questions = $row['answered_at'] === null ? $this->questions($tenantId, $row) : [];

        return [
            'status' => $row['answered_at'] === null ? 'open' : 'answered', 'title' => (string) $row['title'], 'language' => (string) $row['language'],
            'contact_name' => (string) $row['contact_name'], 'expires_at' => (string) $row['expires_at'], 'version' => GuidedQuestions::version($questions),
            'questions' => array_map(static fn (array $q): array => array_merge($q, [
                'answers' => array_map(static fn (array $a): array => ['key' => $a['key'], 'text' => $a['text'], 'hint' => $a['hint']], $q['answers']),
            ]), $questions),
        ];
    }

    /**
     * The customer's answers, once: a draft for the person who sent the link.
     *
     * @param array<string, mixed> $data `answers`, `version` (of the questions they saw), `name`, `note`
     * @return array<string, mixed> the page, answered
     */
    public function answer(int $tenantId, int $id, array $data): array
    {
        $row = $this->row($tenantId, $id);
        if ($row['answered_at'] !== null) {
            throw self::alreadyAnswered();
        }
        $questions = $this->questions($tenantId, $row);
        if (($data['version'] ?? null) !== GuidedQuestions::version($questions)) {
            throw GuidedQuestions::changed();
        }
        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        if ($name === '' || mb_strlen($name) > 200) {
            throw ProposalsRejectedException::field('name', 'Write your name');
        }
        $note = is_string($data['note'] ?? null) ? trim($data['note']) : '';
        if (mb_strlen($note) > 1000) {
            throw ProposalsRejectedException::field('note', 'The note is at most 1,000 characters');
        }
        $answers = $data['answers'] ?? [];
        GuidedQuestions::answered($questions, $answers);

        $actor = InventoryDb::int($row['created_by_profile_id']);
        $proposalId = $this->db->transaction(function () use ($tenantId, $id, $row, $actor, $answers, $name, $note): int {
            // The first answer wins: whoever marks it answered makes the draft.
            $claimed = $this->db->run(
                'UPDATE prop_setup_links SET answered_at = :at, updated_at = :now WHERE tenant_id = :tenant_id AND id = :id AND answered_at IS NULL AND withdrawn_at IS NULL',
                [':at' => $this->stamp(), ':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id]
            );
            if ($claimed->rowCount() !== 1) {
                throw self::alreadyAnswered();
            }
            try {
                $made = $this->proposals->create($tenantId, $actor, [
                    'template_id' => (int) $row['template_id'], 'contact_id' => (int) $row['contact_id'], 'deal_id' => InventoryDb::int($row['deal_id']),
                    'title' => (string) $row['title'], 'language' => (string) $row['language'], 'answers' => $answers,
                ], ['answered_by' => $name, 'answer_note' => $note]);
            } catch (ProposalsRejectedException $e) {
                // The business changed something since, such as archiving the customer: not for the customer to put right.
                ScrubbedErrorLog::failure('[SetupLinks] the answers of setup ' . $id . ' could not become a draft', $e);
                throw new ProposalsRejectedException(self::CLOSED, 404);
            }
            $this->db->run(
                'UPDATE prop_setup_links SET proposal_id = :proposal_id WHERE tenant_id = :tenant_id AND id = :id',
                [':proposal_id' => $made['proposal']['id'], ':tenant_id' => $tenantId, ':id' => $id]
            );

            return (int) $made['proposal']['id'];
        });
        $payload = [
            'tenant_id' => $tenantId, 'setup_id' => $id, 'proposal_id' => $proposalId, 'template_id' => (int) $row['template_id'],
            'contact_id' => (int) $row['contact_id'], 'deal_id' => InventoryDb::int($row['deal_id']), 'created_by_profile_id' => $actor,
        ];
        try {
            $this->hooks?->dispatch(Events::PROPOSALS_SETUP_ANSWERED, $payload);
            $this->hooks?->dispatchAsync(Events::PROPOSALS_SETUP_ANSWERED_ASYNC, $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[proposals] telling others about ' . Events::PROPOSALS_SETUP_ANSWERED . ' failed', $e);
        }

        return $this->page($tenantId, $id);
    }

    // ── rows ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function row(int $tenantId, int $id): array
    {
        return $this->db->one(self::SELECT . ' WHERE s.tenant_id = :tenant_id AND s.id = :id', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw ProposalsRejectedException::notFound('These questions are');
    }

    private function waiting(int $tenantId, int $id): void
    {
        $row = $this->row($tenantId, $id);
        if ($row['answered_at'] !== null) {
            throw ProposalsRejectedException::conflict('The customer has already answered', 'answered');
        }
        if ($row['withdrawn_at'] !== null) {
            throw ProposalsRejectedException::conflict('These questions were withdrawn. Send them again instead', 'withdrawn');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return list<Question>
     */
    private function questions(int $tenantId, array $row): array
    {
        $template = $this->catalog->template($tenantId, (int) $row['template_id']);
        if (!$this->askable($tenantId, $template)) {
            throw new ProposalsRejectedException(self::CLOSED, 404);
        }

        return $template['questions'];
    }

    /** @param array<string, mixed> $template */
    private function askable(int $tenantId, array $template): bool
    {
        return $template['questions'] !== [] && $template['archived_at'] === null && $this->db->one(
            'SELECT id FROM prop_catalogs WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL',
            [':tenant_id' => $tenantId, ':id' => $template['catalog_id']]
        ) !== null;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function present(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'title' => (string) $r['title'], 'template_id' => (int) $r['template_id'], 'template_names' => ProposalText::decode($r['template_names']),
            'contact_id' => (int) $r['contact_id'], 'contact_name' => (string) $r['contact_name'], 'contact_email' => (string) ($r['contact_email'] ?? ''),
            'deal_id' => InventoryDb::int($r['deal_id']), 'deal_title' => is_string($r['deal_title']) ? $r['deal_title'] : null, 'language' => (string) $r['language'],
            'status' => match (true) {
                $r['answered_at'] !== null => 'answered',
                $r['withdrawn_at'] !== null => 'withdrawn',
                $this->expired($r['expires_at']) => 'expired',
                default => 'waiting',
            },
            'expires_at' => (string) $r['expires_at'], 'proposal_id' => InventoryDb::int($r['proposal_id']),
            'created_by_name' => is_string($r['created_by_name']) ? $r['created_by_name'] : null, 'created_at' => (string) $r['created_at'],
        ];
    }

    private static function alreadyAnswered(): ProposalsRejectedException
    {
        return ProposalsRejectedException::conflict('These questions are already answered', 'answered');
    }

    private function expired(mixed $at): bool
    {
        return new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC')) <= ($this->now)();
    }

    private function expiry(): string
    {
        return ($this->now)()->modify('+' . self::DAYS . ' days')->format('Y-m-d H:i:s');
    }

    private function stamp(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }
}
