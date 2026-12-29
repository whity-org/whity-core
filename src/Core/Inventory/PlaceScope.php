<?php

declare(strict_types=1);

namespace Whity\Core\Inventory;

use Whity\Core\Branch\BranchScope;

/**
 * The places whose stock a person works with (WHIT-1897): every place for
 * somebody who works with the whole company, and for others the places of
 * their branches. A place has the branch it names, or the one of the place
 * it is inside; a place with neither belongs to the whole company.
 */
final class PlaceScope
{
    /** @param list<int>|null $ids null: every place */
    public function __construct(private readonly ?array $ids, private readonly BranchScope $branches)
    {
    }

    public static function whole(): self
    {
        return new self(null, BranchScope::whole());
    }

    public function isWhole(): bool
    {
        return $this->ids === null;
    }

    public function branches(): BranchScope
    {
        return $this->branches;
    }

    /** @return list<int>|null null: every place */
    public function ids(): ?array
    {
        return $this->ids;
    }

    public function has(?int $placeId): bool
    {
        return $this->ids === null || ($placeId !== null && in_array($placeId, $this->ids, true));
    }

    /** ` AND …` for rows at one place, or nothing. The ids are integers from the database, written in place. */
    public function sql(string $column): string
    {
        return $this->ids === null ? '' : ' AND ' . $this->in($column);
    }

    /** ` AND …` for rows between two places, one of them theirs. */
    public function either(string $from, string $to): string
    {
        return $this->ids === null ? '' : ' AND (' . $this->in($from) . ' OR ' . $this->in($to) . ')';
    }

    /** ` AND …` for an order at a place of theirs, or one with no place that they made. */
    public function orderSql(string $place, string $maker, ?int $profileId): string
    {
        return $this->ids === null ? '' : ' AND (' . $this->in($place) . " OR ({$place} IS NULL AND " . ($profileId === null ? '1 = 0' : $maker . ' = ' . $profileId) . '))';
    }

    /**
     * An answer with the branches it covers, as `covers`; as it is for the
     * whole company.
     *
     * @template T of array<string, mixed>
     * @param T $answer
     * @return T
     */
    public function stamp(array $answer): array
    {
        return $this->ids === null ? $answer : $this->branches->stamp($answer);
    }

    private function in(string $column): string
    {
        return $this->ids === null || $this->ids === [] ? '1 = 0' : $column . ' IN (' . implode(', ', array_map('intval', $this->ids)) . ')';
    }
}
