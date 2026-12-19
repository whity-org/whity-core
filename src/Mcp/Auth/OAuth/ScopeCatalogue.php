<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth\OAuth;

use Whity\Mcp\Auth\McpScope;
use Whity\Mcp\Tools\ToolSurface;

/**
 * The areas behind one MCP address and the access levels each offers, for an
 * authorization server's consent screen.
 *
 * Published as `scope_groups` in a split's Protected Resource Metadata (an
 * extension field: clients that don't know it ignore it). A consent screen
 * offers, per area, No access / Read / Read and edit, Cloudflare-style, and
 * puts the chosen levels' scopes in the token:
 *
 * - Read is `toolset:<id>:read`: only the area's read-only tools.
 * - Read and edit is `toolset:<id>`: all of the area's tools.
 *
 * Whity Core reads both as a narrowing of the caller's RBAC
 * ({@see McpScope::allowsToolset()}), so nothing here grants anything. The
 * level follows each tool's readOnlyHint, not its permission: plugins often
 * gate a write with a read permission (deciding on a letter the person can
 * see), and a permission-based Read would either lose that permission or
 * hand over the write.
 *
 * An area is a toolset in the split. A sub-toolset its plugin serves as a
 * split of its own (`split: true`) is that address's business and is left out.
 */
final class ScopeCatalogue
{
    /**
     * @param list<array<string, mixed>>                                        $tools       derived and authored tools (name, annotations, _meta)
     * @param array<string, array{title?: string, titleAr?: string, split?: bool}> $toolsetMeta toolset id => declared titles and whether it is its own split
     * @param list<string>                                                      $selectors   the split's toolsets (`acme.*`, `core.forms`)
     * @return list<array{id: string, title: string, titleAr: string, levels: array{read?: string, edit?: string}}>
     */
    public static function build(array $tools, array $toolsetMeta, array $selectors): array
    {
        $roots = array_map(static fn (string $s): string => str_ends_with($s, '.*') ? substr($s, 0, -2) : $s, $selectors);
        $areas = [];
        foreach ($tools as $tool) {
            $toolset = $tool['_meta'][ToolSurface::META_TOOLSET] ?? null;
            if (!is_string($toolset) || !self::selected($toolset, $selectors)) {
                continue;
            }
            if (($toolsetMeta[$toolset]['split'] ?? false) === true && !in_array($toolset, $roots, true)) {
                continue;
            }
            $reads = ($tool['annotations']['readOnlyHint'] ?? false) === true;
            $areas[$toolset] ??= ['read' => false, 'edit' => false];
            $areas[$toolset][$reads ? 'read' : 'edit'] = true;
        }

        ksort($areas);
        $out = [];
        foreach ($areas as $id => $has) {
            $title   = $toolsetMeta[$id]['title'] ?? null;
            $title   = is_string($title) && trim($title) !== '' ? trim($title) : $id;
            $titleAr = $toolsetMeta[$id]['titleAr'] ?? null;
            $levels  = [];
            if ($has['read']) {
                $levels['read'] = McpScope::TOOLSET_PREFIX . $id . McpScope::READ_LEVEL;
            }
            if ($has['edit']) {
                $levels['edit'] = McpScope::TOOLSET_PREFIX . $id;
            }
            $out[] = [
                'id'      => $id,
                'title'   => $title,
                'titleAr' => is_string($titleAr) && trim($titleAr) !== '' ? trim($titleAr) : $title,
                'levels'  => $levels,
            ];
        }

        return $out;
    }

    /** @param list<string> $selectors */
    private static function selected(string $toolset, array $selectors): bool
    {
        foreach ($selectors as $selector) {
            $root = str_ends_with($selector, '.*') ? substr($selector, 0, -2) : $selector;
            if ($toolset === $root || (str_ends_with($selector, '.*') && str_starts_with($toolset, $root . '.'))) {
                return true;
            }
        }
        return false;
    }
}
