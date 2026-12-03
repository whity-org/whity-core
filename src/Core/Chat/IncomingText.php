<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

/**
 * The words of what another program posts to an incoming webhook (design
 * section 47 §6, WHIT-1501).
 *
 * It takes the body those programs already send to Slack: `{"text": "..."}`,
 * and from the richer ones the words of `attachments` and `blocks`. Slack's own
 * marks are turned into plain text: `<https://…|the order>` becomes
 * "the order (https://…)", and calls to people (`<!channel>`, `<@U123>`) become
 * words that notify nobody. Nothing else in the body is used.
 */
final class IncomingText
{
    /** Parts read from one message; the rest is left out. */
    private const MAX_PARTS = 50;

    /** @param array<array-key, mixed> $body */
    public static function from(array $body): string
    {
        $parts = [self::words($body['text'] ?? null)];
        foreach (self::items($body['attachments'] ?? null) as $a) {
            $title = self::words($a['title'] ?? null);
            $link = self::words($a['title_link'] ?? null);
            $shown = [
                self::words($a['pretext'] ?? null),
                $title !== '' && $link !== '' ? "{$title} ({$link})" : $title,
                self::words($a['text'] ?? null),
            ];
            foreach (self::items($a['fields'] ?? null) as $f) {
                $shown[] = trim(self::words($f['title'] ?? null) . ': ' . self::words($f['value'] ?? null), ' :');
            }
            $shown = array_filter($shown, static fn (string $s): bool => $s !== '');
            $parts[] = $shown !== [] ? implode("\n", $shown) : self::words($a['fallback'] ?? null);
            $parts[] = self::blocks($a['blocks'] ?? null);
        }
        // With blocks, `text` is what Slack puts in a notification: the same words, shorter.
        $blocks = self::blocks($body['blocks'] ?? null);
        if ($blocks !== '') {
            $parts[0] = $blocks;
        }

        return trim(implode("\n", array_filter($parts, static fn (string $p): bool => $p !== '')));
    }

    private static function blocks(mixed $blocks): string
    {
        $lines = [];
        foreach (self::items($blocks) as $b) {
            $lines[] = self::words(is_array($b['text'] ?? null) ? ($b['text']['text'] ?? null) : null);
            foreach ([...self::items($b['fields'] ?? null), ...self::items($b['elements'] ?? null)] as $f) {
                $lines[] = self::words(is_string($f['text'] ?? null) ? $f['text'] : null);
            }
        }

        return implode("\n", array_filter($lines, static fn (string $l): bool => $l !== ''));
    }

    private static function words(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (!is_string($value)) {
            return '';
        }
        $value = str_replace("\0", '', mb_scrub($value, 'UTF-8'));
        $value = (string) preg_replace_callback(
            '/<([^<>|\s][^<>|]*)(?:\|([^<>]*))?>/u',
            static function (array $m): string {
                $target = $m[1];
                $label = trim($m[2] ?? '');
                if ($target[0] === '!') {
                    return '@' . ($label !== '' ? ltrim($label, '@') : explode('^', substr($target, 1))[0]);
                }
                if ($target[0] === '@' || $target[0] === '#') {
                    return $target[0] . ($label !== '' ? ltrim($label, '@#') : substr($target, 1));
                }
                if (preg_match('/^(https?:\/\/|mailto:|tel:)/i', $target) !== 1) {
                    // Not one of Slack's marks: leave what was written.
                    return $m[0];
                }
                $address = (string) preg_replace('/^(mailto|tel):/i', '', $target);

                return $label === '' || $label === $address ? $address : "{$label} ({$address})";
            },
            $value
        );

        return trim(str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], $value));
    }

    /** @return list<array<array-key, mixed>> */
    private static function items(mixed $list): array
    {
        return is_array($list) ? array_slice(array_values(array_filter($list, 'is_array')), 0, self::MAX_PARTS) : [];
    }
}
