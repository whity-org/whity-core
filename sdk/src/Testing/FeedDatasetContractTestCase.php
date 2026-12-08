<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Feed\Condition;
use Whity\Sdk\Feed\Dataset;
use Whity\Sdk\Feed\Field;
use Whity\Sdk\Feed\Request;

/**
 * What every feed {@see Dataset} promises (SDK 1.202, WHIT-1554). Extend it
 * in your plugin's tests with your dataset over a test database or memory.
 *
 * {@see seed()} puts rows in {@see workspace()} and none in
 * {@see otherWorkspace()}; the cases then page, filter and count them the way
 * core does.
 */
abstract class FeedDatasetContractTestCase extends TestCase
{
    abstract protected function dataset(): Dataset;

    /** Puts this many live rows, with different `updated_at`s, in a workspace. */
    abstract protected function seed(int $workspaceId, int $rows): void;

    protected function workspace(): int
    {
        return 7;
    }

    protected function otherWorkspace(): int
    {
        return 8;
    }

    /** The person reading; one who sees every seeded row. */
    protected function profile(): int
    {
        return 11;
    }

    public function testItIsNamedLabelledAndGated(): void
    {
        $dataset = $this->dataset();
        self::assertMatchesRegularExpression('/^[A-Z][A-Za-z0-9]{0,59}$/', $dataset->name(), 'a PascalCase name');
        self::assertNotSame('', trim($dataset->label()['en']), 'a name in English');
        self::assertNotSame('', trim($dataset->label()['ar']), 'a name in Arabic');
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9_.-]*:[a-z][a-z0-9_]*$/', $dataset->permission(), 'a permission');
        $names = [];
        foreach ($dataset->fields() as $field) {
            self::assertInstanceOf(Field::class, $field);
            self::assertNotContains($field->name, array_merge(['id'], Field::RESERVED), 'core adds id, updated_at and deleted');
            self::assertNotContains($field->name, $names, 'each field once');
            $names[] = $field->name;
        }
    }

    public function testEveryRowHasItsKeyChangeAndFieldsTyped(): void
    {
        $this->seed($this->workspace(), 3);
        $rows = $this->dataset()->rows($this->request());
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            self::assertIsInt($row['id'] ?? null, 'id is a whole number');
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', (string) ($row['updated_at'] ?? ''), 'updated_at is a UTC time');
            self::assertFalse((bool) ($row['deleted'] ?? false));
            foreach ($this->dataset()->fields() as $field) {
                self::assertArrayHasKey($field->name, $row, 'every field has a value or null');
                $value = $row[$field->name];
                if ($value === null) {
                    continue;
                }
                match ($field->type) {
                    Field::INT => self::assertIsInt($value, $field->name),
                    Field::DECIMAL => self::assertMatchesRegularExpression('/^-?\d+(\.\d+)?$/', (string) $value, $field->name . ' is a decimal string'),
                    Field::DATE => self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $value, $field->name),
                    Field::DATETIME => self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', (string) $value, $field->name),
                    Field::BOOLEAN => self::assertIsBool($value, $field->name),
                    default => self::assertIsString($value, $field->name),
                };
            }
        }
    }

    public function testItPagesByKeyWithoutGapsOrRepeats(): void
    {
        $this->seed($this->workspace(), 5);
        $all = array_map(static fn (array $r): int => (int) $r['id'], $this->dataset()->rows($this->request()));
        self::assertSame($all, $this->sorted($all), 'ordered by id');

        $seen = [];
        $after = null;
        for ($i = 0; $i < 10; $i++) {
            $page = $this->dataset()->rows($this->request(afterId: $after, limit: 2));
            self::assertLessThanOrEqual(2, count($page), 'at most limit rows');
            if ($page === []) {
                break;
            }
            foreach ($page as $row) {
                $seen[] = (int) $row['id'];
            }
            $after = (int) $page[count($page) - 1]['id'];
        }
        self::assertSame($all, $seen);
    }

    public function testItPagesByChange(): void
    {
        $this->seed($this->workspace(), 4);
        $rows = $this->dataset()->rows($this->request(byChange: true));
        $keys = array_map(static fn (array $r): array => [self::utc((string) $r['updated_at']), (int) $r['id']], $rows);
        $sorted = $keys;
        sort($sorted);
        self::assertSame($sorted, $keys, 'ordered by updated_at, then id');

        [$change, $id] = $keys[1];
        $rest = $this->dataset()->rows($this->request(byChange: true, afterId: $id, afterChange: $change));
        self::assertSame(array_slice(array_column($keys, 1), 2), array_map(static fn (array $r): int => (int) $r['id'], $rest));
    }

    public function testConditionsAndCountUseTheSamePredicate(): void
    {
        $this->seed($this->workspace(), 3);
        $rows = $this->dataset()->rows($this->request());
        $first = (int) $rows[0]['id'];
        self::assertSame(3, $this->dataset()->count($this->request()));

        $one = new Condition('id', 'eq', $first);
        self::assertSame([$first], array_map(static fn (array $r): int => (int) $r['id'], $this->dataset()->rows($this->request([$one]))));
        self::assertSame(1, $this->dataset()->count($this->request([$one])));

        $later = new Condition('id', 'gt', $first);
        self::assertSame(2, $this->dataset()->count($this->request([$later])));
        self::assertSame(0, $this->dataset()->count($this->request([new Condition('deleted', 'eq', true)])));
    }

    public function testAnotherWorkspaceReadsNothing(): void
    {
        $this->seed($this->workspace(), 2);
        $other = new Request($this->otherWorkspace(), $this->profile());
        self::assertSame([], $this->dataset()->rows($other));
        self::assertSame(0, $this->dataset()->count($other));
    }

    /** @param list<Condition> $conditions */
    protected function request(array $conditions = [], bool $byChange = false, ?int $afterId = null, ?string $afterChange = null, int $limit = 5000): Request
    {
        return new Request($this->workspace(), $this->profile(), $conditions, $byChange, $afterId, $afterChange, $limit);
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    private static function utc(string $value): string
    {
        return substr(str_replace('T', ' ', $value), 0, 19);
    }
}
