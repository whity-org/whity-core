<?php

declare(strict_types=1);

namespace Whity\Mcp\Prompts;

/**
 * An MCP prompt template (WC-7755fc38).
 *
 * Prompts are curated message templates that guide AI agents through specific
 * workflows. A prompt can carry required or optional arguments whose values get
 * substituted into the message content before being returned to the client.
 *
 * Access control: if either requiredRole or requiredPermission is set the
 * Dispatcher enforces it in PromptsGetHandler; PromptsListHandler filters the
 * prompt out of the listing for callers who do not hold the required grant.
 *
 * `plugin` names the code plugin that contributed it (null for core). The registry can hide a
 * plugin's prompts by that name, for example while the operator requires Verified marks for
 * prompts (WHIT-1014).
 *
 * `toolset` is the area it belongs to: a core one, or its plugin's root (WHIT-1730). A prompt
 * without one is served on `/mcp` only, never on a split.
 */
final readonly class Prompt
{
    /**
     * @param list<PromptArgument> $arguments
     * @param list<PromptMessage>  $messages
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $arguments = [],
        public array $messages = [],
        public ?string $requiredRole = null,
        public ?string $requiredPermission = null,
        public ?string $plugin = null,
        public ?string $toolset = null,
    ) {}

    public function isOpen(): bool
    {
        return $this->requiredRole === null && $this->requiredPermission === null;
    }
}
