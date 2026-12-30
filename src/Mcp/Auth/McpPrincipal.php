<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth;

/**
 * Represents a validated MCP AI principal extracted from a bearer token.
 *
 * Returned by TokenValidator::validateMcpToken() on success. Immutable by
 * construction — FrankenPHP worker-safe (no static/global state).
 *
 * After migration 040 + step E cutover, MCP tokens carry only profile_id.
 * Both profileId and userId carry the same value (the profile_id) — userId
 * is retained to avoid breaking MCP server callers that still read it.
 */
final readonly class McpPrincipal
{
    /**
     * @param int      $profileId     Profile the token was issued to (profile_id claim).
     * @param int      $userId        Alias for profileId — retained for MCP server callers
     *                                that read it. Both are equal to profile_id post-cutover.
     * @param int      $tenantId      Tenant the token is scoped to.
     * @param string   $principalKind Token principal kind ('user' or 'session').
     * @param list<string> $scope     Granted scopes (e.g. ['tools:call']).
     * @param string   $jti           JWT ID (unique revocation handle).
     * @param ?string  $agentId       The agent's stable principal id when it is not the
     *                                jti: `agent:<assignmentId>` for a credential bound to
     *                                a workspace agent (WHIT-816), so the agent stays one
     *                                principal across all its credentials.
     * @param ?string  $resourceSplit The split an OAuth token was issued for (its `aud` is
     *                                `/mcp/<split>`): it works only there. Null works on
     *                                `/mcp` and every split (WHIT-765).
     * @param ?string  $agentSlug     The workspace agent this acts as, for the check at
     *                                `/mcp/agents/<slug>` (WHIT-819).
     * @param list<int>|null $onlyWorkspaces The workspaces the person picked, when not all of theirs.
     */
    public function __construct(
        public int $profileId,
        public int $userId,
        public int $tenantId,
        public string $principalKind,
        public array $scope,
        public string $jti,
        public ?string $agentId = null,
        public ?string $resourceSplit = null,
        public ?string $agentSlug = null,
        // WHIT-837: for an agent, the name to show (its credential's name, or
        // the Whity ID client's name); and the Whity ID `sub` the token came
        // with. Null when not known.
        public ?string $agentName = null,
        public ?string $subject = null,
        // WHIT-1532: a sign-in token covering all the person's workspaces
        // (it named none, and they have several). $tenantId is then the one
        // they last chose for this app; until they choose, it is only where
        // the connection is held ($workspaceChosen false) and no data is
        // touched there. $clientKey is the app the choice belongs to.
        public bool $allWorkspaces = false,
        public bool $workspaceChosen = true,
        public ?string $clientKey = null,
        // WHIT-1670: for an app that signed in, its OAuth client id and when
        // the person allowed it (Unix time; null when the sign-in server does
        // not say), for the connected-apps list.
        public ?string $clientId = null,
        public ?int $connectedAt = null,
        // WHIT-1892: when its token was issued (Unix time), so an older token
        // never brings back a scope that a newer sign-in made smaller.
        public ?int $issuedAt = null,
        // With $allWorkspaces: the only workspaces the person picked for this
        // app (ids), or null for every one of theirs.
        public ?array $onlyWorkspaces = null,
    ) {}

    /** The principal kind of an agent credential (ADR-0006 §3, WHIT-753). */
    public const KIND_AGENT = 'ai-agent';

    public function isAgent(): bool
    {
        return $this->principalKind === self::KIND_AGENT;
    }

    /**
     * The id proposals, actor columns and activity record for this agent: the
     * assignment's `agent:<id>` when bound to a workspace agent, else the jti
     * (which for a Whity ID agent is already its stable `oauth-agent:` id).
     */
    public function agentPrincipalId(): string
    {
        return $this->agentId ?? $this->jti;
    }

    /**
     * Who this principal acts as, for the audit trail and domain events: an
     * agent for the person who granted it, or the person themselves.
     */
    public function actor(): \Whity\Core\Audit\Actor
    {
        return $this->isAgent()
            ? \Whity\Core\Audit\Actor::agent($this->agentPrincipalId(), $this->userId)
            : \Whity\Core\Audit\Actor::person($this->userId);
    }
}
