<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

/** Putting one thing at a place in a list people order by hand (WHIT-1520). */
final class Positions
{
    /**
     * @param list<int> $ids the list as it is now
     * @return list<int> the list with `$id` at `$position`, clamped to the ends
     */
    public static function moved(array $ids, int $id, int $position): array
    {
        $rest = array_values(array_filter($ids, static fn (int $other): bool => $other !== $id));
        array_splice($rest, max(0, $position), 0, [$id]);

        return $rest;
    }

    public static function of(mixed $value): int
    {
        if (!is_int($value) || $value < 0) {
            throw CatalogueRejectedException::field('position', 'position is a place in the list, from 0');
        }

        return $value;
    }
}
