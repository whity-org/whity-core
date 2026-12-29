<?php

declare(strict_types=1);

namespace Whity\Core\Branch;

/**
 * Which branches (organisational units) a read covers (WHIT-2181).
 *
 * Money and stock services take one of these instead of a bare unit id, so
 * a caller cannot forget to say. {@see BranchAccess} makes the one a person
 * gets; work with no reader (a closing entry, an export of the whole
 * workspace) says {@see whole()} itself.
 *
 * Three kinds:
 * - the whole company, records without a branch included;
 * - one branch, picked by someone who may see them all: exactly that unit's
 *   records, as the branch picker has always worked;
 * - the branches of a person who holds the permission for some units only.
 *   Records without a branch are left out, and {@see covers()} names the
 *   branches so the reader is told the figures are part of the company.
 */
final class BranchScope
{
    /**
     * @param list<int>|null         $ids    null: every record, with a branch or without
     * @param array<int, string>|null $covers the branches by id, for a reader who sees part of the company
     */
    private function __construct(
        private readonly ?array $ids,
        private readonly ?int $ouId,
        private readonly ?array $covers,
        private readonly ?int $home = null,
    ) {
    }

    public static function whole(): self
    {
        return new self(null, null, null);
    }

    /** One branch, for a reader who may see the whole company; null is all of it. */
    public static function branch(?int $ouId): self
    {
        return $ouId === null ? self::whole() : new self([$ouId], $ouId, null);
    }

    /**
     * Some branches, for a reader who may see only those.
     *
     * @param array<int, string> $branches names by unit id; none covers nothing
     * @param int|null           $ouId     the one of them that was asked for
     * @param int|null           $home     the person's own unit, when they have just one
     */
    public static function only(array $branches, ?int $ouId = null, ?int $home = null): self
    {
        return new self(array_keys($branches), $ouId, $branches, $home);
    }

    /** Whether nothing is left out. */
    public function isWhole(): bool
    {
        return $this->ids === null;
    }

    /** Whether the reader sees part of the company, not merely looks at a part. */
    public function isLimited(): bool
    {
        return $this->covers !== null;
    }

    /**
     * The lines a limited person writes, each in a branch of theirs or in
     * none. When none names a branch they all go to the person's one branch,
     * so what they wrote stays theirs to see; someone with several says which.
     *
     * @template L of array{ou_id: ?int, ...}
     * @param list<L> $lines
     * @return list<L>
     *
     * @throws BranchRefusedException
     */
    public function place(array $lines): array
    {
        if ($this->covers === null) {
            return $lines;
        }
        $named = array_filter(array_column($lines, 'ou_id'), 'is_int');
        foreach ($named as $id) {
            if (!isset($this->covers[$id])) {
                throw BranchRefusedException::branch();
            }
        }
        if ($named !== []) {
            return $lines;
        }
        if ($this->home === null) {
            throw BranchRefusedException::choose();
        }

        foreach ($lines as &$line) {
            $line['ou_id'] = $this->home;
        }
        unset($line);
        /** @var list<L> $lines */

        return $lines;
    }

    /**
     * For a form: the branches to choose from, for somebody who has to say
     * which; nothing for everybody else.
     *
     * @return array{branches?: list<array{id: int, name: string}>}
     */
    public function choices(): array
    {
        $covers = $this->home === null ? $this->covers() : null;

        return $covers === null || $covers === [] ? [] : ['branches' => $covers];
    }

    /** The person's one branch, when they have just one: where what they write goes. */
    public function home(): ?int
    {
        return $this->home;
    }

    /** The branch that was asked for, if one was. */
    public function ouId(): ?int
    {
        return $this->ouId;
    }

    /**
     * The branches covered, for a reader who sees part of the company; null
     * for one who may see all of it.
     *
     * @return list<array{id: int, name: string}>|null
     */
    public function covers(): ?array
    {
        if ($this->covers === null) {
            return null;
        }
        $out = [];
        foreach ($this->covers as $id => $name) {
            $out[] = ['id' => $id, 'name' => $name];
        }

        return $out;
    }

    /**
     * A report's data with the branches it covers, as `covers`. A
     * whole-company reader's is returned as it is.
     *
     * @template T of array<string, mixed>
     * @param T $report
     * @return T
     */
    public function stamp(array $report): array
    {
        $covers = $this->covers();

        if ($covers === null) {
            return $report;
        }
        /** @var T $stamped */
        $stamped = $report + ['covers' => $covers];

        return $stamped;
    }

    /**
     * ` AND <column> …` for rows that carry their own branch, or nothing.
     * The ids are integers from the database, written in place, so no
     * statement's parameters change.
     */
    public function sql(string $column): string
    {
        return $this->ids === null ? '' : ' AND ' . $this->in($column);
    }

    /**
     * ` AND …` for a record whose LINES carry the branch (an invoice, a
     * journal entry): at least one line is in a covered branch and none is in
     * another. A line with no branch beside them (the customer's side of an
     * entry, its tax) does not count either way.
     *
     * @param string $lines  the lines' table
     * @param string $key    its column naming the record
     * @param string $record the alias of the record in the statement
     */
    public function recordSql(string $lines, string $key, string $record): string
    {
        if ($this->ids === null) {
            return '';
        }
        $from = "SELECT 1 FROM {$lines} bs WHERE bs.tenant_id = {$record}.tenant_id AND bs.{$key} = {$record}.id";

        return " AND EXISTS ({$from} AND {$this->in('bs.ou_id')}) AND NOT EXISTS ({$from} AND bs.ou_id IS NOT NULL AND NOT ({$this->in('bs.ou_id')}))";
    }

    private function in(string $column): string
    {
        return match (count($this->ids ?? [])) {
            0 => '1 = 0',
            1 => $column . ' = ' . (int) ($this->ids[0] ?? 0),
            default => $column . ' IN (' . implode(', ', array_map('intval', $this->ids ?? [])) . ')',
        };
    }
}
