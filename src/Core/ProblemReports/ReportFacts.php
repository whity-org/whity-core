<?php

declare(strict_types=1);

namespace Whity\Core\ProblemReports;

use Whity\Core\Mail\ReaderLanguage;
use Whity\Http\Validation\Field;

/**
 * What of a sent report is kept (WHIT-2180).
 *
 * The browser is never trusted on content. Only the fields below are read; any
 * other is dropped. Apart from the person's own words, nothing is free text:
 * the page, and a step that opened one, is a route pattern or a key of Whity's
 * own texts, what was pressed is such a key, and the rest are numbers, times and references in a known form.
 * What doesn't fit is left out, and the report is still taken: somebody with a
 * problem should not be told that their report has one.
 */
final class ReportFacts
{
    public const MAX_WORDS = 4000;
    public const MAX_STEPS = 30;
    public const MAX_KEY = 200;
    public const KINDS = ['opened', 'pressed', 'failed'];
    private const MAX_COUNT = 999;

    /** @param \Closure(string $domain, string $key): bool $isText whether Whity has a text under this key */
    public function __construct(private readonly \Closure $isText)
    {
    }

    /**
     * @param array<string, mixed> $given the sent report
     * @return array{words: string, language: string, page: ?string, doing: ?string, steps: list<array<string, int|string|null>>, browser: ?string, device: ?string, screen_width: ?int, screen_height: ?int, app_version: ?string}
     *
     * @throws ReportRefused only for the person's own words
     */
    public function from(array $given, ?string $userAgent, string $language): array
    {
        $screen = is_array($given['screen'] ?? null) ? $given['screen'] : [];
        $width = self::side($screen['width'] ?? null);
        $height = self::side($screen['height'] ?? null);
        $version = $given['version'] ?? null;

        return [
            'words' => self::words($given['words'] ?? ''),
            'language' => ReaderLanguage::from($given['language'] ?? null) ?? ReaderLanguage::from($language) ?? 'en',
            'page' => $this->page($given['page'] ?? null),
            'doing' => $this->text($given['doing'] ?? null),
            'steps' => $this->steps($given['steps'] ?? null),
            'browser' => self::browser((string) $userAgent),
            'device' => self::device((string) $userAgent),
            'screen_width' => $height === null ? null : $width,
            'screen_height' => $width === null ? null : $height,
            'app_version' => is_string($version) && preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/D', $version) === 1 ? $version : null,
        ];
    }

    /**
     * What a person typed, as plain text.
     *
     * @throws ReportRefused when it is too long or isn't text
     */
    public static function words(mixed $typed, bool $required = false): string
    {
        if (!is_string($typed) || !mb_check_encoding($typed, 'UTF-8')) {
            throw new ReportRefused('Write it as text.', 422, 'words_not_text');
        }
        $words = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', str_replace(["\r\n", "\r"], "\n", $typed)));
        if (mb_strlen($words) > self::MAX_WORDS) {
            throw new ReportRefused('That is too long. Keep it under ' . self::MAX_WORDS . ' characters.', 422, 'words_too_long', ['max' => self::MAX_WORDS]);
        }
        if ($required && $words === '') {
            throw new ReportRefused('Write something first.', 422, 'words_empty');
        }

        return $words;
    }

    /**
     * The address a visitor typed to get an answer, or null when they gave none.
     *
     * @throws ReportRefused
     */
    public static function email(mixed $typed): ?string
    {
        if ($typed === null || (is_string($typed) && trim($typed) === '')) {
            return null;
        }
        $email = is_string($typed) ? trim($typed) : '';
        if (strlen($email) > 254 || !Field::isEmail($email)) {
            throw new ReportRefused('This email address does not look right.', 422, 'email_invalid');
        }

        return $email;
    }

    /** A route pattern such as `/documents/[id]`, or a key of Whity's own texts. Never an address somebody was at. */
    private function page(mixed $page): ?string
    {
        if (!is_string($page) || strlen($page) > self::MAX_KEY) {
            return null;
        }
        if ($page === '/') {
            return $page;
        }
        // Each part is words of a route, or a hole. An id, a code or a token is neither.
        if (preg_match('#^(?:/(?:[a-z]{1,20}(?:-[a-z]{1,20}){0,4}|\[[A-Za-z]{1,30}\])){1,10}$#D', $page) === 1) {
            return $page;
        }

        return $this->text($page);
    }

    /** `domain:key` of a text Whity has, such as `forms:builder.addQuestion`. */
    private function text(mixed $label): ?string
    {
        if (!is_string($label) || strlen($label) > self::MAX_KEY || preg_match('/^([a-z]{1,30}):([A-Za-z0-9_.\-]{1,160})$/D', $label, $m) !== 1) {
            return null;
        }

        return ($this->isText)($m[1], $m[2]) ? $label : null;
    }

    /** @return list<array<string, int|string|null>> the newest {@see self::MAX_STEPS}, oldest first as sent */
    private function steps(mixed $given): array
    {
        $steps = [];
        foreach (is_array($given) ? array_slice(array_values($given), -self::MAX_STEPS) : [] as $step) {
            $at = is_array($step) ? self::time($step['at'] ?? null) : null;
            if (!is_array($step) || $at === null || !in_array($step['kind'] ?? null, self::KINDS, true)) {
                continue;
            }
            $failed = $step['kind'] === 'failed';
            $count = $step['count'] ?? 1;
            $status = $step['status'] ?? null;
            $reference = $step['reference'] ?? null;
            $steps[] = [
                'at' => $at,
                'kind' => $step['kind'],
                // What was opened is a page; what was pressed is a button.
                'label' => $step['kind'] === 'opened' ? $this->page($step['label'] ?? null) : $this->text($step['label'] ?? null),
                'count' => is_int($count) ? max(1, min(self::MAX_COUNT, $count)) : 1,
                'status' => $failed && is_int($status) && $status >= 100 && $status <= 599 ? $status : null,
                'reference' => $failed && is_string($reference) && preg_match('/^[0-9a-f]{4}-[0-9a-f]{4}$/D', $reference) === 1 ? $reference : null,
            ];
        }

        return $steps;
    }

    private static function time(mixed $at): ?string
    {
        if (!is_string($at) || preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d{1,6})?Z$/D', $at, $m) !== 1) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $m[1], new \DateTimeZone('UTC'));

        return $time !== false && $time->format('Y-m-d\TH:i:s') === $m[1] ? $m[1] . 'Z' : null;
    }

    private static function side(mixed $pixels): ?int
    {
        return is_int($pixels) && $pixels >= 1 && $pixels <= 20000 ? $pixels : null;
    }

    /** "Safari 26", from what the browser says it is; never the header itself. */
    private static function browser(string $agent): ?string
    {
        foreach ([
            'Edge' => '#Edg(?:A|iOS)?/(\d{1,3})\b#', 'Opera' => '#OPR/(\d{1,3})\b#', 'Firefox' => '#(?:Firefox|FxiOS)/(\d{1,3})\b#',
            'Chrome' => '#(?:Chrome|CriOS)/(\d{1,3})\b#', 'Safari' => '#Version/(\d{1,3})\b.*Safari/#',
        ] as $name => $pattern) {
            if (preg_match($pattern, $agent, $m) === 1) {
                return $name . ' ' . $m[1];
            }
        }

        return null;
    }

    private static function device(string $agent): ?string
    {
        foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Macintosh' => 'Mac', 'Linux' => 'Linux'] as $sign => $name) {
            if (str_contains($agent, $sign)) {
                return $name;
            }
        }

        return null;
    }
}
