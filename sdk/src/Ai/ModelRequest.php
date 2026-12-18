<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * One request to a model (SDK 1.222). See {@see Models}.
 *
 * `model` is a tier ({@see Models::BEST}, {@see Models::BALANCED},
 * {@see Models::FAST}) or a provider's model id. `purpose` is what the call is
 * for, as it shows in the workspace's usage (`acme_briefing.summary`); `agentId`
 * names the agent it ran for, if any.
 */
final class ModelRequest
{
    public const EFFORTS = ['low', 'medium', 'high'];

    /**
     * @param list<ModelMessage> $messages
     * @param list<ModelTool>    $tools
     */
    public function __construct(
        public readonly array $messages,
        public readonly string $system = '',
        public readonly array $tools = [],
        public readonly string $model = Models::BALANCED,
        public readonly ?string $provider = null,
        public readonly int $maxTokens = 8192,
        public readonly string $purpose = 'general',
        public readonly ?int $agentId = null,
        public readonly ?string $effort = null,
    ) {
        if ($messages === []) {
            throw new \InvalidArgumentException('A request needs at least one message.');
        }
        foreach ($messages as $message) {
            if (!$message instanceof ModelMessage) { // @phpstan-ignore instanceof.alwaysTrue (a plugin's list is only typed in a docblock)
                throw new \InvalidArgumentException('messages are ModelMessage objects.');
            }
        }
        foreach ($tools as $tool) {
            if (!$tool instanceof ModelTool) { // @phpstan-ignore instanceof.alwaysTrue (a plugin's list is only typed in a docblock)
                throw new \InvalidArgumentException('tools are ModelTool objects.');
            }
        }
        if ($provider !== null && !in_array($provider, Models::PROVIDERS, true)) {
            throw new \InvalidArgumentException('provider is anthropic, google, local or null.');
        }
        if ($maxTokens < 1 || $maxTokens > 128000) {
            throw new \InvalidArgumentException('maxTokens is between 1 and 128000.');
        }
        if (trim($model) === '' || preg_match('/^[A-Za-z0-9._:\/-]{1,100}$/', $model) !== 1) {
            throw new \InvalidArgumentException('model is a tier or a model id.');
        }
        if (preg_match('/^[a-z0-9_.:-]{1,100}$/', $purpose) !== 1) {
            throw new \InvalidArgumentException('purpose is a short key such as acme.summary.');
        }
        if ($effort !== null && !in_array($effort, self::EFFORTS, true)) {
            throw new \InvalidArgumentException('effort is low, medium, high or null.');
        }
    }

    /** Whether `model` names a tier rather than a model id. */
    public function isTier(): bool
    {
        return in_array($this->model, Models::TIERS, true);
    }
}
