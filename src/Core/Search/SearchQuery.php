<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Core\Text\SearchText;

/**
 * What a person typed, read once for every source (WHIT-2300). The order of the
 * words doesn't matter. Nothing here depends on what the workspace holds.
 */
final class SearchQuery
{
    /** More words than this narrow nothing down any more. */
    private const MOST_TERMS = 8;

    /** The times results can be narrowed to with a press, the nearest first. */
    private const TIMES = ['this_week' => ['week', 0], 'this_month' => ['month', 0], 'last_month' => ['month', -1], 'this_year' => ['year', 0]];

    /**
     * @param list<SearchTerm>             $terms
     * @param array{string, string}|null   $within only records of this time, from and until
     */
    private function __construct(public readonly string $folded, public readonly array $terms, public readonly ?array $within = null)
    {
    }

    /** @return list<string> */
    public static function times(): array
    {
        return array_keys(self::TIMES);
    }

    /**
     * The times that leave some of these records and not all of them.
     *
     * @param list<string|null> $dates
     * @return list<string>
     */
    public static function narrowing(array $dates, ?DateTimeImmutable $now = null): array
    {
        $now = self::utc($now);

        return array_values(array_filter(self::times(), static function (string $time) use ($dates, $now): bool {
            [$from, $until] = self::away($now, ...self::TIMES[$time]);
            $left = count(array_filter($dates, static fn (?string $at): bool => $at !== null && $at >= $from && $at < $until));

            return $left > 0 && $left < count($dates);
        }));
    }

    private static function utc(?DateTimeImmutable $now): DateTimeImmutable
    {
        return ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
    }

    /** @param string|null $time one of {@see times()} */
    public static function read(string $typed, ?DateTimeImmutable $now = null, ?string $time = null): self
    {
        $now = self::utc($now);
        $folded = SearchText::fold($typed);
        $words = SearchText::words($folded);
        $terms = $fillers = [];
        $year = null;
        foreach ($words as $word) {
            if (preg_match('/^20\d\d$/', $word) === 1) {
                $year = (int) $word;
            }
        }

        for ($i = 0, $count = count($words); $i < $count;) {
            // The longest phrase first: "not paid" isn't "paid".
            for ($length = min(SearchWords::LONGEST, $count - $i); $length > 1; $length--) {
                $phrase = implode(' ', array_slice($words, $i, $length));
                $meaning = SearchWords::meaning($phrase);
                if ($meaning !== null) {
                    $terms[] = self::term($phrase, $meaning, $now, $year);
                    $i += $length;
                    continue 2;
                }
            }
            // A phone number is typed in groups.
            $digits = 0;
            while ($i + $digits < $count && ctype_digit($words[$i + $digits])) {
                $digits++;
            }
            $number = array_slice($words, $i, $digits);
            if ($digits > 1 && strlen(implode('', $number)) >= 6) {
                $terms[] = new SearchTerm(implode(' ', $number), number: true);
                $i += $digits;
                continue;
            }
            $word = $words[$i++];
            if (SearchWords::isFiller($word)) {
                $fillers[] = new SearchTerm($word);
                continue;
            }
            $terms[] = self::term($word, SearchWords::meaning($word) ?? SearchWords::meaning(SearchText::stem($word)), $now, $year);
        }

        return new self($folded, array_slice($terms === [] ? $fillers : $terms, 0, self::MOST_TERMS), isset(self::TIMES[$time ?? '']) ? self::away($now, ...self::TIMES[$time]) : null);
    }

    /** The same search for one of its words. */
    public static function only(SearchTerm $term): self
    {
        return new self($term->word, [$term]);
    }

    /** How many of the terms a record must satisfy: at least half, as people remember only part of it right. */
    public function enough(): int
    {
        return (int) ceil(count($this->terms) / 2);
    }

    /** @param array{words: list<string>, types: list<string>, states: list<string>, month: ?int, time: ?array{string, int}}|null $meaning */
    private static function term(string $word, ?array $meaning, DateTimeImmutable $now, ?int $year): SearchTerm
    {
        $time = match (true) {
            $meaning === null            => preg_match('/^20\d\d$/', $word) === 1 ? self::from("{$word}-01-01", '+1 year') : null,
            $meaning['time'] !== null    => self::away($now, ...$meaning['time']),
            $meaning['month'] !== null   => self::month($now, $meaning['month'], $year),
            default                      => null,
        };

        return new SearchTerm(
            $word,
            array_values(array_diff($meaning['words'] ?? [], [$word])),
            $meaning['types'] ?? [],
            $meaning['states'] ?? [],
            $time,
        );
    }

    /** @return array{string, string} */
    private static function away(DateTimeImmutable $now, string $unit, int $away): array
    {
        $start = match ($unit) {
            'day'   => $now,
            // Monday to Sunday in the calendar's own count; "last week" is meant loosely anyway.
            'week'  => $now->modify('monday this week'),
            'month' => $now->modify('first day of this month'),
            default => $now->setDate((int) $now->format('Y'), 1, 1),
        };

        return self::from($start->modify(sprintf('%+d %s', $away, $unit))->format('Y-m-d'), "+1 {$unit}");
    }

    /**
     * "January" is the nearest one, before or after now, unless a year was typed.
     *
     * @return array{string, string}
     */
    private static function month(DateTimeImmutable $now, int $month, ?int $year): array
    {
        if ($year === null) {
            $away = $month - (int) $now->format('n');
            $year = (int) $now->format('Y') + match (true) {
                $away > 6  => -1,
                $away < -6 => 1,
                default    => 0,
            };
        }

        return self::from(sprintf('%04d-%02d-01', $year, $month), '+1 month');
    }

    /** @return array{string, string} */
    private static function from(string $day, string $length): array
    {
        $start = new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone('UTC'));

        return [$start->format('Y-m-d H:i:s'), $start->modify($length)->format('Y-m-d H:i:s')];
    }
}
