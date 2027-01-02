<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Db\DbBool;
use Whity\Core\Hooks\HookManager;
use Whity\Mcp\Auth\OAuth\OAuthAccessTokenVerifier;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Mcp\CallingApp;

/**
 * The AI apps people connected over MCP (WHIT-1670): recorded the first time
 * an app uses a token in a workspace, so plugins can show "Claude connected"
 * and people can see which apps reach their data and remove one.
 *
 * An app is one row per person and workspace, keyed by a hash of what names it:
 * the OAuth client id for an app that signed in, the agent's id for a signed-in
 * agent, the key itself for a personal key. Never a token or a jti in the
 * clear.
 *
 * Removing access stamps `revoked_at` and who did it (WHIT-2047). The app stays
 * out until somebody allows it again ({@see self::allow()}): its person when they
 * removed it, an administrator when one did. When its person removed it, signing
 * in anew brings it back too, but only if the sign-in server says when they last
 * allowed the app: a token's own age says nothing, because apps renew tokens by
 * themselves. A removed personal key stays refused; a new key is a new app.
 *
 * Worker-safe: holds only the PDO and the hook manager.
 */
final class ConnectedApps
{
    /** How stale `last_used_at` may get before a call refreshes it. */
    public const TOUCH_SECONDS = 300;

    public const BY_OWNER = 'owner';
    public const BY_ADMIN = 'admin';

    /** Answers of {@see self::allow()}. */
    public const ALLOWED = 'allowed';
    public const NOT_FOUND = 'not_found';
    public const IS_A_KEY = 'is_a_key';
    public const NOT_YOURS = 'not_yours';

    /**
     * What a removed app is told, in the person's language.
     *
     * @i18n-keys admin
     *   connectedApps.refused = Access was removed in Whity. Allow it again under Connected AI apps.
     */
    public const REFUSED_KEY = 'connectedApps.refused';
    public const REFUSED = 'Access was removed in Whity. Allow it again under Connected AI apps.';

    /** How often a removed app that keeps trying is written in the activity log. */
    private const REFUSED_LOG_SECONDS = 86400;

    private const KINDS = ['oauth', 'user', AgentScopeGrant::AGENT_KIND];

    public function __construct(
        private readonly PDO $db,
        private readonly ?HookManager $hooks = null,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /**
     * Records a call by $principal's app and answers whether it may go on:
     * false when somebody removed this app's access and it was not allowed since.
     *
     * $clientName is the name the app gave in its handshake, when this call is one.
     */
    public function admit(McpPrincipal $principal, ?string $clientName, ?string $address): bool
    {
        $key  = self::keyOf($principal);
        $kind = self::kindOf($principal);
        if ($key === null || $kind === null) {
            return true;
        }
        $row   = $this->find($principal->tenantId, $principal->profileId, $key);
        $scope = json_encode($principal->scope, JSON_THROW_ON_ERROR);
        if ($row !== null && $row['revoked_at'] !== null) {
            $revokedAt = strtotime((string) $row['revoked_at'] . ' UTC');
            if ($row['revoked_by'] === self::BY_ADMIN || $principal->connectedAt === null
                || $revokedAt === false || $principal->connectedAt <= $revokedAt) {
                $this->noteRefused($principal, (int) $row['id'], $row['name'], $kind);
                return false;
            }
            // Its person connected it anew since: the app is back, unless it was removed again meanwhile.
            // It comes back as a new connection, so it asks before it changes anything
            // (WHIT-1892), where its person last chose: in the chat or in Whity (WHIT-2352).
            $back = $this->db->prepare('
                UPDATE mcp_connected_apps SET revoked_at = NULL, revoked_by = NULL, refused_at = NULL, last_used_at = ?, asks_first = TRUE, scope = ?, scope_issued_at = ?
                WHERE id = ? AND tenant_id = ? AND revoked_at = ?
            ');
            $back->execute([self::now(), $scope, $principal->issuedAt, $row['id'], $principal->tenantId, $row['revoked_at']]);
            if ($back->rowCount() === 0) {
                return false;
            }
            $this->log('mcp.app.allowed', $principal->tenantId, $principal->profileId, (int) $row['id'], $principal->profileId, $row['name'], $kind, ['how' => 'signed_in_again']);
            $this->announce(Events::MCP_APP_CONNECTED, $principal->tenantId, (int) $row['id'], $principal->profileId, (string) $row['name'], $kind);
            return true;
        }

        $name = self::nameOf($principal, $clientName);
        if ($row === null) {
            $insert = $this->db->prepare('
                INSERT INTO mcp_connected_apps (tenant_id, profile_id, app_key, name, kind, address, first_used_at, last_used_at, asks_first, scope, scope_issued_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, TRUE, ?, ?)
                ON CONFLICT (tenant_id, profile_id, app_key) DO NOTHING
            ');
            $now = self::now();
            $insert->execute([$principal->tenantId, $principal->profileId, $key, $name, $kind, $address, $now, $now, $scope, $principal->issuedAt]);
            if ($insert->rowCount() > 0) {
                $created = $this->find($principal->tenantId, $principal->profileId, $key);
                if ($created !== null) {
                    $this->announce(Events::MCP_APP_CONNECTED, $principal->tenantId, (int) $created['id'], $principal->profileId, $name, $kind);
                }
            }
            return true;
        }

        // What its newest sign-in allows. An older token, still in use, changes nothing.
        if ($row['scope'] !== $scope && ($principal->issuedAt ?? 0) >= (int) $row['scope_issued_at']) {
            $this->db->prepare('UPDATE mcp_connected_apps SET scope = ?, scope_issued_at = ? WHERE id = ? AND tenant_id = ?')
                ->execute([$scope, $principal->issuedAt, $row['id'], $principal->tenantId]);
        }

        // A handshake may bring a better name; otherwise only a stale row is touched.
        $stale = strtotime((string) $row['last_used_at'] . ' UTC') < time() - self::TOUCH_SECONDS;
        $named = $clientName !== null && trim($clientName) !== '' && $name !== $row['name'];
        if ($stale || $named) {
            $this->db->prepare('UPDATE mcp_connected_apps SET last_used_at = ?, name = ?, address = COALESCE(?, address) WHERE id = ? AND tenant_id = ?')
                ->execute([self::now(), $named ? $name : $row['name'], $address, $row['id'], $principal->tenantId]);
        }
        return true;
    }

    /**
     * The workspace's apps, last used first: one person's ($profileId), or
     * everyone's (null, for people who manage AI connections). `asks` and `asksFirst` are
     * the person's choice for an app that signs in; null for one whose key or grant says it.
     *
     * @return list<array{id: int, name: string, kind: string, personId: int, address: string|null, firstUsedAt: string, lastUsedAt: string, revokedAt: string|null, revokedBy: string|null, isKey: bool, asksFirst: bool|null, asks: string|null}>
     */
    public function list(int $tenantId, ?int $profileId): array
    {
        $sql    = 'SELECT id, profile_id, app_key, name, kind, address, first_used_at, last_used_at, revoked_at, revoked_by, asks_first, asks_how FROM mcp_connected_apps WHERE tenant_id = ?';
        $params = [$tenantId];
        if ($profileId !== null) {
            $sql     .= ' AND profile_id = ?';
            $params[] = $profileId;
        }
        $statement = $this->db->prepare($sql . ' ORDER BY last_used_at DESC, id DESC LIMIT 500');
        $statement->execute($params);

        $apps = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $apps[] = [
                'id'          => (int) $row['id'],
                'name'        => (string) $row['name'],
                'kind'        => (string) $row['kind'],
                'personId'    => (int) $row['profile_id'],
                'address'     => $row['address'] === null ? null : (string) $row['address'],
                'firstUsedAt' => self::utc((string) $row['first_used_at']),
                'lastUsedAt'  => self::utc((string) $row['last_used_at']),
                'revokedAt'   => $row['revoked_at'] === null ? null : self::utc((string) $row['revoked_at']),
                'revokedBy'   => $row['revoked_by'] === null ? null : (string) $row['revoked_by'],
                'isKey'       => self::isKey((string) $row['app_key']),
                'asksFirst'   => $row['kind'] === 'oauth' ? DbBool::of($row['asks_first']) : null,
                'asks'        => $row['kind'] === 'oauth' ? AskFirst::modeOf($row['asks_first'], $row['asks_how']) : null,
            ];
        }
        return $apps;
    }

    /**
     * Removes an app's access: its own person's ($profileId), or any in the
     * workspace (null, for people who manage AI connections). False when there
     * is no such app, or it was already removed.
     */
    public function revoke(int $id, int $tenantId, ?int $profileId, int $actorProfileId): bool
    {
        $by     = $profileId === null ? self::BY_ADMIN : self::BY_OWNER;
        $sql    = 'UPDATE mcp_connected_apps SET revoked_at = ?, revoked_by = ?, refused_at = NULL WHERE id = ? AND tenant_id = ? AND revoked_at IS NULL';
        $params = [self::now(), $by, $id, $tenantId];
        if ($profileId !== null) {
            $sql     .= ' AND profile_id = ?';
            $params[] = $profileId;
        }
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        if ($statement->rowCount() === 0) {
            return false;
        }
        $row = $this->db->prepare('SELECT profile_id, name, kind FROM mcp_connected_apps WHERE id = ? AND tenant_id = ?');
        $row->execute([$id, $tenantId]);
        $app = $row->fetch(PDO::FETCH_ASSOC);
        if (is_array($app)) {
            $this->log('mcp.app.revoked', $tenantId, $actorProfileId, $id, (int) $app['profile_id'], (string) $app['name'], (string) $app['kind'], ['by' => $by]);
            $this->announce(Events::MCP_APP_REVOKED, $tenantId, $id, (int) $app['profile_id'], (string) $app['name'], (string) $app['kind'], [
                'actor_profile_id' => $actorProfileId,
                'by'               => $by,
            ]);
        }
        return true;
    }

    /**
     * Lets a removed app in again. The person it works for allows what they
     * removed themselves; an app an administrator removed is allowed by somebody
     * who manages AI connections ($asManager). So nobody undoes the other's choice.
     *
     * @return self::ALLOWED|self::NOT_FOUND|self::IS_A_KEY|self::NOT_YOURS
     */
    public function allow(int $id, int $tenantId, int $actorProfileId, bool $asManager): string
    {
        $find = $this->db->prepare('SELECT profile_id, app_key, name, kind, revoked_at, revoked_by FROM mcp_connected_apps WHERE id = ? AND tenant_id = ?');
        $find->execute([$id, $tenantId]);
        $app = $find->fetch(PDO::FETCH_ASSOC);
        $own = is_array($app) && (int) $app['profile_id'] === $actorProfileId;
        if (!is_array($app) || $app['revoked_at'] === null || (!$own && !$asManager)) {
            return self::NOT_FOUND;
        }
        if (self::isKey((string) $app['app_key'])) {
            return self::IS_A_KEY;
        }
        $byAdmin = $app['revoked_by'] === self::BY_ADMIN;
        if ($byAdmin ? !$asManager : !$own) {
            return self::NOT_YOURS;
        }
        // Only what was read above: a removal since then stands. It comes back as a
        // new connection, so it asks before it changes anything (WHIT-1892), where
        // its person last chose (WHIT-2352).
        $allow = $this->db->prepare("
            UPDATE mcp_connected_apps SET revoked_at = NULL, revoked_by = NULL, refused_at = NULL, asks_first = TRUE
            WHERE id = ? AND tenant_id = ? AND revoked_at = ? AND COALESCE(revoked_by, '') = ?
        ");
        $allow->execute([$id, $tenantId, $app['revoked_at'], (string) $app['revoked_by']]);
        if ($allow->rowCount() === 0) {
            return self::NOT_FOUND;
        }
        $this->log('mcp.app.allowed', $tenantId, $actorProfileId, $id, (int) $app['profile_id'], (string) $app['name'], (string) $app['kind'], ['how' => 'allowed']);
        return self::ALLOWED;
    }

    /**
     * Sets whether, and where, a person's app that signs in asks before it changes
     * anything (WHIT-1892, WHIT-2352). Null when they have no such app here.
     *
     * @param AskFirst::CHAT|AskFirst::WHITY|AskFirst::NEVER $mode
     * @return array{name: string, before: string}|null
     */
    public function setAsks(int $id, int $tenantId, int $profileId, string $mode): ?array
    {
        $found = $this->db->prepare("SELECT name, asks_first, asks_how FROM mcp_connected_apps WHERE id = ? AND tenant_id = ? AND profile_id = ? AND kind = 'oauth' AND revoked_at IS NULL");
        $found->execute([$id, $tenantId, $profileId]);
        $row = $found->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        // Not asking leaves where it asked, for when it asks again.
        if ($mode === AskFirst::NEVER) {
            $this->db->prepare('UPDATE mcp_connected_apps SET asks_first = FALSE WHERE id = ? AND tenant_id = ? AND profile_id = ?')
                ->execute([$id, $tenantId, $profileId]);
        } else {
            $this->db->prepare('UPDATE mcp_connected_apps SET asks_first = TRUE, asks_how = ? WHERE id = ? AND tenant_id = ? AND profile_id = ?')
                ->execute([$mode, $id, $tenantId, $profileId]);
        }

        return ['name' => (string) $row['name'], 'before' => AskFirst::modeOf($row['asks_first'], $row['asks_how'])];
    }

    /**
     * Whether a person removed the app behind $asker, a proposal's principal id
     * or a list's app key, so what it asked for must not run any more. False for
     * an app that was never recorded.
     */
    public function isRemoved(int $tenantId, int $profileId, string $asker): bool
    {
        $row = $this->find($tenantId, $profileId, self::recordedKeyOf($asker));

        return $row !== null && $row['revoked_at'] !== null;
    }

    /**
     * What the newest sign-in of the app behind $asker allows, or null when it
     * was never recorded: what it asked for must not run with more than that.
     *
     * @return list<string>|null
     */
    public function scopeNow(int $tenantId, int $profileId, string $asker): ?array
    {
        $scope = json_decode((string) ($this->find($tenantId, $profileId, self::recordedKeyOf($asker))['scope'] ?? ''), true);

        return is_array($scope) ? array_values(array_filter($scope, 'is_string')) : null;
    }

    /** The app key of a proposal's principal id, or of a list's app key, which is one already. */
    private static function recordedKeyOf(string $asker): string
    {
        if (preg_match('/^(client|key|agent):/', $asker) === 1) {
            return $asker;
        }
        if (str_starts_with($asker, OAuthAccessTokenVerifier::AGENT_ID_PREFIX)) {
            return 'agent:' . substr($asker, strlen(OAuthAccessTokenVerifier::AGENT_ID_PREFIX), 40);
        }

        return self::keyOfAsker($asker) ?? 'key:' . substr(hash('sha256', $asker), 0, 40);
    }

    /** What a proposal of a signed-in app is kept under, before its hash. */
    private const ASKER_PREFIX = 'oauth-app:';

    /**
     * Who a proposal of a person's own app is kept under (WHIT-1892). An app
     * that signs in gets a new token id every time, so it goes by the app: it
     * finds its proposal again later, and asking twice stays one question.
     */
    public static function askerOf(McpPrincipal $principal): string
    {
        $key = self::namedKeyOf($principal);

        return $key !== null && str_starts_with($key, 'client:') ? self::ASKER_PREFIX . substr($key, strlen('client:')) : $principal->agentPrincipalId();
    }

    /** The app key behind {@see self::askerOf()}'s id, or null when it names no signed-in app. */
    public static function keyOfAsker(string $asker): ?string
    {
        return str_starts_with($asker, self::ASKER_PREFIX) ? 'client:' . substr($asker, strlen(self::ASKER_PREFIX)) : null;
    }

    /** The app $principal is calling from (WHIT-1729), or null when it is no app or was never recorded. */
    public function callingApp(McpPrincipal $principal): ?CallingApp
    {
        $key  = self::keyOf($principal);
        $kind = self::kindOf($principal);
        if ($key === null || $kind === null) {
            return null;
        }
        $row = $this->find($principal->tenantId, $principal->profileId, $key);

        return $row === null || $row['revoked_at'] !== null ? null : new CallingApp((int) $row['id'], $row['name'], $kind);
    }

    /** {@see self::keyOf()}, or null when the app gave no id of its own, which others would share. */
    public static function namedKeyOf(McpPrincipal $principal): ?string
    {
        return $principal->principalKind === 'oauth' && ($principal->clientId ?? $principal->clientKey ?? '') === '' ? null : self::keyOf($principal);
    }

    /** What names the app, hashed; null for a principal that is no app (a browser session). */
    public static function keyOf(McpPrincipal $principal): ?string
    {
        // An approved call goes by the app that asked, not by a token.
        $asker = self::keyOfAsker($principal->jti);
        if ($asker !== null) {
            return $asker;
        }
        if ($principal->principalKind === 'oauth') {
            return 'client:' . substr(hash('sha256', $principal->clientId ?? $principal->clientKey ?? ''), 0, 40);
        }
        if (str_starts_with($principal->jti, OAuthAccessTokenVerifier::AGENT_ID_PREFIX)) {
            // Already a hash of the client and the person.
            return 'agent:' . substr($principal->jti, strlen(OAuthAccessTokenVerifier::AGENT_ID_PREFIX), 40);
        }
        if (in_array($principal->principalKind, self::KINDS, true)) {
            return 'key:' . substr(hash('sha256', $principal->jti), 0, 40);
        }
        return null;
    }

    /** A personal key names itself: once removed it stays out, and a new key is a new app. */
    private static function isKey(string $appKey): bool
    {
        return str_starts_with($appKey, 'key:');
    }

    /** At most once a day per app, however often it tries. */
    private function noteRefused(McpPrincipal $principal, int $id, string $name, string $kind): void
    {
        $note = $this->db->prepare('UPDATE mcp_connected_apps SET refused_at = ? WHERE id = ? AND tenant_id = ? AND (refused_at IS NULL OR refused_at < ?)');
        $note->execute([self::now(), $id, $principal->tenantId, gmdate('Y-m-d H:i:s', time() - self::REFUSED_LOG_SECONDS)]);
        if ($note->rowCount() > 0) {
            $this->log('mcp.app.refused', $principal->tenantId, $principal->profileId, $id, $principal->profileId, $name, $kind);
        }
    }

    /** @param array<string, string> $extra */
    private function log(string $action, int $tenantId, int $actorProfileId, int $id, int $profileId, string $name, string $kind, array $extra = []): void
    {
        $this->audit?->record($action, [
            'tenant_id'     => $tenantId,
            'actor_user_id' => $actorProfileId,
            'target_type'   => 'mcp_app',
            'target_id'     => $id,
            'metadata'      => ['name' => $name, 'kind' => $kind, 'profile_id' => $profileId] + $extra,
        ]);
    }

    private static function kindOf(McpPrincipal $principal): ?string
    {
        return in_array($principal->principalKind, self::KINDS, true) ? $principal->principalKind : null;
    }

    private static function nameOf(McpPrincipal $principal, ?string $clientName): string
    {
        foreach ([$clientName, $principal->agentName, $principal->clientId] as $name) {
            if (is_string($name) && trim($name) !== '') {
                return mb_substr(trim($name), 0, 120);
            }
        }
        return 'AI app';
    }

    /** @return array{id: int|string, name: string, last_used_at: string, revoked_at: string|null, revoked_by: string|null, scope: string|null, scope_issued_at: int|string|null}|null */
    private function find(int $tenantId, int $profileId, string $key): ?array
    {
        $statement = $this->db->prepare('SELECT id, name, last_used_at, revoked_at, revoked_by, scope, scope_issued_at FROM mcp_connected_apps WHERE tenant_id = ? AND profile_id = ? AND app_key = ?');
        $statement->execute([$tenantId, $profileId, $key]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        /** @var array{id: int|string, name: string, last_used_at: string, revoked_at: string|null, revoked_by: string|null, scope: string|null, scope_issued_at: int|string|null}|false $row */
        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $extra */
    private function announce(string $event, int $tenantId, int $id, int $profileId, string $name, string $kind, array $extra = []): void
    {
        if ($this->hooks === null) {
            return;
        }
        try {
            $this->hooks->dispatch($event, [
                'tenant_id'  => $tenantId,
                'app_id'     => $id,
                'profile_id' => $profileId,
                'name'       => $name,
                'kind'       => $kind,
            ] + $extra);
        } catch (\Throwable $e) {
            // A notification: a listener changes nothing.
            \Whity\Core\Log\ScrubbedErrorLog::failure("[mcp] a listener on {$event} failed", $e);
        }
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function utc(string $stored): string
    {
        $time = strtotime($stored . ' UTC');
        return $time === false ? $stored : gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
