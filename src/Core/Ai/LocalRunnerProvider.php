<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

use Whity\Sdk\Ai\ModelEvent;
use Whity\Sdk\Ai\ModelPart;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelReply;
use Whity\Sdk\Ai\ModelRequest;
use Whity\Sdk\Ai\Models;
use Whity\Sdk\Ai\ModelUsage;

/**
 * A Claude Code or Codex the operator runs on the server itself (WHIT-1631),
 * the way the paid assistant worked while API keys were on hold (8 Dec 2026).
 *
 * Off unless the operator sets `WHITY_AI_LOCAL_COMMAND` to a program that
 * reads a prompt on stdin and prints its answer, for example
 * `claude -p --output-format json` or `codex exec -`. Only the operator sets
 * it, in the server's environment; no screen or API can. The program runs
 * without a shell and signs in its own way, so it has no key here.
 *
 * It answers text only, so Claude Code is started with its own tools and
 * connections off unless the command names them (WHIT-2081), and
 * {@see ProcLocalProcess} gives the program an empty folder and few of the
 * server's variables. A request with tools is refused as
 * {@see ModelRefused::NOT_AVAILABLE}, and a stream arrives as one piece. Usage
 * is read from Claude Code's JSON output when it prints one, else zero.
 */
final class LocalRunnerProvider implements Provider
{
    public const MODEL = 'local';

    /** @var list<string> */
    private readonly array $command;

    public function __construct(private readonly LocalProcess $process, string $command, private readonly int $timeoutSeconds = 300)
    {
        $this->command = self::textOnly(self::split($command));
    }

    public function configured(): bool
    {
        return $this->command !== [];
    }

    public function id(): string
    {
        return Models::LOCAL;
    }

    /** @return array{best: string, balanced: string, fast: string} */
    public function models(): array
    {
        return ['best' => self::MODEL, 'balanced' => self::MODEL, 'fast' => self::MODEL];
    }

    public function supportsTools(): bool
    {
        return false;
    }

    public function streams(): bool
    {
        return false;
    }

    public function send(ModelRequest $request, string $model, string $key, ?callable $onEvent = null): ModelReply
    {
        if (!$this->configured()) {
            throw new ModelRefused(ModelRefused::NOT_AVAILABLE, 'No local runner is set up on this server.', $this->id());
        }
        if ($request->tools !== []) {
            throw new ModelRefused(ModelRefused::NOT_AVAILABLE, 'The local runner answers text only, without tools.', $this->id());
        }
        try {
            $result = $this->process->run($this->command, $this->prompt($request), $this->timeoutSeconds);
        } catch (AiHttpFailure $e) {
            throw new ModelRefused($e->timedOut ? ModelRefused::TIMEOUT : ModelRefused::UNAVAILABLE, $e->getMessage(), $this->id());
        }
        if ($result['exit'] !== 0) {
            throw new ModelRefused(ModelRefused::UNAVAILABLE, 'The local runner stopped with an error.', $this->id());
        }

        [$text, $usage] = self::read($result['stdout']);
        if ($onEvent !== null && $text !== '') {
            $onEvent(ModelEvent::text($text));
        }

        return new ModelReply($text, [], ModelReply::END, $usage, Models::LOCAL, self::MODEL, [ModelPart::text($text)]);
    }

    public function countTokens(ModelRequest $request, string $model, string $key): int
    {
        // No counter to ask; about four characters a token.
        return max(1, intdiv(strlen($this->prompt($request)), 4));
    }

    public function test(string $key): void
    {
        if (!$this->configured()) {
            throw new ModelRefused(ModelRefused::NOT_AVAILABLE, 'No local runner is set up on this server.', $this->id());
        }
    }

    /** The conversation as one prompt. */
    private function prompt(ModelRequest $request): string
    {
        $lines = $request->system !== '' ? [$request->system, ''] : [];
        foreach ($request->messages as $message) {
            $words = [];
            foreach ($message->parts as $part) {
                if ($part->type === ModelPart::TEXT || $part->type === ModelPart::TOOL_RESULT) {
                    $words[] = $part->text;
                }
            }
            if ($words !== []) {
                $lines[] = ($message->role === 'assistant' ? 'Assistant: ' : 'User: ') . implode("\n", $words);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** @return array{0: string, 1: ModelUsage} */
    private static function read(string $stdout): array
    {
        $decoded = json_decode(trim($stdout), true);
        if (is_array($decoded) && is_string($decoded['result'] ?? null)) {
            $usage = is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [];

            return [$decoded['result'], new ModelUsage(
                (int) ($usage['input_tokens'] ?? 0),
                (int) ($usage['output_tokens'] ?? 0),
                (int) ($usage['cache_read_input_tokens'] ?? 0),
                (int) ($usage['cache_creation_input_tokens'] ?? 0),
            )];
        }

        return [trim($stdout), new ModelUsage()];
    }

    /** @return list<string> */
    private static function split(string $command): array
    {
        $command = trim($command);
        if ($command === '') {
            return [];
        }
        preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/', $command, $matches, PREG_SET_ORDER);
        $words = [];
        foreach ($matches as $match) {
            $words[] = match (true) {
                ($match[3] ?? '') !== '' => $match[3],
                ($match[2] ?? '') !== '' => $match[2],
                default => $match[1] ?? '',
            };
        }

        return ($words[0] ?? '') === '' ? [] : $words;
    }

    /**
     * @param list<string> $command
     *
     * @return list<string>
     */
    private static function textOnly(array $command): array
    {
        if ($command === [] || preg_match('~(^|[/\\\\])claude(\.exe|\.cmd)?$~i', $command[0]) !== 1) {
            return $command;
        }
        $names = array_map(static fn (string $word): string => explode('=', $word, 2)[0], $command);
        foreach (['--strict-mcp-config' => [], '--tools' => ['']] as $option => $value) {
            if (!in_array($option, $names, true)) {
                $command = [...$command, $option, ...$value];
            }
        }

        return $command;
    }
}
