<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Plan\PlanService;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * Whether what an AI app asks to change waits for its person (WHIT-1892).
 *
 * An app connected in a person's name asks unless that person chose otherwise
 * for it: a personal key keeps the choice on its `mcp_tokens` row, an app that
 * signs in on its `mcp_connected_apps` row. A connection with no row asks. An
 * agent follows its own grant ({@see AgentScopeGrant}). A workspace may require
 * asking, which covers every connection and every agent, whatever they chose.
 *
 * Where it asks is the person's choice too (WHIT-2352): in the app's chat, which is
 * the default, or in Whity. In the chat covers everyday changes only, and only an app
 * that can show Whity's own question ({@see \Whity\Mcp\Tools\Chat\ChatChanges}).
 *
 * Only a signed-in person changes any of it ({@see SignedInPerson}).
 *
 * Worker-safe: read on each call, nothing is kept.
 */
final class AskFirst
{
    /**
     * Kept in `tenant_settings` and left out of the settings registry, so the
     * general settings route, which AI apps and API keys may use, can't change it.
     */
    public const REQUIRED = 'mcp.ask_first_required';

    /** Whity asks in the app's chat, where that is allowed; everything else waits in Whity. */
    public const CHAT  = 'chat';
    /** Everything waits in Whity. */
    public const WHITY = 'whity';
    /** The app changes things without asking. */
    public const NEVER = 'never';

    public const MODES = [self::CHAT, self::WHITY, self::NEVER];

    public function __construct(private readonly PDO $db)
    {
    }

    /** Whether the workspace makes every AI app and agent ask. */
    public function required(int $tenantId): bool
    {
        return ((new TenantSettingsRepository($this->db))->valuesFor($tenantId, [self::REQUIRED])[self::REQUIRED] ?? '') === 'true';
    }

    public function require(int $tenantId, bool $required): void
    {
        $settings = new TenantSettingsRepository($this->db);
        if ($required) {
            $settings->set($tenantId, self::REQUIRED, 'true');
        } else {
            $settings->delete($tenantId, self::REQUIRED);
        }
    }

    /**
     * Whether a change this caller asks for waits. A browser session is the
     * person at work, not an app.
     */
    public function asks(McpPrincipal $principal): bool
    {
        return $this->modeFor($principal) !== self::NEVER;
    }

    /**
     * Where this caller's changes are asked about, as it stands now. The
     * workspace's rule beats the person's choice. An agent's own grant is not
     * looked at here: it answers `never` unless the workspace requires asking.
     *
     * @return self::CHAT|self::WHITY|self::NEVER
     */
    public function modeFor(McpPrincipal $principal): string
    {
        if ($principal->principalKind === 'session') {
            return self::NEVER;
        }
        if ($this->required($principal->tenantId)) {
            return self::WHITY;
        }
        if (AgentScopeGrant::appliesTo($principal)) {
            return self::NEVER;
        }

        return $this->connectionMode($principal);
    }

    /**
     * What a stored row means: null in `asks_how` is a person who never chose.
     *
     * @return self::CHAT|self::WHITY|self::NEVER
     */
    public static function modeOf(mixed $asksFirst, mixed $asksHow): string
    {
        if (!DbBool::of($asksFirst)) {
            return self::NEVER;
        }

        return $asksHow === null || $asksHow === self::CHAT ? self::CHAT : self::WHITY;
    }

    /**
     * The choice in a request's body: `asks`, or the older `asksFirst`, which only
     * knew Whity. Null when it says neither; false when what it says is not one.
     *
     * @param array<array-key, mixed> $body
     * @return self::CHAT|self::WHITY|self::NEVER|null|false
     */
    public static function chosenIn(array $body): string|null|false
    {
        if (array_key_exists('asks', $body)) {
            return in_array($body['asks'], self::MODES, true) ? $body['asks'] : false;
        }
        if (!array_key_exists('asksFirst', $body)) {
            return null;
        }

        return is_bool($body['asksFirst']) ? ($body['asksFirst'] ? self::WHITY : self::NEVER) : false;
    }

    /**
     * Whether a tool changes something. For a tool a plugin wrote this is what
     * the plugin declares, as for the areas it marked `writesNeedApproval`.
     * A tool that does not say it only reads counts as a change.
     *
     * @param array<string, mixed> $tool
     */
    public static function changes(array $tool): bool
    {
        return !(is_array($tool['annotations'] ?? null) && ($tool['annotations']['readOnlyHint'] ?? false) === true);
    }

    /** @return self::CHAT|self::WHITY|self::NEVER */
    private function connectionMode(McpPrincipal $principal): string
    {
        if ($principal->principalKind === 'user') {
            $statement = $this->db->prepare('SELECT asks_first, asks_how FROM mcp_tokens WHERE jti = ? AND profile_id = ? AND tenant_id = ?');
            $statement->execute([$principal->jti, $principal->profileId, $principal->tenantId]);
        } else {
            $statement = $this->db->prepare('SELECT asks_first, asks_how FROM mcp_connected_apps WHERE app_key = ? AND profile_id = ? AND tenant_id = ?');
            $statement->execute([ConnectedApps::keyOf($principal) ?? '', $principal->profileId, $principal->tenantId]);
        }
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        $mode = is_array($row) ? self::modeOf($row['asks_first'], $row['asks_how']) : self::WHITY;
        // In the chat is for a person's own app that says which one it is, in an
        // ordinary workspace; anything else goes on waiting in Whity.
        $chat = in_array($principal->principalKind, ['user', 'oauth'], true)
            && ConnectedApps::namedKeyOf($principal) !== null
            && $principal->tenantId !== PlanService::systemTenantId();

        return $mode === self::CHAT && !$chat ? self::WHITY : $mode;
    }
}
