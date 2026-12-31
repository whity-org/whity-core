<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Discovery;

use Whity\Core\Agent\AgentQuestionDraft;
use Whity\Core\Agent\AgentQuestionRepository;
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

    /** @param (\Closure(int, int): void)|null $asked tells the person's devices: workspace, person */
    public function __construct(
        private readonly AgentQuestionRepository $questions,
        private readonly ?\Closure $asked = null,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public static function definitions(): array
    {
        $text = static fn (string $says): array => ['type' => 'string', 'description' => $says];

        return [
            [
                'name'        => self::ASK,
                'description' => 'Ask the person you act for to choose between 2 to 4 answers. It waits in their Whity Inbox; go on with other work and look later with read_answers. '
                    . 'No answer is never a yes. An answer is never an approval: changes still wait in Approvals. '
                    . 'Never ask for passwords, codes or keys. At most three open questions. Write in the person\'s language.',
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
                        'urgent'     => ['type' => 'boolean', 'description' => 'Only if waiting does harm.'],
                    ],
                    'required'             => ['question', 'options', 'suggested'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['title' => 'Ask a question', 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            ],
            [
                'name'        => self::READ,
                'description' => 'Your own questions: new answers, and what still waits. Reading an answer marks it as read, and the person can\'t change it after. '
                    . 'With id, that one again. With takeBack, take back a question you no longer need.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'id'       => ['type' => 'integer', 'minimum' => 1],
                        'takeBack' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The id of an open question.'],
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
        $now    = $this->clock !== null ? ($this->clock)() : time();
        $draft  = AgentQuestionDraft::from($arguments, $now);
        $asker  = ConnectedApps::askerOf($principal);
        $same   = $this->questions->openLike($principal->tenantId, $asker, $principal->profileId, $draft);
        if ($same !== null) {
            return ['id' => $same, 'status' => 'waiting', 'message' => 'You asked this already, and it still waits. It was not asked again.'];
        }
        $id     = $this->questions->ask($principal->tenantId, $asker, $principal->profileId, $draft);
        if ($id === null) {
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
        $asker = ConnectedApps::askerOf($principal);
        $take  = self::id($arguments, 'takeBack');
        if ($take !== null) {
            if (!$this->questions->takeBack($principal->tenantId, $asker, $principal->profileId, $take)) {
                throw new \InvalidArgumentException('No open question of yours has that id. If it was answered, read it with its id.');
            }
            $this->record('agent.question.taken_back', $principal, $take);

            return ['id' => $take, 'status' => 'taken_back'];
        }

        $id   = self::id($arguments, 'id');
        $rows = $this->questions->readOwn($principal->tenantId, $asker, $principal->profileId, $id);
        if ($id !== null && $rows === []) {
            throw new \InvalidArgumentException('No question of yours has that id.');
        }
        $answered = array_values(array_filter($rows, static fn (array $row): bool => $row['status'] === AgentQuestionRepository::ANSWERED));

        return [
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
