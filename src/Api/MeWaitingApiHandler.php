<?php

declare(strict_types=1);

namespace Whity\Api;

use Throwable;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentProposalsInboxSource;
use Whity\Core\Agent\AgentQuestionRepository;
use Whity\Core\Agent\AgentQuestionsInboxSource;
use Whity\Core\Agent\AskerName;
use Whity\Core\Agent\ProposalSubjects;
use Whity\Core\Dashboard\ListOrders;
use Whity\Core\Inbox\InboxAggregate;
use Whity\Core\Inbox\InboxSourceRegistry;
use Whity\Core\Inbox\OldestFirst;
use Whity\Core\Inbox\VisibleInboxSources;
use Whity\Core\Inbox\WaitsForOthers;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Inbox\InboxCursor;
use Whity\Sdk\Inbox\InboxItem;

/**
 * What is waiting for the caller, in one list (WHIT-872, design 2.9 H.2): every
 * inbox source, their agent proposals and what assistants ask them (WHIT-2274).
 *
 *   GET /api/me/waiting?limit=6         the oldest rows
 *   GET /api/me/waiting?order=chosen    what the app shows: every row, a page at a time
 *
 * `GET /api/me/inbox` refuses an unsourced request until someone decides the three
 * questions #881 names for an aggregate. This route is that decision, and that
 * endpoint keeps its contract:
 *
 *  1. ORDER: oldest first, across every source, unless the caller asks for
 *     a list in pages, as every screen of the app does.
 *  2. FAILURE: one source failing doesn't blank the list. Its key is named in
 *     `unavailable` and the rest is served, so a client can say the list is
 *     incomplete rather than show "nothing is waiting".
 *  3. PAGES: none. It answers with the oldest `limit` rows and the real totals. A
 *     person who wants the rest opens Inbox.
 *
 * WHAT THE APP SHOWS (`order=chosen`, WHIT-1816, H.2, M.43): the Inbox, Home,
 * easy mode and the command search
 * ---------------------------------------------------------------------------
 * The same rows, urgent first and then the newest, paged by an opaque `cursor`
 * ({@see InboxAggregate}), or for a person or workspace that chose so, urgent
 * first and then the longest waiting (WHIT-2151, {@see ListOrders}); `order` in
 * the answer says which. `order=newest` and `order=oldest` ask for one by name.
 * What was dealt with is always newest first. `source` keeps one kind; `state=done` lists what the
 * person has dealt with instead. `types` says which kinds the list has and how
 * many of each, and `counts` is always what waits, so the menu, the tabs, the
 * filter and the list can't disagree. In both orders a person sees only the
 * sources {@see VisibleInboxSources} says they have.
 *
 * Session-gated and self-scoped like the rest of `/api/me`: every read takes the
 * caller's own tenant and profile, so it can answer for nobody else. It stays off
 * the MCP surface because it carries proposals, which an agent must not read back
 * or decide ({@see AgentProposalsApiHandler}), and questions, which it must not answer.
 */
final class MeWaitingApiHandler
{
    private const DEFAULT_LIMIT = 6;
    private const MAX_LIMIT = 200;

    private const PAGE_LIMIT = 25;

    /** The name proposals go by in `unavailable`, beside the inbox source keys. */
    private const PROPOSALS_KEY = AgentProposalsInboxSource::KEY;

    private readonly VisibleInboxSources $visible;

    public function __construct(
        InboxSourceRegistry $sources,
        private readonly AgentProposalRepository $proposals,
        private readonly ?AgentAssignmentRepository $assignments = null,
        // WHIT-1641: what each proposal acts on, in one line.
        private readonly ?ProposalSubjects $subjects = null,
        /** @var (\Closure(): list<string>)|null The page ids hidden here (#2386). */
        ?\Closure $hiddenPages = null,
        /** @var (\Closure(): array<string, mixed>)|null Each tool's plain name, for the Arabic screens (WHIT-867). */
        private readonly ?\Closure $toolInfo = null,
        /** WHIT-2151: the order each person chose. Without it, newest first. */
        private readonly ?ListOrders $orders = null,
        /** WHIT-2154: each proposal's kind and amount, and whether it can wait before it goes. */
        private readonly ?\Whity\Core\Agent\ProposalChecks $checks = null,
        /** WHIT-2274: what assistants ask the person. */
        private readonly ?AgentQuestionRepository $questions = null,
        /** WHIT-2341: who and which role, in place of the operation's name. */
        private readonly ?\Whity\Core\Agent\ProposalSentences $sentences = null,
    ) {
        $this->visible = new VisibleInboxSources($sources, $hiddenPages);
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor    = $request->user;
        $profile  = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $profile === null) {
            return Response::error('Unauthenticated', 401);
        }

        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        $query += $_GET;
        if (in_array($query['order'] ?? null, [ListOrders::CHOSEN, ...ListOrders::ORDERS], true)) {
            return $this->inPages($tenantId, $profile, $query);
        }
        $requested = $query['limit'] ?? null;
        $limit = is_string($requested) && ctype_digit($requested)
            ? max(1, min((int) $requested, self::MAX_LIMIT))
            : self::DEFAULT_LIMIT;

        $rows = [];
        $unavailable = [];
        $inboxTotal = 0;
        $proposalTotal = 0;

        foreach ($this->visible->for($tenantId, $profile) as $key => $source) {
            try {
                $total = $source->count($tenantId, $profile, true);
                // A source lists newest first, so its oldest rows are its last page.
                $items = $source->list($tenantId, $profile, true, $limit, max(0, $total - $limit));
            } catch (Throwable $e) {
                error_log("[MeWaitingApiHandler] inbox source {$key} failed: " . $e->getMessage());
                $unavailable[] = $key;
                continue;
            }
            $inboxTotal += $total;
            foreach ($items as $item) {
                $rows[] = self::inboxRow($key, $item);
            }
        }

        try {
            $proposalTotal = $this->proposals->countWaiting($tenantId, $profile);
            $rows = [...$rows, ...$this->proposalRows($tenantId, $this->proposals->oldestWaiting($tenantId, $profile, $limit))];
        } catch (Throwable $e) {
            error_log('[MeWaitingApiHandler] agent proposals failed: ' . $e->getMessage());
            $unavailable[] = self::PROPOSALS_KEY;
        }

        $questionTotal = 0;
        try {
            // All of them: a connection has sixty at most.
            $asked = $this->questions?->waitingFor($tenantId, $profile) ?? [];
            $questionTotal = count($asked);
            $rows = [...$rows, ...$this->questionRows($tenantId, $asked)];
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[MeWaitingApiHandler] questions failed', $e);
            $unavailable[] = AgentQuestionsInboxSource::KEY;
        }

        usort($rows, static function (array $a, array $b): int {
            return [(int) strtotime($a['at']), $a['key']] <=> [(int) strtotime($b['at']), $b['key']];
        });

        return Response::json([
            'data'        => array_slice($rows, 0, $limit),
            'counts'      => ['inbox' => $inboxTotal, 'proposals' => $proposalTotal, 'questions' => $questionTotal, 'total' => $inboxTotal + $proposalTotal + $questionTotal],
            'unavailable' => $unavailable,
        ], 200);
    }

    /**
     * The Inbox's list: urgent first, then the newest or the longest waiting, a page at a time.
     *
     * @param array<mixed> $query
     */
    private function inPages(int $tenantId, int $profile, array $query): Response
    {
        $done = ($query['state'] ?? null) === 'done';
        $limit = is_string($query['limit'] ?? null) && ctype_digit($query['limit']) ? (int) $query['limit'] : self::PAGE_LIMIT;

        $order = match (true) {
            $done => ListOrders::NEWEST,
            $query['order'] === ListOrders::CHOSEN => $this->orders?->of($tenantId, $profile, ListOrders::INBOX) ?? ListOrders::NEWEST,
            default => $query['order'],
        };
        $cursor = null;
        $place = null;
        $rawCursor = $query['cursor'] ?? '';
        if ($rawCursor !== '') {
            $cursor = is_string($rawCursor) ? InboxCursor::decode($rawCursor) : null;
            $place = is_string($rawCursor) && !$done ? OldestFirst::decode($rawCursor) : null;
            // A list goes on in the order it began, also when the person chose another one since.
            if ($query['order'] === ListOrders::CHOSEN) {
                $order = $place !== null ? ListOrders::OLDEST : ListOrders::NEWEST;
            }
            if (($order === ListOrders::OLDEST ? $place : $cursor) === null) {
                return Response::error("'cursor' is not one this endpoint returned. Start again without it.", 422);
            }
        }

        $all = $this->visible->for($tenantId, $profile) + [self::PROPOSALS_KEY => new AgentProposalsInboxSource($this->proposals)]
            + ($this->questions !== null ? [AgentQuestionsInboxSource::KEY => new AgentQuestionsInboxSource($this->questions)] : []);
        $only = $query['source'] ?? '';
        // A kind this person doesn't have, or a typo: said, never shown as an empty list.
        if ($only !== '' && (!is_string($only) || !isset($all[$only]))) {
            return Response::error("'source' names no kind of item you have.", 422);
        }

        $open = [];
        $types = [];
        $failed = [];
        foreach ($all as $key => $source) {
            try {
                $open[$key] = $source->count($tenantId, $profile, true);
                $count = $done ? max(0, $source->count($tenantId, $profile, false) - $open[$key]) : $open[$key];
            } catch (Throwable $e) {
                error_log("[MeWaitingApiHandler] inbox source {$key} failed: " . $e->getMessage());
                $failed[] = $key;
                continue;
            }
            if ($count > 0 || $key === $only) {
                $types[] = ['key' => $key, 'label' => $source->label(), 'count' => $count];
            }
        }

        // What they hold but waits for somebody else, once, with the first page (WHIT-2355).
        $others = [];
        foreach (!$done && $rawCursor === '' ? $all : [] as $key => $source) {
            if (!$source instanceof WaitsForOthers || ($only !== '' && $only !== $key)) {
                continue;
            }
            try {
                foreach ($source->withOthers($tenantId, $profile, self::MAX_LIMIT) as $item) {
                    $others[] = self::inboxRow($key, $item);
                }
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure("[MeWaitingApiHandler] inbox source {$key} failed", $e);
                $failed[] = $key;
            }
        }

        $aggregate = new InboxAggregate($only !== '' ? [$only => $all[$only]] : $all);
        $page = $order === ListOrders::OLDEST
            ? $aggregate->oldest($tenantId, $profile, $place, $limit)
            : $aggregate->page($tenantId, $profile, !$done, $cursor, $limit, $done);

        $proposals = [];
        $questions = [];
        foreach ($page['items'] as $row) {
            if ($row['source'] === self::PROPOSALS_KEY) {
                $proposals[] = $row['item']->meta['proposal'];
            } elseif ($row['source'] === AgentQuestionsInboxSource::KEY) {
                $questions[] = $row['item']->meta['question'];
            }
        }
        $presented = array_column([...$this->proposalRows($tenantId, $proposals), ...$this->questionRows($tenantId, $questions)], null, 'key');
        $total = array_sum($open);
        $asked = $open[self::PROPOSALS_KEY] ?? 0;
        $questioned = $open[AgentQuestionsInboxSource::KEY] ?? 0;

        return Response::json([
            'data'        => array_map(
                static fn (array $row): array => match ($row['source']) {
                    self::PROPOSALS_KEY => $presented['proposal:' . $row['item']->id],
                    AgentQuestionsInboxSource::KEY => $presented['question:' . $row['item']->id],
                    default => self::inboxRow($row['source'], $row['item']),
                },
                $page['items']
            ),
            'counts'      => ['inbox' => $total - $asked - $questioned, 'proposals' => $asked, 'questions' => $questioned, 'total' => $total],
            'types'       => $types,
            'with_others' => $others,
            'order'       => $order,
            'next_cursor' => $page['next'],
            'unavailable' => array_values(array_unique([...$failed, ...$page['unavailable']])),
            'truncated'   => $page['truncated'],
        ], 200);
    }

    /**
     * Proposals as rows, each with who asked, what it acts on and what its tool does.
     *
     * @param list<array<string, mixed>> $proposals
     * @return list<array{key: string, kind: string, at: string, source: string, proposal: array<string, mixed>}>
     */
    private function proposalRows(int $tenantId, array $proposals): array
    {
        if ($proposals === []) {
            return [];
        }
        $principals = array_map(static fn (array $row): string => (string) $row['agent_principal_id'], $proposals);
        $names = $this->proposals->agentNames($tenantId, $principals);
        $paused = $this->assignments?->pausedPrincipals($principals, $tenantId) ?? [];
        $subjects = $this->subjects?->for($tenantId, $proposals) ?? [];
        $tools = $this->toolInfo !== null ? ($this->toolInfo)() : [];

        return array_map(fn (array $proposal): array => [
            'key'      => 'proposal:' . $proposal['id'],
            'kind'     => 'proposal',
            'at'       => (string) $proposal['created_at'],
            'source'   => self::PROPOSALS_KEY,
            'proposal' => $this->said($tenantId, $proposal, AgentProposalsApiHandler::present(
                $proposal,
                $names,
                null,
                in_array((string) $proposal['agent_principal_id'], $paused, true),
                $subjects[(int) $proposal['id']] ?? null,
            ) + ['toolInfo' => $tools[$proposal['tool']] ?? null] + ($this->checks?->of($proposal) ?? [])),
        ], $proposals);
    }

    /**
     * @param array<string, mixed> $proposal
     * @param array<string, mixed> $card
     * @return array<string, mixed>
     */
    private function said(int $tenantId, array $proposal, array $card): array
    {
        return $this->sentences?->onto($card, $tenantId, $proposal) ?? $card;
    }

    /**
     * Questions as rows. Each has an `item` too, so an app that doesn't know
     * questions yet shows one as anything else that waits.
     *
     * @param list<array<string, mixed>> $questions
     * @return list<array{key: string, kind: string, at: string, source: string, question: array<string, mixed>, item: array<string, mixed>}>
     */
    private function questionRows(int $tenantId, array $questions): array
    {
        $names = $this->proposals->agentNames($tenantId, array_column($questions, 'agent_principal_id'));

        return array_map(static function (array $question) use ($names): array {
            $shown = AgentQuestionsApiHandler::present($question, $names);

            return [
                'key'      => 'question:' . $question['id'],
                'kind'     => 'question',
                'at'       => $question['created_at'],
                'source'   => AgentQuestionsInboxSource::KEY,
                'question' => $shown,
                'item'     => (new InboxItem(
                    id: (string) $question['id'],
                    title: $question['question'],
                    subtitle: $shown['agent']['name'] === null ? null : AskerName::beside($shown['agent']['name'], $question['asked_as']),
                    timestamp: $question['created_at'],
                    status: $question['status'],
                    resourceType: AgentQuestionsInboxSource::RESOURCE,
                    resourceId: (string) $question['id'],
                    urgent: $question['urgent'],
                ))->toArray(),
            ];
        }, $questions);
    }

    /** @return array{key: string, kind: string, at: string, source: string, item: array<string, mixed>} */
    private static function inboxRow(string $source, InboxItem $item): array
    {
        return [
            'key'    => $source . ':' . $item->id,
            'kind'   => 'inbox',
            'at'     => $item->timestamp,
            'source' => $source,
            'item'   => $item->toArray(),
        ];
    }
}
