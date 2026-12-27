<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Discovery;

/**
 * Which plugin areas a person's own sentence is about (WHIT-2034, SDK 1.281).
 *
 * People say what they want ("I want more customers"), not what an operation
 * is called. A plugin declares such sayings for a toolset, in English and
 * Arabic (`everydayWords` in getMcpToolsets()), and its titles count as sayings
 * too. A saying matches when all of its words are in the query, in any order.
 *
 * It only ever adds an area to an answer. The caller passes the areas the
 * person can already use, so a match never reveals a plugin that is off,
 * unpaid or not theirs, and it never changes how operations are ranked.
 */
final class EverydayWords
{
    /** The most areas one answer names. */
    public const MAX_AREAS = 3;

    /**
     * The ids of the toolsets the query is about, best first: the one whose
     * matching saying has the most words, then by id.
     *
     * @param array<string, array{title: string, titleAr: string, everydayWords: list<string>}> $toolsets
     * @param list<string> $terms the query's words, from {@see DiscoveryTools::terms()}
     * @return list<string>
     */
    public static function areasFor(array $toolsets, array $terms): array
    {
        $said  = array_fill_keys(array_map(self::bare(...), $terms), true);
        $found = [];
        foreach ($toolsets as $id => $toolset) {
            $best = 0;
            foreach ([$toolset['title'], $toolset['titleAr'], ...$toolset['everydayWords']] as $saying) {
                $words = array_unique(array_map(self::bare(...), DiscoveryTools::terms($saying)));
                if ($words !== [] && array_diff_key(array_flip($words), $said) === []) {
                    $best = max($best, count($words));
                }
            }
            if ($best > 0) {
                $found[$id] = $best;
            }
        }
        $ids = array_map(strval(...), array_keys($found));
        usort($ids, static fn (string $a, string $b): int => [-$found[$a], $a] <=> [-$found[$b], $b]);

        return array_slice($ids, 0, self::MAX_AREAS);
    }

    /**
     * An Arabic word without the article and the small words written onto it:
     * الزبائن, للزبائن and والزبائن are all زبائن. Other words stay as they are.
     */
    private static function bare(string $word): string
    {
        return (string) preg_replace('/^[وف]?(?:[بك]?ال|لل)(?=\p{Arabic}{3})/u', '', $word);
    }
}
