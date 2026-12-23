<?php

declare(strict_types=1);

namespace Whity\Core\Splash;

/**
 * What an author may write in a splash (WHIT-1802, design section 52 §4): plain
 * fields, never HTML. A draft may be unfinished; {@see self::missing()} says
 * what publishing still needs.
 */
final class SplashFields
{
    public const LANGUAGES = ['en', 'ar'];
    /** @var array<string, int> each text and its most characters */
    public const TEXTS = ['heading' => 60, 'body' => 240, 'button' => 30, 'alt' => 160];
    public const PLACES = ['first' => 1, 'usual' => 2, 'last' => 3];
    /** @var list<string> what a required notice may be about; an offer has no place here */
    public const NOTICES = ['security', 'maintenance', 'terms', 'payment'];
    public const REASON_MAX = 240;

    private const LINK_MAX = 2048;
    /** A page in Whity, or https with a host. Never `//host`, a backslash, credentials or another scheme. */
    private const LINK = '#^(?:https://[^\s/\\\\@?\#]+(?:[/?\#][^\s\\\\]*)?|/(?!/)[^\s\\\\]*)$#i';

    private function __construct()
    {
    }

    /**
     * The values to store. What is not sent keeps `$before`.
     *
     * @param array<array-key, mixed> $body
     * @param array{kind: ?string, notice_for: ?string, reason: string, reach: string, place: int, texts: array<string, array<string, string>>, link: string, starts_on: ?string, ends_on: ?string, role_ids: list<int>} $before
     * @return array{kind: ?string, notice_for: ?string, reason: string, reach: string, place: int, texts: array<string, array<string, string>>, link: string, starts_on: ?string, ends_on: ?string, role_ids: list<int>}
     * @throws SplashRefused
     */
    public static function read(array $body, array $before, bool $operator): array
    {
        $errors = [];
        $out = $before;

        if (array_key_exists('kind', $body)) {
            $kind = $body['kind'];
            if ($kind !== null && (!$operator || !in_array($kind, OperatorKinds::ALL, true))) {
                $errors['kind'] = $operator ? 'Choose one of: ' . implode(', ', OperatorKinds::ALL) . '.' : 'Only the operator\'s splash screens have a kind.';
            } else {
                $out['kind'] = $kind;
            }
        }
        if (array_key_exists('notice_for', $body)) {
            $about = $body['notice_for'];
            if ($about !== null && !in_array($about, self::NOTICES, true)) {
                $errors['notice_for'] = 'Choose one of: ' . implode(', ', self::NOTICES) . '.';
            } else {
                $out['notice_for'] = $about;
            }
        }
        if (array_key_exists('reason', $body)) {
            $out['reason'] = is_string($body['reason']) ? self::clean($body['reason']) : '';
            if (mb_strlen($out['reason']) > self::REASON_MAX) {
                $errors['reason'] = 'Use at most ' . self::REASON_MAX . ' characters.';
            }
        }
        if ($out['kind'] !== OperatorKinds::REQUIRED) {
            $out['notice_for'] = null;
            $out['reason'] = '';
        }
        if (array_key_exists('audience', $body) && $body['audience'] !== 'staff') {
            $errors['audience'] = 'Splash screens are for staff only.';
        }
        if (array_key_exists('reach', $body)) {
            $out['reach'] = is_string($body['reach']) ? $body['reach'] : '';
            // The operator's reach every workspace, and roles belong to one.
            $allowed = $operator ? ['all', 'admins'] : ['all', 'roles'];
            if (!in_array($out['reach'], $allowed, true)) {
                $errors['reach'] = 'Choose one of: ' . implode(', ', $allowed) . '.';
            }
        }
        if (array_key_exists('role_ids', $body)) {
            $ids = $body['role_ids'];
            if (!is_array($ids) || !array_is_list($ids) || count($ids) > 100 || array_filter($ids, static fn (mixed $id): bool => !is_int($id) || $id <= 0) !== []) {
                $errors['role_ids'] = 'Give the ids of the roles, at most 100.';
            } else {
                $out['role_ids'] = array_values(array_unique($ids));
            }
        }
        if ($out['reach'] !== 'roles') {
            $out['role_ids'] = [];
        }
        if (array_key_exists('place', $body)) {
            $place = is_string($body['place']) ? (self::PLACES[$body['place']] ?? null) : null;
            if ($place === null) {
                $errors['place'] = 'Choose first, usual or last.';
            } else {
                $out['place'] = $place;
            }
        }
        if (array_key_exists('link', $body)) {
            $out['link'] = is_string($body['link']) ? trim($body['link']) : '';
            if ($out['link'] !== '' && (strlen($out['link']) > self::LINK_MAX || preg_match(self::LINK, $out['link']) !== 1)) {
                $errors['link'] = 'Use a page in Whity that starts with /, or an address that starts with https://.';
            }
        }
        foreach (['starts_on', 'ends_on'] as $field) {
            if (array_key_exists($field, $body)) {
                $day = $body[$field] === '' ? null : $body[$field];
                if ($day !== null && (!is_string($day) || !self::isDay($day))) {
                    $errors[$field] = 'Use a day such as 2027-01-31.';
                } else {
                    $out[$field] = $day;
                }
            }
        }
        if (!isset($errors['starts_on'], $errors['ends_on']) && $out['starts_on'] !== null && $out['ends_on'] !== null && $out['ends_on'] < $out['starts_on']) {
            $errors['ends_on'] = 'The last day can\'t be before the first.';
        }
        if (array_key_exists('texts', $body)) {
            [$out['texts'], $wrong] = self::texts($body['texts'], $before['texts']);
            $errors += $wrong;
        }
        if ($errors !== []) {
            throw new SplashRefused('Some values need fixing.', 422, $errors);
        }

        return $out;
    }

    /**
     * What publishing still needs: every text in at least one language and in
     * each one that was started, the picture, the button's link and the roles.
     * The operator's also need a kind, and a required notice what it is about
     * and why everybody must see it.
     *
     * @param array{kind: ?string, notice_for: ?string, reason: string, reach: string, texts: array<string, array<string, string>>, link: string, picture: string, role_ids: list<int>, ends_on: ?string} $splash
     * @return array<string, string>
     */
    public static function missing(array $splash, string $today, bool $operator = false): array
    {
        $missing = [];
        if ($operator && $splash['kind'] === null) {
            $missing['kind'] = 'Choose what kind it is.';
        }
        if ($splash['kind'] === OperatorKinds::REQUIRED) {
            if ($splash['notice_for'] === null) {
                $missing['notice_for'] = 'Choose what it is about.';
            }
            if ($splash['reason'] === '') {
                $missing['reason'] = 'Say why everybody must see it.';
            }
        }
        $started = array_keys(array_filter($splash['texts'], static fn (array $texts): bool => implode('', $texts) !== ''));
        foreach ($started === [] ? [self::LANGUAGES[0]] : $started as $language) {
            foreach (array_keys(self::TEXTS) as $text) {
                if (($splash['texts'][$language][$text] ?? '') === '') {
                    $missing["texts.{$language}.{$text}"] = 'Write this before publishing.';
                }
            }
        }
        if ($splash['picture'] === '') {
            $missing['picture'] = 'Add a picture before publishing.';
        }
        if ($splash['link'] === '') {
            $missing['link'] = 'Say what the button opens.';
        }
        if ($splash['reach'] === 'roles' && $splash['role_ids'] === []) {
            $missing['role_ids'] = 'Choose at least one role.';
        }
        if ($splash['ends_on'] !== null && $splash['ends_on'] < $today) {
            $missing['ends_on'] = 'The last day has passed.';
        }

        return $missing;
    }

    /**
     * @param array<string, array<string, string>> $before
     * @return array{0: array<string, array<string, string>>, 1: array<string, string>}
     */
    private static function texts(mixed $value, array $before): array
    {
        if (!is_array($value)) {
            return [$before, ['texts' => 'Give the texts by language, en and ar.']];
        }
        $out = $before;
        $errors = [];
        foreach ($value as $language => $texts) {
            if (!in_array($language, self::LANGUAGES, true) || !is_array($texts)) {
                return [$before, ['texts' => 'Give the texts by language, en and ar.']];
            }
            foreach ($texts as $name => $text) {
                if (!isset(self::TEXTS[$name]) || !is_string($text)) {
                    return [$before, ['texts' => 'Each language has a heading, body, button and alt.']];
                }
                $clean = self::clean($text);
                if (mb_strlen($clean) > self::TEXTS[$name]) {
                    $errors["texts.{$language}.{$name}"] = 'Use at most ' . self::TEXTS[$name] . ' characters.';
                }
                $out[$language][$name] = $clean;
            }
        }

        return [$out, $errors];
    }

    /** One paragraph, no control characters. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $text));
    }

    private static function isDay(string $day): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
