<?php

declare(strict_types=1);

namespace Whity\Sdk\Mcp;

/**
 * What a hand-written MCP tool answers, with the step that comes after it
 * (SDK 1.301, WHIT-2353).
 *
 * An app that is told the next tool and its arguments calls it, instead of
 * searching for it and reading it in full:
 *
 * ```php
 * return ToolAnswer::of(['id' => $order, 'items' => 12])->next('bakery_plan_baking', ['order' => $order]);
 *
 * return ToolAnswer::refuse('This order is already baked. Start a new one.')->next('bakery_take_order');
 * ```
 *
 * The app reads `nextStep: {tool, arguments}`, also after a person approved the
 * call. It is advice: the next call is checked, and asked about, like any other.
 *
 * ARGUMENTS ARE IDS AND NUMBERS. A whole number, a boolean or a code of at most
 * 64 letters, digits, `.`, `_`, `:` and `-`. Any other argument is left out, so
 * nothing a person typed travels in what an assistant takes as an instruction;
 * the app fills it in itself. The step is left out when the caller can't reach
 * the tool.
 *
 * {@see self::refuse()} says no in one line: why, and what to do instead. Write
 * those words yourself and never quote what somebody entered.
 */
final class ToolAnswer
{
    /** @param array<string, mixed> $nextArguments */
    private function __construct(
        public readonly mixed $value,
        public readonly bool $refused,
        public readonly ?string $nextTool = null,
        public readonly array $nextArguments = [],
    ) {
    }

    /** What the tool would return without this class: a string, data, or a {@see \Whity\Sdk\Http\PrivateAnswer}. */
    public static function of(mixed $value): self
    {
        return new self($value, false);
    }

    /** The tool did nothing, and why. */
    public static function refuse(string $why): self
    {
        return new self($why, true);
    }

    /** @param array<string, mixed> $arguments the ones already known */
    public function next(string $tool, array $arguments = []): self
    {
        return new self($this->value, $this->refused, $tool, $arguments);
    }
}
