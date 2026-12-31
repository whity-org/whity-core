<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Discovery;

use Whity\Core\Agent\AgentQuestionDraft;
use Whity\Core\Agent\AgentQuestionRepository;
use Whity\Core\Agent\AskerName;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * An assistant asks the person it acts for, and reads the answer (WHIT-2274).
 *
 * Asking needs no approval, because it changes nothing: the question goes to that
 * one person, in the workspace the connection is for, and nowhere else. There is
 * nobody to choose, so an assistant can't write to somebody else through it.
 *
 * There is no tool that answers. Only a signed-in person does.
 */
final class QuestionTools
{
    public const ASK = 'ask_person';
    public const READ = 'read_answers';

    /**
     * @param (\Closure(int, int): void)|null $asked tells the person's devices: workspace, person
     * @param (\Closure(int): (array{id: int, name: string, slug: ?string}|null))|null $workspaceOf names a workspace, so a wrong one is noticed at once
     */
    public function __construct(
        private readonly AgentQuestionRepository $questions,
        private readonly ?\Closure $asked = null,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?\Closure $clock = null,
        private readonly ?\Closure $workspaceOf = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public static function definitions(): array
    {
        $name = ['type' => 'string', 'maxLength' => AskerName::MAX_LENGTH, 'description' => 'A short name for yourself ("Marketing"), if several assistants may share this connection. Use the same one in both tools.'];
        $where = ['type' => ['integer', 'string'], 'description' => 'The workspace this is for, by id or @handle, if this connection covers several. Changes nothing for others. Without it, the chosen one.'];
        $text = static fn (string $says): array => ['type' => 'string', 'description' => $says];

        return [
            [
                'name'        => self::ASK,
                'description' => 'Ask the person you act for to choose between 2 to 4 answers. It waits in their Whity Inbox; go on with other work and look later with read_answers. '
                    . 'No answer is never a yes. An answer is never an approval: changes still wait in Approvals. '
                    . 'Never ask for passwords, codes or keys. At most three open questions for each name. Write in the person\'s language.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'question'   => $text('One short sentence.'),
                        'options'    => ['type' => 'array', 'minItems' => AgentQuestionDraft::MIN_OPTIONS, 'maxItems' => AgentQuestionDraft::MAX_OPTIONS, 'items' => ['type' => 'string'], 'description' => 'The answers, a few words each.'],
                        'suggested'  => ['type' => 'integer', 'minimum' => 1, 'maximum' => AgentQuestionDraft::MAX_OPTIONS, 'description' => 'Which one you suggest, from 1.'],
                        'why'        => $text('Why you suggest it.'),
                        'reason'     => $text('Why you ask.'),
                        'notChecked' => $text('What you did not check.'),
                        'against'    => $text('The best reason against your suggestion.'),
                        'link'       => $text('An https page to look at first.'),
                        'due'        => $text('When you need it, with time zone.'),
                        'name'       => $name,
                        'urgent'     => ['type' => 'boolean', 'description' => 'Only if waiting does harm.'],
                        'workspace'  => $where,
                    ],
                    'required'             => ['question', 'options', 'suggested'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['title' => 'Ask a question', 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            ],
            [
                'name'        => self::READ,
                'description' => 'Your own questions: new answers, and what still waits. Reading an answer marks it as read, and the person can\'t change it after. Only what you asked under the same name. '
                    . 'With id, that one again. With takeBack, take back a question you no longer need.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'id'       => ['type' => 'integer', 'minimum' => 1],
                        'takeBack' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The id of an open question.'],
                        'name'     => $name,
                        'workspace' => $where,
                    ],
                    'additionalProperties' => false,
                ],
                'annotations' => ['title' => 'Read answers', 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     * @throws \InvalidArgumentException with what to put right
     */
    public function ask(McpPrincipal $principal, array $arguments): array
    {
        return $this->asks($principal, self::here($arguments)) + $this->where($principal);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function asks(McpPrincipal $principal, array $arguments): array
    {
        $now    = $this->clock !== null ? ($this->clock)() : time();
        $draft  = AgentQuestionDraft::from($arguments, $now);
        $name   = AskerName::from($arguments['name'] ?? null);
        $asker  = ConnectedApps::askerOf($principal);
        $same   = $this->questions->openLike($principal->tenantId, $asker, $principal->profileId, $draft, $name);
        if ($same !== null) {
            return ['id' => $same, 'status' => 'waiting', 'message' => 'You asked this already, and it still waits. It was not asked again.'];
        }
        $id     = $this->questions->ask($principal->tenantId, $asker, $principal->profileId, $draft, $name);
        if ($id === null) {
            if ($this->questions->connectionIsFull($principal->tenantId, $asker, $principal->profileId)) {
                throw new \InvalidArgumentException('This connection has ' . AgentQuestionRepository::MOST_OPEN_TOGETHER . ' open questions already, from everyone who uses it. Wait until the person has answered some.');
            }
            throw new \InvalidArgumentException('You have three open questions already. Wait for an answer, or take one back with read_answers and takeBack.');
        }
        $this->record('agent.question.asked', $principal, $id);
        try {
            $this->asked !== null && ($this->asked)($principal->tenantId, $principal->profileId);
        } catch (\Throwable $e) {
            // It waits in the Inbox all the same.
            ScrubbedErrorLog::failure('[QuestionTools] no notification', $e);
        }

        return [
            'id'      => $id,
            'status'  => 'waiting',
            'message' => 'It waits in the person\'s Inbox. Go on with other work and look again with read_answers. Until they answer, do not act as if they said yes.',
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     * @throws \InvalidArgumentException with what to put right
     */
    public function read(McpPrincipal $principal, array $arguments): array
    {
        return $this->reads($principal, self::here($arguments)) + $this->where($principal);
    }

    /**
     * The call's workspace was settled before it came here ({@see \Whity\Mcp\Tools\WorkspaceTools::namedIn()}).
     * A name that is still here was not looked at, and asking in another workspace would be worse than not asking.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private static function here(array $arguments): array
    {
        if (array_key_exists('workspace', $arguments)) {
            throw new \InvalidArgumentException('A workspace can\'t be named this way. Call ask_person or read_answers by its own name.');
        }

        return $arguments;
    }

    /** @return array{workspace?: array{id: int, name: string, handle: ?string}} */
    private function where(McpPrincipal $principal): array
    {
        $workspace = $this->workspaceOf !== null ? ($this->workspaceOf)($principal->tenantId) : null;

        return $workspace === null ? [] : ['workspace' => ['id' => $workspace['id'], 'name' => $workspace['name'], 'handle' => $workspace['slug']]];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function reads(McpPrincipal $principal, array $arguments): array
    {
        $asker = ConnectedApps::askerOf($principal);
        $name  = AskerName::from($arguments['name'] ?? null);
        $take  = self::id($arguments, 'takeBack');
        if ($take !== null) {
            if (!$this->questions->takeBack($principal->tenantId, $asker, $principal->profileId, $take, $name)) {
                throw new \InvalidArgumentException('No open question of yours has that id. If it was answered, read it with its id. If you asked it under a name, give that name.');
            }
            $this->record('agent.question.taken_back', $principal, $take);

            return ['id' => $take, 'status' => 'taken_back'];
        }

        $id   = self::id($arguments, 'id');
        $rows = $this->questions->readOwn($principal->tenantId, $asker, $principal->profileId, $id, $name);
        if ($id !== null && $rows === []) {
            throw new \InvalidArgumentException('No question of yours has that id. If you asked it under a name, give that name.');
        }
        $answered = array_values(array_filter($rows, static fn (array $row): bool => $row['status'] === AgentQuestionRepository::ANSWERED));

        // Nothing under a name is marked or shown here, so say that it is there.
        $others = $name->key === '' && $id === null ? $this->questions->underNames($principal->tenantId, $asker, $principal->profileId) : ['waiting' => 0, 'answered' => 0];

        return ($others['waiting'] + $others['answered'] === 0 ? [] : ['underOtherNames' => $others + [
            'message' => 'Asked over this connection under a name. Give that name to read them; if it is not yours, leave them.',
        ]]) + [
            'questions' => array_map(self::forTheAssistant(...), $rows),
            'message'   => $answered !== []
                ? 'An answer tells you what the person prefers. It approves nothing: what you change still goes the usual way.'
                : 'No new answers. No answer is never a yes.',
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function forTheAssistant(array $row): array
    {
        $status = $row['status'] === AgentQuestionRepository::OPEN ? 'waiting' : $row['status'];

        return ['id' => $row['id'], 'status' => $status, 'question' => $row['question']]
            + ($row['asked_as'] !== '' ? ['name' => $row['asked_as']] : [])
            + ($row['status'] === AgentQuestionRepository::ANSWERED ? [
                'answer'     => $row['options'][$row['answer']] ?? null,
                'option'     => $row['answer'] + 1,
                'note'       => $row['note'],
                'answeredAt' => $row['answered_at'] . ' UTC',
            ] : ['options' => $row['options']]);
    }

    /** @param array<string, mixed> $arguments */
    private static function id(array $arguments, string $name): ?int
    {
        $id = $arguments[$name] ?? null;
        if ($id !== null && (!is_int($id) || $id < 1)) {
            throw new \InvalidArgumentException("{$name} must be the id ask_person returned.");
        }

        return $id;
    }

    private function record(string $action, McpPrincipal $principal, int $id): void
    {
        $this->audit?->record($action, [
            'tenant_id'   => $principal->tenantId,
            // An agent is recorded as itself, acting for the person.
            'actor'       => $principal->actor(),
            'target_type' => 'agent_question',
            'target_id'   => $id,
        ]);
    }
}
