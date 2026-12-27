<?php

declare(strict_types=1);

namespace Whity\Sdk;

/**
 * Optional: name and describe the toolsets a plugin's MCP tools live in
 * (SDK 1.52, WHIT-752, docs/design/MCP-TOOL-SURFACE.md §5.1 and §5.7).
 *
 * Every MCP tool belongs to one toolset. A plugin's tools are in its ROOT
 * toolset, named after the plugin (`Plugins\PeriodClose` → `period-close`),
 * unless a tool names a sub-toolset (`'toolset' => 'locks'` →
 * `period-close.locks`). Toolsets organise search results, let a token be
 * limited to some of them (`toolset:period-close.*`), and give a plugin its
 * own MCP endpoint (a split). They never grant access: that stays with each
 * tool's `requiredPermission`.
 *
 * Declaring them is optional. An undeclared toolset is shown with the
 * plugin's name. Declare one to give people and models a better title and a
 * one-line description, which `search_operations` shows before any tool.
 *
 * Each entry:
 *
 * - `id` (string): relative to the plugin's root; empty for the root itself.
 *   The host adds the prefix, so a plugin can't declare a toolset under
 *   another plugin's name or core's.
 * - `title` (string, at most 40 characters) and `titleAr` (Arabic, optional
 *   but expected: every visible string has an English and an Arabic label).
 * - `description` (string, one sentence, at most 160 characters).
 * - `split` (bool, optional): give this sub-toolset its own MCP endpoint. A
 *   root toolset always has one.
 * - `requiresEntitlement` (string, optional): an entitlement key a tenant
 *   needs for these tools to exist for it at all, for paid features.
 * - `listMode` (`'guided'`, optional): what the toolset's split lists when its
 *   URL names no mode: `init_session`, `search_operations`, then each
 *   operation the caller may call as its own tool, with no `call_operation`.
 *   For a connector listed in an AI app's directory.
 * - `guided` (bool, optional): the same as `listMode: 'guided'`.
 * - `writesNeedApproval` (bool, optional): a write an AI app asks for in this
 *   toolset is not run; it waits as a proposal in the person's Approvals until
 *   they accept it. Reads run as usual. The plugin's record types follow: core's
 *   own tools that trash, restore, retire, delete, bulk-change or tag them wait too.
 * - `toolListLimit` (int, optional, 10 to 500): the most operations this
 *   toolset's split lists as their own tools; the rest are found with
 *   `search_operations`. Reads are listed before writes.
 * - `everydayWords` (array, optional, SDK 1.281): what people say when they need
 *   this toolset, as `['en' => ['more customers', ...], 'ar' => ['زبائن أكثر', ...]]`:
 *   at most 40 sayings of at most 60 characters in each language. When all the
 *   words of a saying are in what an AI app searches for, in any order, the
 *   answer names this area with its title and description, and lists its
 *   operations when no operation matches by itself. Only people who can use
 *   the toolset are shown it.
 *
 * To make a plugin a directory connector, declare its root toolset with a
 * title, `titleAr`, a description and `guided: true`. Core does the rest: the
 * connector's name, one tool per operation with read and change labels from
 * each route's HTTP method, and the read and edit levels a consent screen
 * offers for each toolset (`toolset:<id>:read`, `toolset:<id>`).
 *
 * Refused entries are logged against the plugin and skipped; the plugin
 * still loads.
 *
 * @deprecated 1.161 Use {@see \Whity\Sdk\Contribute\PluginMcpToolsetsInterface}, the same type under the name it keeps in 2.0 (D6).
 *             This name keeps working through 2.0.x.
 */
interface PluginMcpToolsetsInterface
{
    /**
     * @return list<array{id: string, title: string, titleAr?: string, description: string, split?: bool, requiresEntitlement?: string, listMode?: 'guided', guided?: bool, writesNeedApproval?: bool, toolListLimit?: int, everydayWords?: array{en?: list<string>, ar?: list<string>}}>
     */
    public function getMcpToolsets(): array;
}
