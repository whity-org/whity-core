<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

use Whity\Sdk\Ai\ModelEvent;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelReply;
use Whity\Sdk\Ai\ModelRequest;

/**
 * One model provider behind {@see HostModels} (WHIT-1631): the Anthropic
 * Messages API, the Google Gemini API, or the local runner.
 *
 * A provider turns a {@see ModelRequest} into its own wire format and its
 * answer back into a {@see ModelReply}. It never runs a tool, never stores
 * anything and never logs; {@see HostModels} picks the key and records usage.
 */
interface Provider
{
    /** `anthropic`, `google` or `local`. */
    public function id(): string;

    /**
     * The model for each tier.
     *
     * @return array{best: string, balanced: string, fast: string}
     */
    public function models(): array;

    public function supportsTools(): bool;

    public function streams(): bool;

    /**
     * @param (callable(ModelEvent): void)|null $onEvent streams when given
     * @throws ModelRefused
     */
    public function send(ModelRequest $request, string $model, string $key, ?callable $onEvent = null): ModelReply;

    /** @throws ModelRefused */
    public function countTokens(ModelRequest $request, string $model, string $key): int;

    /**
     * Whether the key works, at no cost where the provider allows (a token
     * count rather than a message).
     *
     * @throws ModelRefused
     */
    public function test(string $key): void;
}
