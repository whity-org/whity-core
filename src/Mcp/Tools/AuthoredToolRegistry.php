<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

use Whity\Core\Container\HostWiredService;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;

/**
 * The hand-authored MCP tools plugins contribute (SDK 1.43,
 * {@see \Whity\Sdk\PluginMcpToolsInterface}).
 *
 * The sibling of {@see ToolDeriver}, and deliberately a separate object rather
 * than a branch inside it. The deriver's whole job is reading the route table;
 * a tool that has no route has nothing for it to read, and folding the two
 * together would put a null-route special case through every method that
 * currently assumes a declaration exists.
 *
 * WHO WINS A NAME COLLISION, AND WHY IT IS THE DERIVED TOOL
 * ---------------------------------------------------------
 * A derived tool's name is already published twice over — in the OpenAPI
 * document and in the generated typed clients — so letting an authored tool
 * silently take it would leave two descriptions of one name disagreeing, with
 * nothing reporting the divergence. The authored duplicate is refused and
 * logged.
 *
 * A plugin that genuinely wants the name says so by suppressing derivation for
 * its own routes, which removes the competitor rather than shadowing it.
 *
 * ORDER WITHIN THE AUTHORED SET is first-registration-wins, matching the
 * PromptRegistry's rule for the same reason: two plugins claiming one name is a
 * packaging mistake, and picking a winner by load order at least makes it
 * stable and reportable.
 *
 * HOST-WIRED ({@see HostWiredService}). An improvised, empty instance is
 * indistinguishable from a correct one — "this deployment has no tool-authoring
 * plugin" is a perfectly ordinary state — so a caller handed a fresh registry
 * would find no tool and report none, which is precisely the silent failure the
 * marker exists to prevent.
 */
final class AuthoredToolRegistry implements HostWiredService
{
    /**
     * name => the registered tool.
     *
     * @var array<string, array{
     *     name: string,
     *     description: string,
     *     inputSchema: array<string, mixed>,
     *     annotations: ?array<string, bool|string>,
     *     handler: callable,
     *     requiredRole: ?string,
     *     requiredPermission: ?string,
     *     plugin: string,
     *     toolset: string,
     *     visibility: string,
     *     agentPolicy: string,
     *     readsOnly: bool,
     *     undo: array{windowSeconds: int, operation: ?string, handler: ?callable, arguments: array<string, mixed>, read: ?array<string, mixed>}|null,
     *     preview: ?callable,
     *     version: ?callable,
     *     titles: array{en?: string, ar?: string},
     *     answersInFull: bool,
     *     answersPrivately: bool
     * }>
     */
    private array $tools = [];

    /**
     * Plugin namespace prefixes that asked for their own routes not to be
     * derived.
     *
     * @var array<string, true>
     */
    private array $suppressedPlugins = [];

    /** @var array<string, array{id: string, title: string, titleAr: string, description: string, split: bool, requiresEntitlement: ?string, plugin: string, listMode: ?string, writesNeedApproval: bool, toolListLimit: ?int, everydayWords: list<string>}> */
    private array $toolsets = [];

    /** @var array<string, array{relative: string, plugin: string, texts: array{jobs: array<string, array{when: array{en: string, ar: string}, tools: list<string>, how: ?array{en: string, ar: string}}>, avoid: array<string, array{en: string, ar: string}>, next: array<string, array{text: array{en: string, ar: string}, tool: ?string}>}, choose: \Closure(string, \Whity\Sdk\Mcp\McpToolContext): mixed}> */
    private array $guidance = [];

    /** @var array<string, true> plugin name => one of its toolsets declared `writesNeedApproval` */
    private array $recordsNeedApproval = [];

    /** @var list<string> */
    private array $warnings = [];

    /** A description is read by a model on every search; longer is cost, not clarity. */
    public const MAX_DESCRIPTION = 500;

    /** Characters of a tool's title for the person (SDK 1.249). */
    public const MAX_TITLE = 80;

    /**
     * Register one descriptor. Returns null on success, or the reason it was
     * refused — the caller logs it against the contributing plugin.
     *
     * Validation is done HERE rather than trusted from the plugin, because a
     * descriptor is plain plugin data: `handler` in particular is called later,
     * on a request, and a non-callable discovered then would surface as a
     * dispatcher crash rather than a load-time warning.
     *
     * $ownTool is core saying that core wrote the handler (WHIT-2168): only then
     * does the tool's `readOnlyHint` count as core's own word that it reads, so an
     * agent isn't held for a person's approval to look something up. It is an
     * argument and not a descriptor key, so a plugin can't say it about itself.
     *
     * @param array<string, mixed> $descriptor
     */
    public function register(array $descriptor, string $pluginKey, bool $ownTool = false): ?string
    {
        $name = $descriptor['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            return 'missing or empty `name`';
        }
        $description = $descriptor['description'] ?? null;
        if (!is_string($description) || trim($description) === '') {
            return "tool '{$name}' has a missing or empty `description`";
        }
        $schema = $descriptor['inputSchema'] ?? null;
        if (!is_array($schema)) {
            return "tool '{$name}' has a missing or non-array `inputSchema`";
        }
        $handler = $descriptor['handler'] ?? null;
        if (!is_callable($handler)) {
            return "tool '{$name}' has a missing or non-callable `handler`";
        }
        if (isset($this->tools[$name])) {
            return "tool '{$name}' is already registered by plugin '{$this->tools[$name]['plugin']}' — duplicate dropped";
        }

        $role = $descriptor['requiredRole'] ?? null;
        $permission = $descriptor['requiredPermission'] ?? null;
        $hasRole = is_string($role) && $role !== '';
        $hasPermission = is_string($permission) && $permission !== '';

        // FAIL CLOSED. A derived tool inherits its route's RBAC gate, and a
        // route that declares none is visibly open in the route table and in
        // the route-catalogue CI check. An authored tool has no route, so an
        // omitted permission is visible nowhere at all — it would simply be
        // callable by every authenticated MCP principal, and nothing would say
        // so.
        //
        // `open: true` keeps a genuinely public tool expressible. Without that
        // escape the rule would be worse than this one, not better: authors
        // would mint a dummy permission to satisfy it, and a permission that
        // exists only to be granted to everybody is a lie the catalogue then
        // carries forever.
        if (!$hasRole && !$hasPermission && ($descriptor['open'] ?? false) !== true) {
            return "tool '{$name}' declares neither `requiredRole` nor `requiredPermission`; "
                . 'add one, or set `open: true` to state deliberately that any authenticated caller may invoke it';
        }

        // SDK 1.52 (WHIT-752): name and description budgets, toolset,
        // visibility, agent policy and undo. Refusals here are load-time
        // warnings for the author, never a broken dispatcher later.
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) !== 1) {
            return "tool '{$name}' has a name outside [A-Za-z0-9_-]{1,64}, which some model APIs refuse";
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            return "tool '{$name}' has a description over " . self::MAX_DESCRIPTION . ' characters';
        }
        $root = CoreToolsets::pluginToolsetIdForClass($pluginKey);
        $slug = str_replace('-', '_', $root);
        if (!str_starts_with($name, $slug . '_')) {
            $this->warnings[] = "tool '{$name}' should start with '{$slug}_'; unprefixed names are deprecated and refused from SDK 2.0";
        }
        $toolset = self::toolset($descriptor['toolset'] ?? null, $root);
        if ($toolset === null) {
            return "tool '{$name}' names a toolset outside its plugin's own ('{$root}')";
        }
        $annotations = ToolAnnotations::sanitize($descriptor['annotations'] ?? null);
        $contradiction = ToolAnnotations::contradiction($annotations);
        if ($contradiction !== null) {
            return "tool '{$name}' {$contradiction}";
        }
        $visibility  = $descriptor['visibility'] ?? ToolSurface::VISIBILITY_DISCOVERABLE;
        if (!in_array($visibility, [ToolSurface::VISIBILITY_ALWAYS_ON, ToolSurface::VISIBILITY_DISCOVERABLE], true)) {
            return "tool '{$name}' has visibility " . json_encode($visibility) . "; use 'always-on' or 'discoverable'";
        }
        if ($visibility === ToolSurface::VISIBILITY_ALWAYS_ON) {
            // Every write goes through search and call (owner decision 4).
            if (($annotations['readOnlyHint'] ?? false) !== true) {
                return "tool '{$name}' is always-on but not read-only; declare annotations.readOnlyHint: true, or make it discoverable";
            }
            // One always-on tool per plugin (owner decision 5). A second is
            // demoted rather than refused, so the tool still works.
            foreach ($this->tools as $other) {
                if ($other['plugin'] === $pluginKey && $other['visibility'] === ToolSurface::VISIBILITY_ALWAYS_ON) {
                    $this->warnings[] = "tool '{$name}' asked to be always-on, but '{$other['name']}' already is; a plugin gets one, so it is discoverable";
                    $visibility = ToolSurface::VISIBILITY_DISCOVERABLE;
                    break;
                }
            }
        }
        $agentPolicy = $descriptor['agentPolicy'] ?? ToolSurface::AGENT_ALLOW;
        if (!in_array($agentPolicy, ToolSurface::AGENT_POLICIES, true)) {
            return "tool '{$name}' has agentPolicy " . json_encode($agentPolicy) . '; use ' . implode(', ', ToolSurface::AGENT_POLICIES);
        }
        $undo = self::undo($descriptor['undo'] ?? null);
        if ($undo === false) {
            return "tool '{$name}' has a malformed undo; use ['windowSeconds' => int > 0, 'operation' => string] or 'handler' => callable";
        }
        // SDK 1.78 (WHIT-991): what an agent's proposal of this tool would change,
        // for the person deciding it. Run by the host read-only and rolled back.
        $preview = $descriptor['preview'] ?? null;
        if ($preview !== null && !is_callable($preview)) {
            return "tool '{$name}' has a non-callable `preview`; use fn(array \$arguments, McpToolContext \$context): ?array";
        }

        // SDK 1.249 (WHIT-1766): the version of what a call acts on, compared again
        // before an approved call runs.
        $version = $descriptor['version'] ?? null;
        if ($version !== null && !is_callable($version)) {
            return "tool '{$name}' has a non-callable `version`; use fn(array \$arguments, McpToolContext \$context): string|int|null";
        }
        // SDK 1.261 (WHIT-1844): the app that asked may read what an approved call answered.
        $answer = $descriptor['resultAfterApproval'] ?? null;
        if ($answer !== null && !ToolSurface::answersInFull($answer)) {
            return "tool '{$name}' has resultAfterApproval " . json_encode($answer) . "; use '" . ToolSurface::RESULT_FULL . "', or leave it out";
        }
        // WHIT-1892: its answer can't be handed over after an approval, so it is never asked for.
        $private = $descriptor['answersPrivately'] ?? false;
        if (!is_bool($private)) {
            return "tool '{$name}' has answersPrivately " . json_encode($private) . '; use true, or leave it out';
        }
        if ($private && $answer !== null) {
            return "tool '{$name}' has both answersPrivately and resultAfterApproval; a private answer is not kept for the app, so choose one";
        }
        // SDK 1.249: the tool in plain words for the person, in both languages.
        $titles = [];
        foreach (['en' => 'title', 'ar' => 'titleAr'] as $language => $key) {
            $title = $descriptor[$key] ?? null;
            if ($title === null) {
                continue;
            }
            if (!is_string($title) || trim($title) === '' || mb_strlen($title) > self::MAX_TITLE) {
                $this->warnings[] = "tool '{$name}' has a `{$key}` that is empty or over " . self::MAX_TITLE . ' characters, so it is not used';
                continue;
            }
            $titles[$language] = trim($title);
        }

        $this->tools[$name] = [
            'name'               => $name,
            'description'        => $description,
            'inputSchema'        => $schema,
            // WHIT-706: only what the plugin declares. An authored tool has no
            // HTTP method to derive hints from, and a guessed "read-only" is
            // worse than none: the spec's defaults are the cautious reading.
            'annotations'        => $annotations,
            'handler'            => $handler,
            'requiredRole'       => is_string($role) && $role !== '' ? $role : null,
            'requiredPermission' => is_string($permission) && $permission !== '' ? $permission : null,
            'plugin'             => $pluginKey,
            'toolset'            => $toolset,
            'visibility'         => $visibility,
            'agentPolicy'        => $agentPolicy,
            'readsOnly'          => $ownTool && ($annotations['readOnlyHint'] ?? false) === true,
            'undo'               => $undo,
            'preview'            => $preview,
            'version'            => $version,
            'titles'             => $titles,
            'answersInFull'      => $answer !== null,
            'answersPrivately'   => $private,
        ];

        return null;
    }

    /**
     * A tool's title for the person, by language; empty when it gave none (SDK 1.249).
     *
     * @return array{en?: string, ar?: string}
     */
    public function titlesOf(string $name): array
    {
        return $this->tools[$name]['titles'] ?? [];
    }

    /** Whether the tool says its answer is safe for the app that asked (SDK 1.261). */
    public function answersInFull(string $name): bool
    {
        return $this->tools[$name]['answersInFull'] ?? false;
    }

    /** Whether the tool says its answer is private, so nobody can be given it after an approval. */
    public function answersPrivately(string $name): bool
    {
        return $this->tools[$name]['answersPrivately'] ?? false;
    }

    /**
     * Register a plugin's toolset declarations (SDK 1.52,
     * {@see \Whity\Sdk\PluginMcpToolsetsInterface}). Ids are relative to the
     * plugin's root toolset, which the host prefixes; an empty id is the root.
     * Returns the reasons any were refused, for the caller to log.
     *
     * @param array<mixed> $declarations
     * @param string|null  $pluginName   The name its record types are registered under.
     * @return list<string>
     */
    public function registerToolsets(array $declarations, string $pluginKey, ?string $pluginName = null): array
    {
        $root    = CoreToolsets::pluginToolsetIdForClass($pluginKey);
        $refused = [];
        foreach ($declarations as $declaration) {
            if (!is_array($declaration)) {
                $refused[] = 'a toolset declaration is not an array';
                continue;
            }
            $relative = $declaration['id'] ?? '';
            $id       = is_string($relative) ? ($relative === '' ? $root : $root . '.' . $relative) : '';
            $title    = $declaration['title'] ?? null;
            $summary  = $declaration['description'] ?? null;
            if (!is_string($relative) || !ToolSurface::isToolsetId($id)) {
                $refused[] = 'toolset id ' . json_encode($relative) . ' is malformed';
            } elseif (isset($this->toolsets[$id]) && $this->toolsets[$id]['plugin'] !== $pluginKey) {
                // Two namespaces can end in the same name; the area stays with the plugin that has it.
                $refused[] = "toolset '{$id}' belongs to another plugin";
            } elseif (!is_string($title) || trim($title) === '' || mb_strlen($title) > 40) {
                $refused[] = "toolset '{$id}' needs a title of at most 40 characters";
            } elseif (!is_string($summary) || trim($summary) === '' || mb_strlen($summary) > 160) {
                $refused[] = "toolset '{$id}' needs a one-sentence description of at most 160 characters";
            } else {
                $entitlement = $declaration['requiresEntitlement'] ?? null;
                $titleAr     = $declaration['titleAr'] ?? null;
                $this->toolsets[$id] = [
                    'id'                  => $id,
                    'title'               => $title,
                    'titleAr'             => is_string($titleAr) && $titleAr !== '' ? $titleAr : $title,
                    'description'         => $summary,
                    // A root toolset always gets a split; a sub-toolset only when asked.
                    'split'               => $id === $root || ($declaration['split'] ?? false) === true,
                    'requiresEntitlement' => is_string($entitlement) && $entitlement !== '' ? $entitlement : null,
                    'plugin'              => $pluginKey,
                    // The list a split of this toolset serves when its URL names no mode.
                    // `guided: true` is the short way to ask for it.
                    'listMode'            => ($declaration['listMode'] ?? null) === ToolSurfaceRequest::MODE_GUIDED || ($declaration['guided'] ?? false) === true
                        ? ToolSurfaceRequest::MODE_GUIDED
                        : null,
                    // Writes from AI apps become proposals a person accepts.
                    'writesNeedApproval'  => ($declaration['writesNeedApproval'] ?? false) === true,
                    // How many operations its split lists; the rest are found with search.
                    'toolListLimit'       => self::toolListLimit($declaration['toolListLimit'] ?? null),
                    // What people say when they need it; search matches them (SDK 1.281).
                    'everydayWords'       => self::everydayWords($declaration['everydayWords'] ?? [], $id, $refused),
                ];
                if ($pluginName !== null && $this->toolsets[$id]['writesNeedApproval']) {
                    $this->recordsNeedApproval[$pluginName] = true;
                }
            }
        }

        return $refused;
    }

    /**
     * What a plugin tells AI apps about doing its jobs (SDK 1.302, WHIT-2353).
     * The host prefixes the ids, so a plugin speaks only about its own toolsets.
     * Returns the reasons any part was refused, for the caller to log.
     *
     * @param array<mixed> $declarations
     * @param \Closure(string, \Whity\Sdk\Mcp\McpToolContext): mixed $choose
     * @return list<string>
     */
    public function registerGuidance(array $declarations, string $pluginKey, \Closure $choose): array
    {
        $root    = CoreToolsets::pluginToolsetIdForClass($pluginKey);
        $refused = [];
        foreach ($declarations as $declaration) {
            $relative = is_array($declaration) ? ($declaration['id'] ?? '') : null;
            $id       = is_string($relative) ? ($relative === '' ? $root : $root . '.' . $relative) : '';
            if (!is_array($declaration) || !is_string($relative) || !ToolSurface::isToolsetId($id)) {
                $refused[] = 'guidance needs an array with the id of one of your toolsets';
            } elseif (isset($this->guidance[$id]) || (isset($this->toolsets[$id]) && $this->toolsets[$id]['plugin'] !== $pluginKey)) {
                $refused[] = "guidance for '{$id}' is already there or belongs to another plugin";
            } else {
                $this->guidance[$id] = [
                    'relative' => $relative,
                    'plugin'   => $pluginKey,
                    'texts'    => Discovery\ProductGuidance::parse($declaration, $id, $refused),
                    'choose'   => $choose,
                ];
            }
        }

        return $refused;
    }

    /**
     * What plugins say about their jobs, by toolset id.
     *
     * @return array<string, array{relative: string, plugin: string, texts: array{jobs: array<string, array{when: array{en: string, ar: string}, tools: list<string>, how: ?array{en: string, ar: string}}>, avoid: array<string, array{en: string, ar: string}>, next: array<string, array{text: array{en: string, ar: string}, tool: ?string}>}, choose: \Closure(string, \Whity\Sdk\Mcp\McpToolContext): mixed}>
     */
    public function guidance(): array
    {
        return $this->guidance;
    }

    /** The smallest and largest list a plugin may ask its split to serve. */
    public const MIN_TOOL_LIST_LIMIT = 10;
    public const MAX_TOOL_LIST_LIMIT = 500;

    /** The most sayings a toolset may bring in one language, and the longest one. */
    public const MAX_EVERYDAY_WORDS      = 40;
    public const MAX_EVERYDAY_WORD_CHARS = 60;

    /**
     * A declaration's `everydayWords`, both languages in one list. A saying
     * that can't be used is left out with a reason; the toolset stays.
     *
     * @param list<string> $refused
     * @return list<string>
     */
    private static function everydayWords(mixed $declared, string $id, array &$refused): array
    {
        if (!is_array($declared) || array_diff_key($declared, ['en' => true, 'ar' => true]) !== []) {
            $refused[] = "toolset '{$id}': everydayWords needs a list of sayings under 'en' and one under 'ar'";
            return [];
        }
        $sayings = [];
        foreach ($declared as $language => $list) {
            if (!is_array($list) || count($list) > self::MAX_EVERYDAY_WORDS) {
                $refused[] = "toolset '{$id}': everydayWords.{$language} needs a list of at most " . self::MAX_EVERYDAY_WORDS . ' sayings';
                continue;
            }
            foreach ($list as $saying) {
                if (!is_string($saying) || mb_strlen($saying) > self::MAX_EVERYDAY_WORD_CHARS || DiscoveryTools::terms($saying) === []) {
                    $refused[] = "toolset '{$id}': a saying in everydayWords.{$language} is empty, too common or over " . self::MAX_EVERYDAY_WORD_CHARS . ' characters';
                    continue;
                }
                $sayings[] = $saying;
            }
        }
        return $sayings;
    }

    /** A declared `toolListLimit`, clamped to the allowed range; null when none was declared. */
    private static function toolListLimit(mixed $declared): ?int
    {
        if (!is_int($declared)) {
            return null;
        }
        return max(self::MIN_TOOL_LIST_LIMIT, min(self::MAX_TOOL_LIST_LIMIT, $declared));
    }

    /**
     * Every declared plugin toolset, by id.
     *
     * @return array<string, array{id: string, title: string, titleAr: string, description: string, split: bool, requiresEntitlement: ?string, plugin: string, listMode: ?string, writesNeedApproval: bool, toolListLimit: ?int, everydayWords: list<string>}>
     */
    public function toolsets(): array
    {
        return $this->toolsets;
    }

    /**
     * Load-time notes for plugin authors that refused nothing (deprecated
     * names, demotions). Taken once: the caller logs them.
     *
     * @return list<string>
     */
    public function drainWarnings(): array
    {
        $warnings       = $this->warnings;
        $this->warnings = [];
        return $warnings;
    }

    /**
     * The toolset a descriptor asks for, under the plugin's root, or null when
     * it names one outside it. Relative (`palettes`) or absolute
     * (`theme-creator.palettes`).
     */
    private static function toolset(mixed $requested, string $root): ?string
    {
        if ($requested === null || $requested === '') {
            return $root;
        }
        if (!is_string($requested)) {
            return null;
        }
        if (ToolSurface::isWithin($requested, $root)) {
            return ToolSurface::isToolsetId($requested) ? $requested : null;
        }
        if (str_contains($requested, '.')) {
            return null;
        }
        $id = $root . '.' . $requested;
        return ToolSurface::isToolsetId($id) ? $id : null;
    }

    /**
     * A descriptor's undo (WHIT-752, design §5.11): null when there is none,
     * false when it is malformed.
     *
     * @return array{windowSeconds: int, operation: ?string, handler: ?callable, arguments: array<string, mixed>, read: ?array<string, mixed>}|null|false
     */
    private static function undo(mixed $raw): array|null|false
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw) || !is_int($raw['windowSeconds'] ?? null) || $raw['windowSeconds'] <= 0) {
            return false;
        }
        $operation = $raw['operation'] ?? null;
        $handler   = $raw['handler'] ?? null;
        if (!(is_string($operation) && $operation !== '') && !is_callable($handler)) {
            return false;
        }
        // WHIT-812: how the inverse's arguments are built, and the optional
        // read that guards it; see UndoSpec.
        $arguments = $raw['arguments'] ?? [];
        $read      = $raw['read'] ?? null;
        if (!is_array($arguments) || ($read !== null && (!is_array($read) || !is_string($read['operation'] ?? null)))) {
            return false;
        }
        return [
            'windowSeconds' => $raw['windowSeconds'],
            'operation'     => is_string($operation) && $operation !== '' ? $operation : null,
            'handler'       => is_callable($handler) ? $handler : null,
            'arguments'     => $arguments,
            'read'          => $read,
        ];
    }

    /** Record that a plugin's own routes must not be derived into tools. */
    public function suppressDerivationFor(string $pluginKey): void
    {
        $this->suppressedPlugins[$pluginKey] = true;
    }

    /**
     * Empty the registry so it can be rebuilt from the current plugin set.
     *
     * The counterpart of `PromptRegistry::reset()`, and needed for the same
     * reason (#952): the registry is memoized off the plugin registry, so a
     * plugin that is disabled or uninstalled at runtime must lose its tools.
     * Without this, a plugin turned OFF would keep its tools listed and
     * CALLABLE — worse than the prompts case it mirrors, because the
     * consequence is an action rather than a listing.
     *
     * Suppressions are cleared too: a suppression belonging to a plugin that
     * is no longer active must not go on hiding derived tools.
     */
    public function reset(): void
    {
        $this->tools = [];
        $this->toolsets = [];
        $this->guidance = [];
        $this->warnings = [];
        $this->suppressedPlugins = [];
    }

    /** @return list<string> */
    public function suppressedPlugins(): array
    {
        return array_keys($this->suppressedPlugins);
    }

    /**
     * Drop any authored tool whose name a derived tool already claims.
     *
     * Called once the route table is complete, because derivation happens after
     * plugin load — at registration time there is nothing yet to collide with.
     *
     * @param list<string> $derivedNames
     * @return list<string> the names dropped, for the caller to log
     */
    public function dropCollisionsWith(array $derivedNames): array
    {
        $dropped = [];
        foreach ($derivedNames as $name) {
            if (isset($this->tools[$name])) {
                $dropped[] = $name;
                unset($this->tools[$name]);
            }
        }

        return $dropped;
    }

    /**
     * The tool objects for tools/list — schema and copy only, never the
     * handler. A callable is not JSON-encodable and has no business crossing
     * the wire even if it were.
     *
     * @return list<array<string, mixed>>
     */
    public function toolObjects(): array
    {
        $out = [];
        foreach ($this->tools as $tool) {
            $object = [
                'name'        => $tool['name'],
                'description' => $tool['description'],
                'inputSchema' => $tool['inputSchema'],
            ];
            if ($tool['annotations'] !== null) {
                $object['annotations'] = $tool['annotations'];
            }
            // WHIT-747, WHIT-752: the toolset, visibility and agent policy the
            // descriptor declared, as the registry accepted them.
            $object['_meta'] = ToolSurface::meta($tool['toolset'], $tool['visibility'], $tool['agentPolicy'], $tool['undo']['windowSeconds'] ?? null, $tool['readsOnly']);
            $out[] = $object;
        }

        return $out;
    }

    /**
     * name => access requirements, in the same shape
     * {@see ToolDeriver::buildAccessMap()} returns, so the list and call
     * handlers filter both kinds through one code path.
     *
     * @return array<string, array{requiredRole: ?string, requiredPermission: ?string}>
     */
    public function accessMap(): array
    {
        $out = [];
        foreach ($this->tools as $name => $tool) {
            $out[$name] = [
                'requiredRole'       => $tool['requiredRole'],
                'requiredPermission' => $tool['requiredPermission'],
            ];
        }

        return $out;
    }

    /** The toolset an authored tool belongs to (its plugin's), or null for an unknown name. */
    public function toolsetOf(string $name): ?string
    {
        // The toolset the descriptor declared, as accepted at registration (SDK 1.52).
        return isset($this->tools[$name]) ? $this->tools[$name]['toolset'] : null;
    }

    /**
     * Whether a toolset is served as a directory connector: it, or a toolset
     * it sits under, declared `guided` (WHIT-1670).
     */
    public function isGuided(?string $toolset): bool
    {
        if ($toolset === null) {
            return false;
        }
        foreach ($this->toolsets as $id => $declared) {
            if ($declared['listMode'] === ToolSurfaceRequest::MODE_GUIDED && ToolSurface::isWithin($toolset, $id)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether writes in a toolset wait for a person (WHIT-1670): it, or a
     * toolset it sits under, declared `writesNeedApproval`.
     */
    public function writesNeedApproval(string $toolset): bool
    {
        foreach ($this->toolsets as $id => $declared) {
            if ($declared['writesNeedApproval'] && ToolSurface::isWithin($toolset, $id)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether changes to this plugin's records wait too when they come through
     * core's own record tools, which sit in no toolset of the plugin. One area
     * that waits is enough: core can't tell which area a record belongs to.
     */
    public function recordsNeedApproval(string $pluginName): bool
    {
        return isset($this->recordsNeedApproval[$pluginName]);
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /**
     * @return array{
     *     name: string,
     *     description: string,
     *     inputSchema: array<string, mixed>,
     *     annotations: ?array<string, bool|string>,
     *     handler: callable,
     *     requiredRole: ?string,
     *     requiredPermission: ?string,
     *     plugin: string,
     *     annotations: ?array<string, bool|string>,
     *     toolset: string,
     *     visibility: string,
     *     agentPolicy: string,
     *     readsOnly: bool,
     *     undo: array{windowSeconds: int, operation: ?string, handler: ?callable, arguments: array<string, mixed>, read: ?array<string, mixed>}|null,
     *     preview: ?callable,
     *     version: ?callable,
     *     titles: array{en?: string, ar?: string},
     *     answersInFull: bool,
     *     answersPrivately: bool
     * }|null
     */
    public function get(string $name): ?array
    {
        return $this->tools[$name] ?? null;
    }
}
