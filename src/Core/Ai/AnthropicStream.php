<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

use Whity\Sdk\Ai\ModelEvent;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\Models;
use Whity\Sdk\Ai\ToolCall;

/**
 * Builds one Messages API message from its stream (WHIT-1631): the blocks as
 * they start, grow and stop, the usage from `message_start` and
 * `message_delta`, and an `error` event as a {@see ModelRefused}. Text is
 * handed on as it arrives, a tool call once its arguments are whole.
 */
final class AnthropicStream
{
    private readonly SseReader $reader;
    /** @var callable(ModelEvent): void */
    private $onEvent;
    /** @var array<string, mixed> */
    private array $message = ['content' => [], 'usage' => []];
    /** @var array<int, array<string, mixed>> */
    private array $blocks = [];
    /** @var array<int, string> */
    private array $json = [];

    /** @param callable(ModelEvent): void $onEvent */
    public function __construct(callable $onEvent, private readonly string $key)
    {
        $this->reader = new SseReader();
        $this->onEvent = $onEvent;
    }

    public function feed(string $chunk): void
    {
        foreach ($this->reader->feed($chunk) as $event) {
            $data = json_decode($event['data'], true);
            if (is_array($data)) {
                $this->handle($data);
            }
        }
    }

    /**
     * The whole message, as the non-streamed API would have answered.
     *
     * @return array<string, mixed>
     */
    public function message(): array
    {
        ksort($this->blocks);
        $this->message['content'] = array_values($this->blocks);

        return $this->message;
    }

    /** @param array<string, mixed> $data */
    private function handle(array $data): void
    {
        $index = (int) ($data['index'] ?? 0);
        switch ((string) ($data['type'] ?? '')) {
            case 'message_start':
                $start = is_array($data['message'] ?? null) ? $data['message'] : [];
                $this->message['model'] = $start['model'] ?? null;
                $this->mergeUsage($start['usage'] ?? null);
                break;
            case 'content_block_start':
                $this->blocks[$index] = is_array($data['content_block'] ?? null) ? $data['content_block'] : [];
                if (($this->blocks[$index]['type'] ?? '') === 'tool_use') {
                    $this->json[$index] = '';
                }
                break;
            case 'content_block_delta':
                $this->delta($index, is_array($data['delta'] ?? null) ? $data['delta'] : []);
                break;
            case 'content_block_stop':
                if (isset($this->json[$index])) {
                    $input = $this->json[$index] === '' ? [] : json_decode($this->json[$index], true);
                    $this->blocks[$index]['input'] = is_array($input) ? $input : [];
                    unset($this->json[$index]);
                    $block = $this->blocks[$index];
                    ($this->onEvent)(ModelEvent::toolCall(new ToolCall((string) ($block['id'] ?? ''), (string) ($block['name'] ?? ''), $block['input'])));
                }
                break;
            case 'message_delta':
                $delta = is_array($data['delta'] ?? null) ? $data['delta'] : [];
                if (isset($delta['stop_reason'])) {
                    $this->message['stop_reason'] = $delta['stop_reason'];
                }
                $this->mergeUsage($data['usage'] ?? null);
                break;
            case 'error':
                $error = is_array($data['error'] ?? null) ? $data['error'] : [];
                throw ProviderCall::streamError(Models::ANTHROPIC, (string) ($error['type'] ?? ''), (string) ($error['message'] ?? ''), $this->key);
        }
    }

    /** @param array<string, mixed> $delta */
    private function delta(int $index, array $delta): void
    {
        $block = &$this->blocks[$index];
        switch ((string) ($delta['type'] ?? '')) {
            case 'text_delta':
                $piece = (string) ($delta['text'] ?? '');
                $block['text'] = ($block['text'] ?? '') . $piece;
                if ($piece !== '') {
                    ($this->onEvent)(ModelEvent::text($piece));
                }
                break;
            case 'input_json_delta':
                $this->json[$index] = ($this->json[$index] ?? '') . (string) ($delta['partial_json'] ?? '');
                break;
            case 'thinking_delta':
                $block['thinking'] = ($block['thinking'] ?? '') . (string) ($delta['thinking'] ?? '');
                break;
            case 'signature_delta':
                $block['signature'] = (string) ($delta['signature'] ?? '');
                break;
            case 'citations_delta':
                $block['citations'][] = $delta['citation'] ?? null;
                break;
        }
    }

    private function mergeUsage(mixed $usage): void
    {
        if (!is_array($usage)) {
            return;
        }
        foreach ($usage as $name => $value) {
            if (is_int($value)) {
                $this->message['usage'][$name] = max($value, (int) ($this->message['usage'][$name] ?? 0));
            }
        }
    }
}
