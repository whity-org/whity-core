<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

/**
 * The web addresses in what an approved call answered (WHIT-1892), for the
 * person to see in Approvals. Whether one may be pressed is the screen's to
 * say: only it knows the address the person has open.
 */
final class AnswerLinks
{
    private const MOST = 10;

    /** @return list<string> */
    public static function of(mixed $result): array
    {
        $text = is_array($result) ? ($result['content'][0]['text'] ?? null) : null;
        if (!is_string($text)) {
            return [];
        }
        $found = [];
        self::collect(json_decode($text, true) ?? $text, '', $found);

        return array_slice(array_keys($found), 0, self::MOST);
    }

    /** @param array<string, true> $found */
    private static function collect(mixed $value, string $name, array &$found): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $inner) {
                self::collect($inner, is_string($key) ? $key : $name, $found);
            }
        } elseif (is_string($value)) {
            // An address inside the workspace has no scheme to know it by, only its name.
            if (str_starts_with($value, '/') && preg_match('/(url|link|href)$/i', $name) === 1 && preg_match('/\s/', $value) !== 1) {
                $found[$value] = true;
                return;
            }
            preg_match_all('#https?://[^\s<>"\']+#i', $value, $matches);
            foreach ($matches[0] as $address) {
                $found[rtrim($address, '.,;:!?)]}،؛؟')] = true;
            }
        }
    }
}
