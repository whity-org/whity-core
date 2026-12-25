<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\i18n\RequestLanguageResolver;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Http\RequestContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Sdk\Mcp\McpToolContext;

/**
 * Asks a plugin beforehand whether a limit of its own refuses a call (SDK
 * 1.275), so a person is not asked to approve what can't be done.
 *
 * It helps and guards nothing: the operation keeps its own check. So a check
 * that breaks, takes too long or answers something unreadable stops nobody. It
 * runs like a preview: read-only, rolled back, and as the app that asks, so its
 * answer can't say what that app's person may not see.
 */
final class LimitCheck
{
    private const MAX_TEXT = 300;

    public function __construct(
        private readonly ToolDeriver $routes,
        private readonly ?AuthoredToolRegistry $authored,
        private readonly ReadOnlyRun $readOnly,
        private readonly AgentProposalRepository $proposals,
        private readonly ?RequestLanguageResolver $languages = null,
    ) {
    }

    /**
     * Why these calls together are over a limit, or null when nothing says so.
     *
     * @param list<array<array-key, mixed>> $calls  each one call's arguments
     * @param bool $asking the app asks now, so what already waits for the same person counts too; false at their yes
     */
    public function refusal(McpPrincipal $principal, string $tool, array $calls, McpToolContext $context, object $caller, bool $asking): ?LimitRefusal
    {
        $check = $this->checkOf($tool);
        if ($check === null) {
            return null;
        }
        try {
            $waiting = $asking ? $this->proposals->countWaitingCalls($context->tenantId, $context->profileId, $tool) : 0;
            $answer  = ($this->readOnly)(static fn (): mixed => McpCallerScope::runAs($caller, static fn (): mixed => $check($calls, $waiting, $context)));
            if ($answer === null) {
                return null;
            }

            return $this->read($answer, $principal);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure("[mcp] the limit check of {$tool} failed, so the call goes on without it (tenant {$context->tenantId})", $e);

            return null;
        }
    }

    /** A route wins over a plugin's tool of the same name, as it does when the call runs. */
    private function checkOf(string $tool): ?callable
    {
        return $this->routes->findDeclarationByName($tool) !== null
            ? $this->routes->limitCheckOf($tool)
            : ($this->authored?->get($tool)['limitCheck'] ?? null);
    }

    private function read(mixed $answer, McpPrincipal $principal): LimitRefusal
    {
        $say = is_array($answer) ? self::text($answer['say'] ?? null) : null;
        if ($say === null) {
            throw new \UnexpectedValueException('it must answer null, or an array with the reason under `say`');
        }
        $arabic = RequestContext::languageOf($this->languages, $principal->userId) === 'ar' ? self::text($answer['sayAr'] ?? null) : null;
        $left   = $answer['left'] ?? null;

        return new LimitRefusal($arabic ?? $say, is_int($left) && $left >= 0 ? $left : null);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, self::MAX_TEXT) : null;
    }
}
