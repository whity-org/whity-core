<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Ai\ModelEvent;
use Whity\Sdk\Ai\ModelPart;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelReply;
use Whity\Sdk\Ai\ModelRequest;
use Whity\Sdk\Ai\Models;
use Whity\Sdk\Ai\ModelUsage;
use Whity\Sdk\Ai\ToolCall;

/**
 * A model that answers from a script, for a plugin's tests (SDK 1.222):
 *
 *     $models = new FakeModels();
 *     $models->answers('Two bookings today, both confirmed.');
 *     $models->callsTool('make_booking', ['when' => '2026-12-19T10:00']);
 *     $reply = $models->ask(new ModelRequest([ModelMessage::user('...')]));
 *     $models->requests(); // what was asked, in order
 *
 * Answers are used in order; with none left it refuses as {@see ModelRefused::NO_KEY},
 * as a host with no key does. Like the host, it never runs a tool.
 */
final class FakeModels implements Models
{
    /** @var list<ModelReply|ModelRefused> */
    private array $script = [];
    /** @var list<ModelRequest> */
    private array $asked = [];

    public function __construct(private readonly string $provider = Models::ANTHROPIC)
    {
    }

    public function answers(string $text, ?ModelUsage $usage = null): self
    {
        $this->script[] = new ModelReply($text, [], ModelReply::END, $usage ?? new ModelUsage(10, 10), $this->provider, 'fake-model', [ModelPart::text($text)]);

        return $this;
    }

    /** @param array<string, mixed> $input */
    public function callsTool(string $name, array $input, string $text = ''): self
    {
        $call = new ToolCall('call_' . (count($this->script) + 1), $name, $input);
        $parts = $text !== '' ? [ModelPart::text($text), ModelPart::toolCall($call)] : [ModelPart::toolCall($call)];
        $this->script[] = new ModelReply($text, [$call], ModelReply::TOOL_CALLS, new ModelUsage(10, 10), $this->provider, 'fake-model', $parts);

        return $this;
    }

    public function refuses(string $reason): self
    {
        $this->script[] = new ModelRefused($reason, 'Refused by the fake.', $this->provider);

        return $this;
    }

    /** @return list<ModelRequest> */
    public function requests(): array
    {
        return $this->asked;
    }

    public function available(): array
    {
        $name = 'fake-model';

        return [['provider' => $this->provider, 'models' => ['best' => $name, 'balanced' => $name, 'fast' => $name], 'source' => 'instance', 'tools' => true, 'streams' => true]];
    }

    public function ask(ModelRequest $request): ModelReply
    {
        $this->asked[] = $request;
        $next = array_shift($this->script);
        if ($next === null) {
            throw new ModelRefused(ModelRefused::NO_KEY, 'No answer left in the script.', $this->provider);
        }
        if ($next instanceof ModelRefused) {
            throw $next;
        }

        return $next;
    }

    public function stream(ModelRequest $request, callable $onEvent): ModelReply
    {
        $reply = $this->ask($request);
        if ($reply->text !== '') {
            $onEvent(ModelEvent::text($reply->text));
        }
        foreach ($reply->toolCalls as $call) {
            $onEvent(ModelEvent::toolCall($call));
        }

        return $reply;
    }

    public function countTokens(ModelRequest $request): int
    {
        $chars = strlen($request->system);
        foreach ($request->messages as $message) {
            foreach ($message->parts as $part) {
                $chars += strlen($part->text);
            }
        }

        return max(1, intdiv($chars, 4));
    }
}
