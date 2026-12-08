<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\Print\ProposalDocuments;
use Whity\Core\Proposals\Print\ProposalFacts;
use Whity\Core\Sales\TradingEmails;

/**
 * Sending a proposal all the way to its customer (WHIT-1480, design section
 * 44 §10.1): it is frozen and its quotes go out ({@see Proposals::send()}),
 * its paper is issued with the scope link's QR, and the customer gets an
 * email with their link. The one path for the screen and for plugins.
 *
 * The paper and the email are best effort: the proposal has gone out either
 * way, and the answer says what was made.
 */
final class ProposalDelivery
{
    /** @param \Closure(int, int): ActingAs $actingAs workspace, person */
    public function __construct(
        private readonly Proposals $proposals,
        private readonly string $appBase,
        private readonly ?ProposalDocuments $documents = null,
        private readonly ?TradingEmails $emails = null,
        private readonly ?\Closure $actingAs = null,
    ) {
    }

    /**
     * @return array{proposal: array<string, mixed>, sent: bool, link: ?string, document_id: ?int, emailed: bool}
     * @throws ProposalsRejectedException
     */
    public function send(int $tenantId, int $id, ?int $actor, bool $confirmStale = false, bool $email = true): array
    {
        $sent = $this->proposals->send($tenantId, $id, $actor, $confirmStale);
        if ($sent['token'] === null || $sent['scope_token'] === null) {
            return ['proposal' => $sent['proposal'], 'sent' => false, 'link' => null, 'document_id' => null, 'emailed' => false];
        }
        $link = $this->link($sent['token']);
        $documentId = null;
        if ($this->documents !== null && $this->actingAs !== null && $actor !== null) {
            try {
                $documentId = $this->documents->issueSent(($this->actingAs)($tenantId, $actor), $id, $this->scopeLink($sent['scope_token']));
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[ProposalDelivery] the paper of proposal ' . $id . ' could not be made', $e);
            }
        }

        return [
            'proposal' => $documentId === null ? $sent['proposal'] : $this->proposals->get($tenantId, $id), 'sent' => true, 'link' => $link,
            'document_id' => $documentId, 'emailed' => $email && $this->email($tenantId, $sent['proposal'], $link),
        ];
    }

    /** A new customer link; the old one stops working. The paper keeps its scope link. */
    public function newLink(int $tenantId, int $id): string
    {
        return $this->link($this->proposals->newLink($tenantId, $id));
    }

    /**
     * A template's questions, to the customer (WHIT-1488).
     *
     * @param array<string, mixed> $setup as {@see SetupLinks::get()} answers it
     * @return array{link: string, emailed: bool}
     */
    public function questions(int $tenantId, array $setup, string $token, bool $email): array
    {
        $link = rtrim($this->appBase, '/') . '/proposal-questions/' . $token;

        return ['link' => $link, 'emailed' => $email && $this->emails !== null && (string) $setup['contact_email'] !== '' && $this->emails->proposalQuestions($tenantId, (string) $setup['contact_email'], [
            'title' => (string) $setup['title'], 'customer' => (string) $setup['contact_name'], 'language' => (string) $setup['language'], 'open_until' => substr((string) $setup['expires_at'], 0, 10),
        ], $link)];
    }

    private function link(string $token): string
    {
        return rtrim($this->appBase, '/') . '/proposal/' . $token;
    }

    private function scopeLink(string $token): string
    {
        return rtrim($this->appBase, '/') . '/proposal-scope/' . $token;
    }

    /** @param array<string, mixed> $p */
    private function email(int $tenantId, array $p, string $link): bool
    {
        $to = (string) $p['contact_email'];
        if ($this->emails === null || $to === '') {
            return false;
        }
        $phases = array_values(array_filter(array_map(static fn (array $c): array => ProposalFacts::both($c['names']), $p['contracts']), static fn (array $n): bool => $n['en'] !== ''));

        return $this->emails->proposal($tenantId, $to, [
            'number' => (string) $p['number'], 'title' => (string) $p['title'], 'customer' => (string) $p['contact_name'], 'language' => (string) $p['language'],
            'phases' => count($phases), 'total_minor' => (int) $p['totals']['total_minor'], 'currency' => (string) $p['currency'], 'valid_until' => (string) $p['valid_until'],
        ], $link);
    }
}
