<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentQuestionRepository;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\SignedInPerson;

/**
 * A person reads and answers what an assistant asked them (WHIT-2274).
 *
 *   GET  /api/me/agent-questions/{id}          one question, whatever became of it
 *   POST /api/me/agent-questions/{id}/answer   { option, note? }: answer it, or change the
 *                                              answer while the assistant hasn't read it
 *   POST /api/me/agent-questions/{id}/later    { until }: out of the list until then
 *
 * What waits is in `GET /api/me/waiting`, with everything else that does.
 *
 * ONLY THE PERSON, signed in: never an AI app, an agent or an API key, also not
 * another app of the same person. An assistant that could answer would be asking
 * itself. The routes are not on the MCP surface either.
 */
final class AgentQuestionsApiHandler
{
    public const NOTE_MAX = 1000;

    /** The longest a question may be put off. */
    public const LATER_MAX_SECONDS = 31 * 86400;

    public function __construct(
        private readonly AgentQuestionRepository $questions,
        private readonly AgentProposalRepository $proposals,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $found = $this->found($request, $params);

        return $found instanceof Response ? $found : $this->presented($found);
    }

    /** @param array<string, string> $params */
    public function answer(Request $request, array $params = []): Response
    {
        $question = $this->found($request, $params);
        if ($question instanceof Response) {
            return $question;
        }
        $body = json_decode($request->getBody(), true);
        $option = is_array($body) ? ($body['option'] ?? null) : null;
        if (!is_int($option) || !isset($question['options'][$option])) {
            return Response::error("'option' is the number of one of the question's options, counted from 0.", 422);
        }
        $note = $body['note'] ?? null;
        if ($note !== null && (!is_string($note) || !mb_check_encoding($note, 'UTF-8') || mb_strlen(trim($note)) > self::NOTE_MAX)) {
            return Response::error("'note' is text of at most " . self::NOTE_MAX . ' characters.', 422);
        }
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        if ($question['status'] === AgentQuestionRepository::OPEN && $this->gone($question)) {
            return Response::error('This assistant can no longer read your answer.', 409, ['code' => 'assistant_gone']);
        }
        if (!$this->questions->answer($question['tenant_id'], $question['profile_id'], $question['id'], $option, $note)) {
            $now = $this->questions->find($question['tenant_id'], $question['profile_id'], $question['id']);

            return $now !== null && $now['read_at'] !== null
                ? Response::error('The assistant has read your answer, so it can no longer be changed.', 409, ['code' => 'already_read'])
                : Response::error('The assistant took this question back.', 409, ['code' => 'taken_back']);
        }
        $this->audit?->record('agent.question.answered', [
            'tenant_id'     => $question['tenant_id'],
            'actor_user_id' => $question['profile_id'],
            'target_type'   => 'agent_question',
            'target_id'     => $question['id'],
            'metadata'      => ['changed' => $question['status'] === AgentQuestionRepository::ANSWERED],
        ]);

        return $this->again($question);
    }

    /** @param array<string, string> $params */
    public function later(Request $request, array $params = []): Response
    {
        $question = $this->found($request, $params);
        if ($question instanceof Response) {
            return $question;
        }
        $body = json_decode($request->getBody(), true);
        $until = is_array($body) ? ($body['until'] ?? null) : null;
        $at = is_string($until) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $until) === 1 ? strtotime($until) : false;
        if ($at === false || $at <= time() || $at > time() + self::LATER_MAX_SECONDS) {
            return Response::error("'until' is a time to come, within a month, with its time zone.", 422);
        }
        if (!$this->questions->later($question['tenant_id'], $question['profile_id'], $question['id'], gmdate('Y-m-d H:i:s', $at))) {
            return Response::error('This question no longer waits.', 409, ['code' => 'not_waiting']);
        }

        return $this->again($question);
    }

    /**
     * What a screen shows of a question. The asker's id stays on the server: a
     * person sees a name.
     *
     * @param array<string, mixed>                                $question
     * @param array<string, array{name: string, nameAr: ?string}> $names by principal id
     * @return array<string, mixed>
     */
    public static function present(array $question, array $names, bool $gone = false): array
    {
        return [
            'id'           => $question['id'],
            'agent'        => $names[$question['agent_principal_id']] ?? ['name' => null, 'nameAr' => null],
            // What the assistant calls itself. A label: always shown after the name above.
            'askedAs'      => $question['asked_as'] !== '' ? $question['asked_as'] : null,
            // Open, and nobody could read the answer: shown as over, not as waiting.
            'status'       => $gone && $question['status'] === AgentQuestionRepository::OPEN ? 'closed' : $question['status'],
            'question'     => $question['question'],
            'reason'       => $question['reason'],
            'options'      => $question['options'],
            'suggested'    => $question['suggested'],
            'suggestedWhy' => $question['suggested_why'],
            'notChecked'   => $question['not_checked'],
            'against'      => $question['reason_against'],
            'link'         => $question['link'],
            'dueAt'        => self::utc($question['due_at']),
            'urgent'       => $question['urgent'],
            'answer'       => $question['answer'],
            'note'         => $question['note'],
            'answeredAt'   => self::utc($question['answered_at']),
            'readAt'       => self::utc($question['read_at']),
            'laterUntil'   => self::utc($question['snoozed_until']),
            'createdAt'    => self::utc($question['created_at']),
        ];
    }

    private static function utc(?string $stored): ?string
    {
        $at = $stored === null ? false : strtotime($stored . ' UTC');

        return $at === false ? null : gmdate('Y-m-d\TH:i:s\Z', $at);
    }

    /** @param array<string, mixed> $question */
    private function gone(array $question): bool
    {
        return $this->questions->askerIsGone($question['tenant_id'], $question['profile_id'], $question['agent_principal_id']);
    }

    /** @param array<string, mixed> $question */
    private function again(array $question): Response
    {
        $now = $this->questions->find($question['tenant_id'], $question['profile_id'], $question['id']);

        return $now === null ? Response::error('Question not found', 404) : $this->presented($now);
    }

    /** @param array<string, mixed> $question */
    private function presented(array $question): Response
    {
        $names = $this->proposals->agentNames($question['tenant_id'], [$question['agent_principal_id']]);

        return Response::json(['data' => self::present($question, $names, $this->gone($question))], 200);
    }

    /**
     * The question, for the signed-in person it was asked. Anybody else's answers 404.
     *
     * @param array<string, string> $params
     * @return array<string, mixed>|Response
     */
    private function found(Request $request, array $params): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        $profile  = is_object($request->user) ? ($request->user->profile_id ?? null) : null;
        if ($tenantId === null || !is_int($profile)) {
            return Response::error('Unauthenticated', 401);
        }
        if (!SignedInPerson::is($request)) {
            return Response::error('Only a signed-in person can answer this.', 403, ['code' => 'person_only']);
        }

        return $this->questions->find($tenantId, $profile, (int) ($params['id'] ?? 0)) ?? Response::error('Question not found', 404);
    }
}
