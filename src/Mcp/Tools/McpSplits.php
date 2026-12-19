<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

/**
 * The MCP splits: one slice of the server at its own URL, `/mcp/<split>`
 * (WHIT-765, docs/design/MCP-TOOL-SURFACE.md §5.12).
 *
 * A split is a named toolset selection served by the same server, with the same
 * auth, RBAC, audit and rate limits. Unlike `?toolsets=`, it is a hard boundary:
 * what is outside it doesn't exist there. The single `/mcp` stays the recommended
 * connection; splits are for narrow clients and hard boundaries.
 *
 * Three sources, in order of precedence: core's areas; composite splits an
 * operator names in MCP_SPLITS (`sales=core.forms,acme.*;ops=core.time`); and
 * plugins' toolsets, read each time through $pluginToolsets, since plugins load
 * after this is built. A plugin whose id collides with a reserved name is
 * served at `x-<id>`.
 */
final class McpSplits
{
    /** Core's areas: split name => the toolsets it serves. */
    public const CORE = [
        'documents' => ['core.documents.*'],
        'forms'     => ['core.forms.*'],
        'convening' => ['core.convening.*'],
        'people'    => ['core.people.*'],
        'inbox'     => ['core.inbox.*'],
        'admin'     => ['core.settings.*', 'core.taxonomy.*', 'core.time.*', 'core.plugins.*', 'core.agents.*'],
        'billing'   => ['core.billing.*'],
        'security'  => ['core.security.*'],
        'platform'  => ['core.platform.*'],
    ];

    /** `/mcp/agents/<slug>` belongs to workspace agents (WHIT-819). */
    private const RESERVED = ['agents'];

    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,63}$/';

    /** @var array<string, list<string>> */
    private array $composite = [];

    /**
     * @param (\Closure(): list<string>)|null           $pluginToolsets the toolset ids plugins serve as splits
     * @param (\Closure(): array<string, string>)|null $pluginTitles   plugin toolset id => the title its plugin declared
     */
    public function __construct(
        private readonly ?\Closure $pluginToolsets = null,
        ?string $composite = null,
        private readonly ?\Closure $pluginTitles = null,
        /** @var (\Closure(): array<string, string>)|null plugin toolset id => its split's default list mode */
        private readonly ?\Closure $pluginModes = null,
    ) {
        foreach (explode(';', (string) $composite) as $entry) {
            [$name, $toolsets] = array_pad(explode('=', $entry, 2), 2, '');
            $name     = trim($name);
            $toolsets = array_values(array_filter(array_map('trim', explode(',', $toolsets)), static function (string $toolset): bool {
                return $toolset !== '' && ToolSurface::isToolsetId(str_ends_with($toolset, '.*') ? substr($toolset, 0, -2) : $toolset);
            }));
            if ($toolsets !== [] && preg_match(self::NAME_PATTERN, $name) === 1 && !isset(self::CORE[$name]) && !in_array($name, self::RESERVED, true)) {
                $this->composite[$name] = $toolsets;
            }
        }
    }

    /** @return list<string>|null the toolsets a split serves, or null when there is no such split */
    public function toolsetsOf(string $name): ?array
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * The display name of a split that serves one plugin toolset: the title
     * its plugin declared (PluginMcpToolsetsInterface). Null for core and
     * operator splits, an unknown name, or a toolset with no declared title,
     * so callers fall back to the platform's own naming.
     */
    public function titleOf(string $name): ?string
    {
        $id = $this->pluginToolsetOf($name);
        if ($id === null) {
            return null;
        }
        $titles = $this->pluginTitles !== null ? ($this->pluginTitles)() : [];
        $title  = $titles[$id] ?? null;
        return is_string($title) && trim($title) !== '' ? trim($title) : null;
    }

    /** The list mode a split serves when its URL names none, or null for the server's own default. */
    public function defaultModeOf(string $name): ?string
    {
        $id = $this->pluginToolsetOf($name);
        if ($id === null || $this->pluginModes === null) {
            return null;
        }
        $mode = ($this->pluginModes)()[$id] ?? null;
        return is_string($mode) && in_array($mode, ToolSurfaceRequest::MODES, true) ? $mode : null;
    }

    /** The one plugin toolset a split serves, or null for core, operator and unknown splits. */
    private function pluginToolsetOf(string $name): ?string
    {
        $toolsets = $this->toolsetsOf($name);
        if ($toolsets === null || count($toolsets) !== 1 || isset(self::CORE[$name]) || isset($this->composite[$name])) {
            return null;
        }
        return str_ends_with($toolsets[0], '.*') ? substr($toolsets[0], 0, -2) : $toolsets[0];
    }

    /** @return array<string, list<string>> every split, name => toolsets */
    public function all(): array
    {
        $splits = self::CORE + $this->composite;
        foreach ($this->pluginToolsets !== null ? ($this->pluginToolsets)() : [] as $id) {
            if (preg_match(self::NAME_PATTERN, $id) !== 1) {
                continue;
            }
            $name = isset($splits[$id]) || in_array($id, self::RESERVED, true) ? 'x-' . $id : $id;
            $splits[$name] ??= [$id . '.*'];
        }

        return $splits;
    }
}
