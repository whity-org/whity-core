<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth\OAuth;

/**
 * The permissions behind one MCP address, grouped by area, for an
 * authorization server's consent screen.
 *
 * Published as `scope_groups` in a split's Protected Resource Metadata (an
 * extension field: clients that don't know it ignore it). A consent screen can
 * then offer, per area, No access / Read / Read and edit, Cloudflare-style,
 * and put the chosen permission names in the token's `scope`. Whity Core
 * already reads permission names in a token as a narrowing of the caller's
 * RBAC ({@see \Whity\Mcp\Auth\McpScope}), so nothing here grants anything.
 *
 * An area is a toolset. Its read permissions gate the operations that only
 * read; its write permissions gate everything else. Operations with no
 * permission (role-only or open) can't be narrowed by a permission scope and
 * are left out.
 */
final class ScopeCatalogue
{
    /**
     * @param list<array<string, mixed>>                                         $tools       derived tools (name, annotations, _meta)
     * @param array<string, array{requiredRole: ?string, requiredPermission: ?string}> $access  tool name => what it needs
     * @param array<string, array{title?: string, titleAr?: string}>             $toolsetMeta toolset id => declared titles
     * @param list<string>                                                       $selectors   the split's toolsets (`acme.*`, `core.forms`)
     * @return list<array{id: string, title: string, titleAr: string, read: list<string>, write: list<string>}>
     */
    public static function build(array $tools, array $access, array $toolsetMeta, array $selectors): array
    {
        $groups = [];
        foreach ($tools as $tool) {
            $name    = $tool['name'] ?? null;
            $toolset = $tool['_meta'][\Whity\Mcp\Tools\ToolSurface::META_TOOLSET] ?? null;
            if (!is_string($name) || !is_string($toolset) || !self::selected($toolset, $selectors)) {
                continue;
            }
            $permission = $access[$name]['requiredPermission'] ?? null;
            if (!is_string($permission) || $permission === '') {
                continue;
            }
            $reads = ($tool['annotations']['readOnlyHint'] ?? false) === true;
            $groups[$toolset] ??= ['read' => [], 'write' => []];
            $groups[$toolset][$reads ? 'read' : 'write'][$permission] = true;
        }

        ksort($groups);
        $out = [];
        foreach ($groups as $id => $permissions) {
            $title   = $toolsetMeta[$id]['title'] ?? null;
            $titleAr = $toolsetMeta[$id]['titleAr'] ?? null;
            $read    = array_keys($permissions['read']);
            // A permission that gates a write is a write, even if a read uses it too.
            $write = array_keys($permissions['write']);
            $read  = array_values(array_diff($read, $write));
            sort($read);
            sort($write);
            $out[] = [
                'id'      => $id,
                'title'   => is_string($title) && $title !== '' ? $title : $id,
                'titleAr' => is_string($titleAr) && $titleAr !== '' ? $titleAr : (is_string($title) && $title !== '' ? $title : $id),
                'read'    => $read,
                'write'   => $write,
            ];
        }

        return $out;
    }

    /** @param list<string> $selectors */
    private static function selected(string $toolset, array $selectors): bool
    {
        foreach ($selectors as $selector) {
            if ($selector === $toolset) {
                return true;
            }
            if (str_ends_with($selector, '.*')) {
                $prefix = substr($selector, 0, -2);
                if ($toolset === $prefix || str_starts_with($toolset, $prefix . '.')) {
                    return true;
                }
            }
        }
        return false;
    }
}
