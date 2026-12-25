<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth;

use PDO;
use Whity\Core\Db\DbBool;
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
        if ($principal->principalKind === 'session') {
            return false;
        }
        if ($this->required($principal->tenantId)) {
            return true;
        }
        if (AgentScopeGrant::appliesTo($principal)) {
            return false;
        }

        return $this->connectionAsks($principal);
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

    private function connectionAsks(McpPrincipal $principal): bool
    {
        if ($principal->principalKind === 'user') {
            $statement = $this->db->prepare('SELECT asks_first FROM mcp_tokens WHERE jti = ? AND profile_id = ? AND tenant_id = ?');
            $statement->execute([$principal->jti, $principal->profileId, $principal->tenantId]);
        } else {
            $statement = $this->db->prepare('SELECT asks_first FROM mcp_connected_apps WHERE app_key = ? AND profile_id = ? AND tenant_id = ?');
            $statement->execute([ConnectedApps::keyOf($principal) ?? '', $principal->profileId, $principal->tenantId]);
        }
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return !is_array($row) || DbBool::of($row['asks_first']);
    }
}
