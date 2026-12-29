<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth;

use Whity\Mcp\Tools\CoreToolsets;
use Whity\Mcp\Tools\ToolSurface;

/**
 * What an MCP token's `scope` grants (WHIT-695, ADR-0006 §3).
 *
 * A scope entry is one of two kinds:
 *
 * - A CAPABILITY — `tools:call`, `resources:read`, `prompts:read` — opens one
 *   family of MCP methods (see {@see self::METHOD_CAPABILITY}). These are the
 *   three the AI-principals screen offers.
 * - A PERMISSION name (`users:read`), or a whole resource (`users:*`). When a
 *   token names any, it reaches only tools, resources and prompts gated by one
 *   of them. Ungated and role-only items are out of reach for such a token.
 *
 * Scopes NARROW and never widen. Every check here is applied on top of the
 * principal's RBAC, never instead of it: a scope naming `users:delete` does
 * nothing for a principal whose role lacks it.
 *
 * Backward compatibility, deliberately:
 * - a token naming no capability keeps every method family. Tokens issued
 *   before enforcement could carry anything, and new ones cannot be issued
 *   that way ({@see self::issuanceErrors()} requires a capability);
 * - a token naming no permission keeps the principal's full RBAC;
 * - session bearers (principal kind `session`) carry no scope at all, so they
 *   keep both.
 *
 * The `tools:`, `resources:` and `prompts:` prefixes are reserved for
 * capabilities ({@see self::FAMILY_PREFIXES}): anything under them is read
 * as the capability, never as a permission.
 *
 * A third kind (WHIT-749, docs/design/MCP-TOOL-SURFACE.md §5.4): a TOOLSET,
 * `toolset:<id>` or `toolset:<prefix>.*`. When a token names any, it reaches
 * only tools in those toolsets, in tools/list, in search and in tools/call. A
 * token naming none keeps every toolset. Like permissions, toolsets narrow and
 * never widen, and the `toolset:` prefix is reserved.
 *
 * A toolset entry may carry a level: `toolset:<id>:read` reaches only that
 * toolset's read-only tools (readOnlyHint), so a consent screen can offer
 * Read and Read and edit per area without naming permissions. The bare
 * `toolset:<id>` reaches all of the toolset. RBAC still applies on top.
 */
final class McpScope
{
    public const TOOLS_CALL     = 'tools:call';
    public const RESOURCES_READ = 'resources:read';
    public const PROMPTS_READ   = 'prompts:read';

    public const CAPABILITIES = [self::TOOLS_CALL, self::RESOURCES_READ, self::PROMPTS_READ];

    /**
     * The capability each MCP method needs. Methods not listed (initialize,
     * ping, notifications) need none: they reveal nothing and do nothing.
     */
    private const METHOD_CAPABILITY = [
        'tools/list'               => self::TOOLS_CALL,
        'tools/call'               => self::TOOLS_CALL,
        'resources/list'           => self::RESOURCES_READ,
        'resources/templates/list' => self::RESOURCES_READ,
        'resources/read'           => self::RESOURCES_READ,
        'prompts/list'             => self::PROMPTS_READ,
        'prompts/get'              => self::PROMPTS_READ,
    ];

    /**
     * Every entry under one of these prefixes means that family's capability.
     * Scopes went unchecked until WHIT-695, so tokens carry spellings such as
     * `tools:list` (session bearers did) or `prompts:get`; folding them in
     * keeps them from being read as permission names, which would narrow the
     * token to nothing. It also reserves the prefixes: no permission may live
     * under them.
     */
    private const FAMILY_PREFIXES = [
        'tools:'     => self::TOOLS_CALL,
        'resources:' => self::RESOURCES_READ,
        'prompts:'   => self::PROMPTS_READ,
    ];

    public const TOOLSET_PREFIX = 'toolset:';

    /** Suffix of a toolset entry that reaches only the toolset's read-only tools. */
    public const READ_LEVEL = ':read';

    /** A toolset entry that names nothing, so a token holding only this one reaches no toolset. */
    public const NO_TOOLSET = self::TOOLSET_PREFIX . '(none)';

    /** A permission entry that names nothing, so a scope holding only this one reaches no permission. */
    public const NO_PERMISSION = '(none)';

    /** @var list<string> */
    private readonly array $scope;

    /** @param list<string> $scope */
    public function __construct(array $scope)
    {
        $this->scope = array_values(array_unique(array_map(self::canonical(...), $scope)));
    }

    public static function of(McpPrincipal $principal): self
    {
        return new self(array_values(array_filter($principal->scope, 'is_string')));
    }

    /** Whether the token may call this JSON-RPC method at all. */
    public function allowsMethod(string $method): bool
    {
        $needed = self::METHOD_CAPABILITY[$method] ?? null;
        if ($needed === null) {
            return true;
        }

        $held = array_intersect($this->scope, self::CAPABILITIES);
        return $held === [] || in_array($needed, $held, true);
    }

    /**
     * Whether the token's permission narrowing lets it reach an item gated by
     * $requiredPermission (null for ungated and role-only items). RBAC is a
     * separate check and still applies.
     */
    public function allowsPermission(?string $requiredPermission): bool
    {
        $narrowing = $this->permissionEntries();
        if ($narrowing === []) {
            return true;
        }
        if ($requiredPermission === null || $requiredPermission === '') {
            return false;
        }

        foreach ($narrowing as $entry) {
            if ($entry === $requiredPermission) {
                return true;
            }
            if (str_ends_with($entry, ':*') && str_starts_with($requiredPermission, substr($entry, 0, -1))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the token's toolset narrowing lets it reach a tool in $toolset
     * (WHIT-749). A tool with no toolset is out of reach for a narrowed token.
     * $readOnly says whether the tool only reads: a `toolset:<id>:read` entry
     * reaches only those.
     */
    public function allowsToolset(?string $toolset, bool $readOnly = false): bool
    {
        $narrowing = $this->toolsetEntries();
        if ($narrowing === []) {
            return true;
        }
        if ($toolset === null || $toolset === '') {
            return false;
        }

        foreach ($narrowing as $entry) {
            if (str_ends_with($entry, self::READ_LEVEL)) {
                if (!$readOnly) {
                    continue;
                }
                $entry = substr($entry, 0, -strlen(self::READ_LEVEL));
            }
            if ($entry === $toolset) {
                return true;
            }
            // `acme.*` is acme itself and everything under it.
            if (str_ends_with($entry, '.*')) {
                $root = substr($entry, 0, -2);
                if ($toolset === $root || str_starts_with($toolset, $root . '.')) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The toolsets the token is narrowed to, as written (`core.forms`,
     * `acme.*`); empty when it names none.
     *
     * @return list<string>
     */
    public function toolsetEntries(): array
    {
        $out = [];
        foreach ($this->scope as $entry) {
            if (str_starts_with($entry, self::TOOLSET_PREFIX)) {
                $out[] = substr($entry, strlen(self::TOOLSET_PREFIX));
            }
        }
        return $out;
    }

    /**
     * Whether the token reaches anything of a plugin, by its root toolset: the
     * root itself or any area under it. For a plugin's prompts, which belong
     * to the whole plugin and return fixed text, never data (WHIT-1730).
     */
    public function reachesInto(?string $root): bool
    {
        if ($this->allowsToolset($root, true)) {
            return true;
        }
        if ($root === null || $root === '') {
            return false;
        }
        foreach ($this->toolsetEntries() as $entry) {
            if (ToolSurface::isWithin(self::toolsetIdOf($entry), $root)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The toolset entries two scopes both allow (WHIT-1730): what a workspace
     * agent may reach through a token that names areas of its own. A side that
     * names none sets no limit; two that share nothing give
     * {@see self::NO_TOOLSET}, never an empty list, which would mean everything.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @return list<string> entries with their `toolset:` prefix
     */
    public static function narrowerToolsets(array $a, array $b): array
    {
        $ours   = (new self($a))->toolsetEntries();
        $theirs = (new self($b))->toolsetEntries();
        if ($ours === [] || $theirs === []) {
            $only = $ours === [] ? $theirs : $ours;
            return array_map(static fn (string $entry): string => self::TOOLSET_PREFIX . $entry, $only);
        }

        $shared = [];
        foreach ($ours as $x) {
            foreach ($theirs as $y) {
                $both = self::sharedEntry($x, $y);
                if ($both !== null) {
                    $shared[] = self::TOOLSET_PREFIX . $both;
                }
            }
        }
        return $shared === [] ? [self::NO_TOOLSET] : array_values(array_unique($shared));
    }

    /**
     * What two scopes of one connection both allow (WHIT-1892): the scope it
     * had when it asked, and the one it has now. Whichever is smaller wins, for
     * methods, permissions and toolsets. An agent's grant is not narrowed here:
     * it is a setting, not a limit, so the one of now ($now) counts.
     *
     * @param list<string> $asked
     * @param list<string> $now
     * @return list<string>
     */
    public static function narrower(array $asked, array $now): array
    {
        $a = new self($asked);
        $b = new self($now);

        $heldA = array_intersect($a->scope, self::CAPABILITIES);
        $heldB = array_intersect($b->scope, self::CAPABILITIES);
        $both  = $heldA === [] || $heldB === [] ? [...$heldA, ...$heldB] : array_intersect($heldA, $heldB);

        $ours   = $a->permissionEntries();
        $theirs = $b->permissionEntries();
        if ($ours === [] || $theirs === []) {
            $permissions = [...$ours, ...$theirs];
        } else {
            // An entry is kept when the other side reaches all of it.
            $permissions = [
                ...array_filter($ours, $b->allowsPermission(...)),
                ...array_filter($theirs, $a->allowsPermission(...)),
            ];
        }
        // Nothing in common must not read as "no limit".
        if (($permissions === [] && $ours !== []) || ($both === [] && $heldA !== [])) {
            $permissions = [self::NO_PERMISSION];
        }

        return array_values(array_unique([
            ...$both,
            ...$permissions,
            ...self::narrowerToolsets($asked, $now),
            ...array_filter($b->scope, static fn (string $entry): bool => str_starts_with($entry, AgentScopeGrant::PREFIX)),
        ]));
    }

    /** What two toolset entries both reach: the inner of the two, read-only when either is. Null when they are apart. */
    private static function sharedEntry(string $x, string $y): ?string
    {
        $read = str_ends_with($x, self::READ_LEVEL) || str_ends_with($y, self::READ_LEVEL) ? self::READ_LEVEL : '';
        $x    = self::withoutLevel($x);
        $y    = self::withoutLevel($y);

        return match (true) {
            $x === $y || self::covers($y, $x) => $x . $read,
            self::covers($x, $y)              => $y . $read,
            default                           => null,
        };
    }

    /** Whether $outer (no level) reaches everything $inner (no level) does. */
    private static function covers(string $outer, string $inner): bool
    {
        return $outer === $inner
            || (str_ends_with($outer, '.*') && ToolSurface::isWithin(self::toolsetIdOf($inner), self::toolsetIdOf($outer)));
    }

    private static function withoutLevel(string $entry): string
    {
        return str_ends_with($entry, self::READ_LEVEL) ? substr($entry, 0, -strlen(self::READ_LEVEL)) : $entry;
    }

    /** The toolset an entry names, without its level or wildcard. */
    private static function toolsetIdOf(string $entry): string
    {
        $entry = self::withoutLevel($entry);

        return str_ends_with($entry, '.*') ? substr($entry, 0, -2) : $entry;
    }

    /**
     * Problems with a scope requested at issuance, as messages; empty when it
     * is acceptable. It must name at least one capability, and every other
     * entry must be a known permission or a `resource:*` matching one.
     *
     * @param list<string>          $scope
     * @param list<string>          $knownPermissions
     * @return list<string>
     */
    public static function issuanceErrors(array $scope, array $knownPermissions): array
    {
        $normalized = new self($scope);
        $errors     = [];
        if (array_intersect($normalized->scope, self::CAPABILITIES) === []) {
            $errors[] = 'scope must include at least one of: ' . implode(', ', self::CAPABILITIES);
        }

        // WHIT-753: an agent's per-permission grant (`grant:<permission>=<mode>`).
        foreach (AgentScopeGrant::issuanceErrors($normalized->scope, $knownPermissions) as $error) {
            $errors[] = $error;
        }

        foreach ($normalized->toolsetEntries() as $toolset) {
            $error = self::toolsetError($toolset);
            if ($error !== null) {
                $errors[] = $error;
            }
        }

        foreach ($normalized->permissionEntries() as $entry) {
            if (str_ends_with($entry, ':*')) {
                $prefix = substr($entry, 0, -1);
                $matches = array_filter($knownPermissions, static fn (string $p): bool => str_starts_with($p, $prefix));
                if ($prefix === ':' || $matches === []) {
                    $errors[] = "unknown permission resource: {$entry}";
                }
            } elseif (!in_array($entry, $knownPermissions, true)) {
                $errors[] = "unknown scope entry: {$entry}";
            }
        }

        return $errors;
    }

    /**
     * Why a requested toolset entry is refused, or null. Core toolsets must be
     * ones core defines; a plugin's can only be checked for shape, because a
     * token may be issued before the plugin is installed.
     */
    private static function toolsetError(string $toolset): ?string
    {
        $id = str_ends_with($toolset, self::READ_LEVEL) ? substr($toolset, 0, -strlen(self::READ_LEVEL)) : $toolset;
        $id = str_ends_with($id, '.*') ? substr($id, 0, -2) : $id;
        if (!ToolSurface::isToolsetId($id)) {
            return "malformed toolset: toolset:{$toolset}";
        }
        if ($id === 'core') {
            return null;
        }
        if (str_starts_with($id, 'core.')) {
            foreach (array_keys(CoreToolsets::TOOLSETS) as $core) {
                if (ToolSurface::isWithin($id, $core)) {
                    return null;
                }
            }
            return "unknown toolset: toolset:{$toolset}";
        }
        return null;
    }

    private static function canonical(string $entry): string
    {
        foreach (self::FAMILY_PREFIXES as $prefix => $capability) {
            if (str_starts_with($entry, $prefix)) {
                return $capability;
            }
        }
        return $entry;
    }

    /** @return list<string> */
    private function permissionEntries(): array
    {
        return array_values(array_filter(
            array_diff($this->scope, self::CAPABILITIES),
            static fn (string $entry): bool => !str_starts_with($entry, self::TOOLSET_PREFIX)
                && !str_starts_with($entry, AgentScopeGrant::PREFIX),
        ));
    }
}
