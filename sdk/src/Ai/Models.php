<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * Ask an AI model, whichever the workspace can use (SDK 1.222, WHIT-1631).
 *
 * A host service, resolved from the container:
 *
 *     $models = \Whity\app(\Whity\Sdk\Ai\Models::class);
 *     $reply = $models?->ask(new ModelRequest(
 *         messages: [ModelMessage::user('Summarise these three bookings in one line: ...')],
 *         model: Models::FAST,
 *         purpose: 'acme_briefing.summary',
 *     ));
 *     echo $reply?->text;
 *
 * WHICH MODEL. A request names a tier, {@see self::BEST}, {@see self::BALANCED}
 * or {@see self::FAST}, and the host picks that tier's model at the provider
 * the workspace uses; or it names a provider's own model id. `provider` is
 * `anthropic`, `google` or `local` (a Claude Code or Codex the operator runs on
 * the server), or null for the workspace's choice. {@see self::available()}
 * says which can answer now.
 *
 * WHOSE KEY. The workspace's own key for that provider, else the operator's
 * (when the operator lets workspaces use it), else the server's environment.
 * Keys never reach a plugin: not here, not in a reply, not in an error.
 *
 * TOOLS ARE NEVER RUN HERE. A model may answer with {@see ToolCall}s; the host
 * hands them back and runs nothing. Whatever has consequences goes through
 * `Proposals` or an agent's action setting (Off, Ask first, Allowed), exactly
 * as it does when the agent is a person's own Claude Code: a person approves.
 * Changing the provider never changes who approves.
 *
 * USAGE. Every call that reached a provider is counted for the workspace the
 * call runs in (tokens in, out, and from the cache), with the `purpose` given.
 *
 * Refusals throw {@see ModelRefused} with a stable reason. A model that
 * declined the request is not a refusal: the reply's stop reason is
 * {@see ModelReply::REFUSED}.
 *
 * In tests use {@see \Whity\Sdk\Testing\FakeModels}. Absent (null from the
 * container) on a host older than this SDK minor.
 */
interface Models
{
    /** The provider's most capable model. */
    public const BEST = 'best';
    /** Capable and quicker; the default. */
    public const BALANCED = 'balanced';
    /** The fastest and cheapest, for small calls. */
    public const FAST = 'fast';

    public const TIERS = [self::BEST, self::BALANCED, self::FAST];

    public const ANTHROPIC = 'anthropic';
    public const GOOGLE = 'google';
    public const LOCAL = 'local';

    public const PROVIDERS = [self::ANTHROPIC, self::GOOGLE, self::LOCAL];

    /**
     * The providers that can answer for this workspace now, the workspace's
     * choice first, with the model each tier uses there. `source` says whose
     * key it would use; never the key.
     *
     * @return list<array{
     *     provider: string,
     *     models: array{best: string, balanced: string, fast: string},
     *     source: 'workspace'|'instance'|'environment'|'local',
     *     tools: bool,
     *     streams: bool
     * }>
     */
    public function available(): array;

    /** @throws ModelRefused */
    public function ask(ModelRequest $request): ModelReply;

    /**
     * Like {@see self::ask()}, calling `$onEvent` with each {@see ModelEvent}
     * as the model writes; the reply at the end is the whole answer.
     *
     * @param callable(ModelEvent): void $onEvent
     * @throws ModelRefused
     */
    public function stream(ModelRequest $request, callable $onEvent): ModelReply;

    /**
     * How many input tokens the request would use, from the provider's own
     * counter. Not counted as usage.
     *
     * @throws ModelRefused
     */
    public function countTokens(ModelRequest $request): int;
}
