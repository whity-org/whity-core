<?php

declare(strict_types=1);

namespace Whity\Core\Document\Opinion;

/**
 * An opinion as its parts, and how each stands (WHIT-1864).
 *
 * On the easy review pages a reviewer writes section by section, and each part
 * is kept, edited or removed by itself. The ordinary page has one text for the
 * whole opinion and one decision about it. Both read and decide the same rows:
 *
 *  - an `original` row is one part: the section's key, {@see WHOLE} for what was
 *    said about the application as a whole, or null for an opinion written as one
 *    text.
 *  - a decision with a part is about that part. One without is about the whole
 *    opinion: kept and removed count for every part, and an edit replaces them
 *    all with its one text, which the first part then carries.
 *
 * The newest row that is about a part says how it stands. Pure.
 *
 * @phpstan-type Note array{kind: string, body: ?string, by: ?int, at: string, part?: ?string, title?: array<string, string>|null}
 * @phpstan-type Part array{part: ?string, title: array<string, string>|null, original: string, decision: ?string, text: ?string}
 */
final class OpinionParts
{
    /** The part about the application as a whole. */
    public const WHOLE = '';

    /**
     * @param list<Note> $history Oldest first.
     * @return list<Part> In the order they were written. `text` is what counts now, null once removed.
     */
    public static function of(array $history): array
    {
        $parts = [];
        foreach ($history as $note) {
            if ($note['kind'] === RouteOpinionRepository::NOTE_ORIGINAL) {
                $text = (string) $note['body'];
                $parts[] = ['part' => $note['part'] ?? null, 'title' => $note['title'] ?? null, 'original' => $text, 'decision' => null, 'text' => $text];
                continue;
            }
            foreach ($parts as $i => $part) {
                $about = $note['part'] ?? null;
                if ($about !== null && $about !== $part['part']) {
                    continue;
                }
                $kind = $note['kind'];
                if ($about === null && $i > 0 && $kind === RouteOpinionRepository::NOTE_EDITED) {
                    $kind = RouteOpinionRepository::NOTE_REMOVED;
                }
                $parts[$i]['decision'] = $kind;
                $parts[$i]['text'] = match ($kind) {
                    RouteOpinionRepository::NOTE_REMOVED => null,
                    RouteOpinionRepository::NOTE_EDITED => (string) $note['body'],
                    default => $part['original'],
                };
            }
        }

        return $parts;
    }

    /**
     * The whole opinion as one note, for the page that shows it so. Undecided
     * while any part is.
     *
     * @param list<Part> $parts
     * @return array{decision: ?string, text: ?string, original: ?string}
     */
    public static function whole(array $parts): array
    {
        $decisions = array_values(array_unique(array_map(static fn (array $part): string => $part['decision'] ?? '', $parts)));
        $decision = match (true) {
            $parts === [], in_array('', $decisions, true) => null,
            count($decisions) === 1 => $decisions[0],
            default => RouteOpinionRepository::NOTE_EDITED,
        };
        $counting = array_values(array_filter($parts, static fn (array $part): bool => $part['text'] !== null));

        return [
            'decision' => $decision,
            'text' => $counting === [] ? null : self::joined($counting, 'text'),
            'original' => $parts === [] ? null : self::joined($parts, 'original'),
        ];
    }

    /**
     * @param list<Part> $parts
     * @param 'original'|'text' $which
     */
    public static function joined(array $parts, string $which): string
    {
        return implode("\n\n", array_map(static function (array $part) use ($which): string {
            $text = (string) $part[$which];
            $title = self::titleFor($part['title'], $text);

            return $title === null ? $text : "{$title}\n{$text}";
        }, $parts));
    }

    /**
     * The section's title in the language the words under it are written in.
     *
     * @param array<string, string>|null $title
     */
    private static function titleFor(?array $title, string $text): ?string
    {
        $title = array_filter(array_map(trim(...), $title ?? []), static fn (string $word): bool => $word !== '');
        if ($title === []) {
            return null;
        }

        return $title[preg_match('/\p{Arabic}/u', $text) === 1 ? 'ar' : 'en'] ?? array_values($title)[0];
    }
}
