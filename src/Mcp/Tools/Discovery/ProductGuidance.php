<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Discovery;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\ToolSurface;
use Whity\Sdk\Contribute\PluginMcpGuidanceInterface as Guidance;
use Whity\Sdk\Mcp\McpToolContext;

/**
 * What products tell an AI app about doing their jobs (WHIT-2353, SDK 1.302).
 *
 * The texts are checked once, when the plugin loads ({@see self::parse()}). For
 * a caller the plugin only picks ids and gives whole numbers, so nothing a
 * person typed can reach an assistant as an instruction. A line that names a
 * tool this caller can't reach is left out.
 *
 * Guidance never decides anything: every call is checked as before.
 *
 * Worker-safe: nothing about a caller is kept.
 *
 * @phpstan-type Texts array{en: string, ar: string}
 * @phpstan-type Parsed array{
 *     jobs: array<string, array{when: Texts, tools: list<string>, how: ?Texts}>,
 *     avoid: array<string, Texts>,
 *     next: array<string, array{text: Texts, tool: ?string}>
 * }
 * @phpstan-type Declared array{relative: string, plugin: string, texts: Parsed, choose: \Closure(string, McpToolContext): mixed}
 * @phpstan-type Job array{when: string, steps: list<string>, how?: string}
 * @phpstan-type Said array{area: string, now?: array{text: string, tool?: string}, firstSteps?: list<Job>, avoid?: list<string>}
 */
final class ProductGuidance
{
    /** Everything products say to one caller, in words. */
    public const MAX_WORDS = 200;

    /** What an app reads on connecting, Whity's own sentences included, in words. */
    public const MAX_CONNECTION_WORDS = 120;

    /**
     * @param \Closure(): array<string, Declared> $declared by toolset id
     * @param \Closure(McpPrincipal): McpToolContext $caller
     * @param (\Closure(callable): mixed)|null $readOnly runs the plugin's choice so that it can't write
     */
    public function __construct(
        private readonly \Closure $declared,
        private readonly \Closure $caller,
        private readonly ?\Closure $readOnly = null,
    ) {
    }

    /**
     * What to say to this caller, at most {@see self::MAX_WORDS} words in all.
     * Where several products speak, each one's first job comes before any second.
     *
     * @param list<array<string, mixed>> $tools the tools this caller can reach here
     * @return list<Said>
     */
    public function for(McpPrincipal $principal, array $tools, string $language): array
    {
        $lang  = $language === 'ar' ? 'ar' : 'en';
        $names = array_fill_keys(array_map(static fn (array $tool): string => (string) ($tool['name'] ?? ''), $tools), true);
        $areas = [];
        foreach ($tools as $tool) {
            $areas[(string) ($tool['_meta'][ToolSurface::META_TOOLSET] ?? '')] = true;
        }

        /** @var list<array{int, string, int, array{now?: array{text: string, tool?: string}, job?: Job, avoid?: string}}> $lines */
        $lines = [];
        foreach (($this->declared)() as $area => $declared) {
            $reached = array_filter(array_keys($areas), static fn (string $toolset): bool => ToolSurface::isWithin($toolset, $area));
            if ($reached === []) {
                continue;
            }
            $choice = $this->choice($declared, $principal);
            $next   = self::next($declared['texts'], $choice['next'] ?? null, $lang, $names);
            if ($next !== null) {
                $lines[] = [0, $area, self::words($next['text']) + (isset($next['tool']) ? 1 : 0), ['now' => $next]];
            }
            foreach (self::picked($declared['texts']['jobs'], $choice['jobs'] ?? null, Guidance::MAX_JOBS) as $i => $job) {
                $how = $job['how'][$lang] ?? null;
                if (array_diff($job['tools'], array_keys($names)) !== [] || !self::namesOnly($job['when'][$lang] . ' ' . $how, $names)) {
                    continue;
                }
                $said    = ['when' => $job['when'][$lang], 'steps' => $job['tools']] + ($how !== null ? ['how' => $how] : []);
                $lines[] = [1 + $i, $area, self::words($said['when'] . ' ' . $how) + count($said['steps']), ['job' => $said]];
            }
            foreach (self::picked($declared['texts']['avoid'], $choice['avoid'] ?? null, Guidance::MAX_AVOID) as $i => $avoid) {
                if (self::namesOnly($avoid[$lang], $names)) {
                    $lines[] = [1 + Guidance::MAX_JOBS + $i, $area, self::words($avoid[$lang]), ['avoid' => $avoid[$lang]]];
                }
            }
        }
        usort($lines, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $said  = [];
        $words = 0;
        foreach ($lines as [, $area, $cost, $line]) {
            if ($words + $cost > self::MAX_WORDS) {
                continue;
            }
            $words += $cost;
            $said[$area] ??= ['area' => $area];
            if (isset($line['now'])) {
                $said[$area]['now'] = $line['now'];
            } elseif (isset($line['job'])) {
                $said[$area]['firstSteps'][] = $line['job'];
            } elseif (isset($line['avoid'])) {
                $said[$area]['avoid'][] = $line['avoid'];
            }
        }

        return array_values($said);
    }

    /**
     * The jobs in a few sentences, for an app that reads only what it is told on
     * connecting: at most $room words.
     *
     * @param list<Said> $said
     */
    public static function sentences(array $said, int $room): string
    {
        $text = '';
        foreach ($said as $area) {
            foreach ($area['firstSteps'] ?? [] as $job) {
                $short = " When the person wants {$job['when']}: " . implode(', then ', $job['steps']) . '.';
                $full  = isset($job['how']) ? $short . ' ' . $job['how'] : $short;
                foreach ([$full, $short] as $sentence) {
                    if (self::words($text . $sentence) <= $room) {
                        $text .= $sentence;
                        break;
                    }
                }
            }
        }

        return $text;
    }

    public static function words(string $text): int
    {
        return count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * One declaration, checked. What can't be used is left out with a reason.
     *
     * @param array<array-key, mixed> $declaration
     * @param list<string>            $refused
     * @return Parsed
     */
    public static function parse(array $declaration, string $area, array &$refused): array
    {
        $parsed = ['jobs' => [], 'avoid' => [], 'next' => []];
        foreach (['jobs', 'avoid', 'next'] as $part) {
            $entries = $declaration[$part] ?? [];
            if (!is_array($entries)) {
                $refused[] = "guidance for '{$area}': {$part} is not a list by id";
                continue;
            }
            foreach ($entries as $id => $entry) {
                $where = "guidance for '{$area}', {$part} '{$id}'";
                if (!is_string($id) || !is_array($entry)) {
                    $refused[] = "{$where}: needs an id of its own and an array";
                    continue;
                }
                if ($part === 'avoid') {
                    $text = self::texts($entry, Guidance::MAX_AVOID_WORDS);
                    if ($text === null) {
                        $refused[] = "{$where}: needs one plain line in en and ar of at most " . Guidance::MAX_AVOID_WORDS . ' words';
                    } else {
                        $parsed['avoid'][$id] = $text;
                    }
                } elseif ($part === 'next') {
                    $text = self::texts($entry, Guidance::MAX_NEXT_WORDS);
                    $tool = $entry['tool'] ?? null;
                    if ($text === null || ($tool !== null && !self::isToolName($tool))) {
                        $refused[] = "{$where}: needs one plain line in en and ar of at most " . Guidance::MAX_NEXT_WORDS . ' words, and a tool name if it names one';
                    } else {
                        $parsed['next'][$id] = ['text' => $text, 'tool' => $tool];
                    }
                } else {
                    $when  = self::texts($entry['when'] ?? null, Guidance::MAX_JOB_WORDS);
                    $how   = isset($entry['how']) ? self::texts($entry['how'], Guidance::MAX_JOB_WORDS) : null;
                    $tools = $entry['tools'] ?? null;
                    $long  = $when !== null && $how !== null
                        && max(self::words($when['en'] . ' ' . $how['en']), self::words($when['ar'] . ' ' . $how['ar'])) > Guidance::MAX_JOB_WORDS;
                    if ($when === null || (isset($entry['how']) && $how === null) || $long) {
                        $refused[] = "{$where}: needs a plain 'when', and 'how' if given, in en and ar, together at most " . Guidance::MAX_JOB_WORDS . ' words';
                    } elseif (!is_array($tools) || $tools === [] || count($tools) > Guidance::MAX_JOB_TOOLS || array_filter($tools, self::isToolName(...)) !== $tools) {
                        $refused[] = "{$where}: needs 1 to " . Guidance::MAX_JOB_TOOLS . ' tool names, in order';
                    } else {
                        $parsed['jobs'][$id] = ['when' => $when, 'tools' => array_values($tools), 'how' => $how];
                    }
                }
            }
        }

        return $parsed;
    }

    /**
     * What the plugin picked for this caller; nothing when it fails.
     *
     * @param Declared $declared
     * @return array<array-key, mixed>
     */
    private function choice(array $declared, McpPrincipal $principal): array
    {
        try {
            $choose = fn (): mixed => ($declared['choose'])($declared['relative'], ($this->caller)($principal));
            $choice = $this->readOnly !== null ? ($this->readOnly)($choose) : $choose();

            return is_array($choice) ? $choice : [];
        } catch (\Throwable $e) {
            // Help that can't be given must never cost the caller the session.
            ScrubbedErrorLog::failure("[Plugin:{$declared['plugin']}] chooseMcpGuidance() failed", $e);

            return [];
        }
    }

    /**
     * @template T
     * @param array<string, T> $entries
     * @return list<T>
     */
    private static function picked(array $entries, mixed $ids, int $most): array
    {
        $picked = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_string($id) && isset($entries[$id])) {
                $picked[$id] = $entries[$id];
            }
        }

        return array_slice(array_values($picked), 0, $most);
    }

    /**
     * @param Parsed              $texts
     * @param 'en'|'ar'           $lang
     * @param array<string, true> $names
     * @return array{text: string, tool?: string}|null
     */
    private static function next(array $texts, mixed $chosen, string $lang, array $names): ?array
    {
        $id    = is_array($chosen) ? ($chosen['id'] ?? null) : null;
        $entry = is_string($id) ? ($texts['next'][$id] ?? null) : null;
        if ($entry === null || !self::namesOnly($entry['text'][$lang], $names) || ($entry['tool'] !== null && !isset($names[$entry['tool']]))) {
            return null;
        }
        $numbers = is_array($chosen['numbers'] ?? null) ? $chosen['numbers'] : [];
        $missing = false;
        $text    = (string) preg_replace_callback('/\{([a-z][a-zA-Z0-9]*)\}/', static function (array $m) use ($numbers, &$missing): string {
            $number = $numbers[$m[1]] ?? null;
            // Only a whole number: a string could be something a person typed.
            if (!is_int($number)) {
                $missing = true;
                return '';
            }
            return (string) $number;
        }, $entry['text'][$lang]);

        return $missing ? null : ['text' => $text] + ($entry['tool'] !== null ? ['tool' => $entry['tool']] : []);
    }

    /**
     * Whether every tool a text names is one of $names. A word with an
     * underscore is a tool's name; plain words never have one.
     *
     * @param array<string, true> $names
     */
    private static function namesOnly(string $text, array $names): bool
    {
        preg_match_all('/[A-Za-z0-9]+(?:_[A-Za-z0-9]+)+/', $text, $found);

        return array_diff($found[0], array_keys($names)) === [];
    }

    private static function isToolName(mixed $name): bool
    {
        return is_string($name) && preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $name) === 1;
    }

    /** @return Texts|null */
    private static function texts(mixed $texts, int $words): ?array
    {
        if (!is_array($texts)) {
            return null;
        }
        $checked = [];
        foreach (['en', 'ar'] as $lang) {
            $text = is_string($texts[$lang] ?? null) ? trim($texts[$lang]) : '';
            // One line, and no word-limit trick with very long "words".
            if ($text === '' || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $text) !== 0 || self::words($text) > $words || mb_strlen($text) > $words * 14) {
                return null;
            }
            $checked[$lang] = $text;
        }

        return ['en' => $checked['en'], 'ar' => $checked['ar']];
    }
}
