<?php

declare(strict_types=1);

namespace Whity\Sdk\Metrics;

/**
 * One period of a workspace's own calendar (SDK 1.223, #2863): a term, a
 * semester, a fiscal year. Both days are included, written `Y-m-d`.
 *
 * `key` is the plugin's own stable name for it (`2026_27_t1`): syncing again
 * with the same key keeps the same period, so KPIs keep their history. Up to
 * 100 lowercase letters, digits, `_`, `-` and `.`.
 */
final class CalendarPeriod
{
    /**
     * @param array{en?: string, ar?: string} $name at least one language
     * @throws \InvalidArgumentException for a key, name or day that is not right
     */
    public function __construct(
        public readonly string $key,
        public readonly array $name,
        public readonly string $startsOn,
        public readonly string $endsOn,
        public readonly ?int $id = null,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9_.\-]{0,99}$/', $key) !== 1) {
            throw new \InvalidArgumentException('A period key is lowercase letters, digits, _, - and . (up to 100): ' . $key);
        }
        if (trim((string) ($name['en'] ?? '')) === '' && trim((string) ($name['ar'] ?? '')) === '') {
            throw new \InvalidArgumentException('A period has a name in English or Arabic');
        }
        foreach ([$startsOn, $endsOn] as $day) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
            if ($d === false || $d->format('Y-m-d') !== $day) {
                throw new \InvalidArgumentException('A period\'s days are written Y-m-d: ' . $day);
            }
        }
        if ($endsOn < $startsOn) {
            throw new \InvalidArgumentException('A period ends on or after the day it starts');
        }
    }
}
