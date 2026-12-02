<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Report\Feed;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Report\Feed\Datasets\InvoicesDataset;
use Whity\Core\Report\Feed\FeedQueryException;
use Whity\Core\Report\Feed\FeedRequestParser;
use Whity\Core\Report\FeedDataset;

/**
 * What the feed reads from a request, and what it refuses (WHIT-1469,
 * design section 43 §5.2, DF.5, DF.6).
 */
final class FeedRequestParserTest extends TestCase
{
    public function testComparisonsJoinedByAndWithBracketsBecomeFilters(): void
    {
        $parsed = $this->parse([
            '$filter' => "(issue_date ge 2026-01-01) and status eq 'it''s' and updated_at gt 2026-03-01T09:30:00+03:00 and customer_id ne null",
            '$select' => 'id, total ,id',
            '$orderby' => 'updated_at asc',
            '$top' => '7000',
            '$count' => 'true',
        ]);
        $query = $parsed['query'];

        self::assertSame(
            [['issue_date', 'ge', '2026-01-01'], ['status', 'eq', "it's"], ['updated_at', 'gt', '2026-03-01 06:30:00'], ['customer_id', 'ne', null]],
            array_map(static fn ($f): array => [$f->column, $f->operator, $f->value], $query->filters)
        );
        self::assertSame(['id', 'total'], $query->select);
        self::assertTrue($query->orderByChange);
        self::assertSame(FeedDataset::MAX_PAGE, $query->pageSize, 'a page is at most 5,000 rows');
        self::assertSame(7000, $query->remaining);
        self::assertTrue($query->withCount);
        self::assertNull($parsed['token']);
    }

    public function testTheSameQueryHashesTheSameWhateverThePage(): void
    {
        $a = $this->parse(['$filter' => "status eq 'paid'", '$top' => '10']);
        $b = $this->parse(['$filter' => "status eq 'paid'", '$skiptoken' => 'abc']);
        $c = $this->parse(['$filter' => "status eq 'draft'"]);

        self::assertSame($a['hash'], $b['hash']);
        self::assertNotSame($a['hash'], $c['hash']);
        self::assertSame('abc', $b['token']);
    }

    /** @return iterable<string, array{array<string, string>, int}> */
    public static function refused(): iterable
    {
        yield '$skip' => [['$skip' => '10'], 501];
        yield '$expand' => [['$expand' => 'Lines'], 501];
        yield '$apply' => [['$apply' => 'aggregate(total with sum as t)'], 501];
        yield 'or' => [['$filter' => "status eq 'paid' or status eq 'draft'"], 501];
        yield 'not' => [['$filter' => "not status eq 'paid'"], 501];
        yield 'a function' => [['$filter' => "contains(customer_name, 'Cafe')"], 501];
        yield 'a column that cannot be filtered' => [['$filter' => 'total gt 5'], 501];
        yield 'an operator outside the list' => [['$filter' => "status has 'paid'"], 501];
        yield 'an unclosed bracket' => [['$filter' => "(status eq 'paid'"], 501];
        yield 'a dangling and' => [['$filter' => "status eq 'paid' and"], 501];
        yield 'an order on another column' => [['$orderby' => 'total'], 501];
        yield 'a descending order' => [['$orderby' => 'id desc'], 501];
        yield 'XML' => [['$format' => 'atom'], 501];
        yield 'an unknown column' => [['$filter' => 'nothing eq 1'], 400];
        yield 'an unknown selected column' => [['$select' => 'id,nothing'], 400];
        yield 'text without quotes' => [['$filter' => 'status eq paid'], 400];
        yield 'a number that is text' => [['$filter' => "customer_id eq '4'"], 400];
        yield 'a date that is not one' => [['$filter' => 'issue_date ge 2026-02-30'], 400];
        yield 'a time that is not one' => [['$filter' => 'updated_at gt yesterday'], 400];
        yield 'null compared by size' => [['$filter' => 'customer_id gt null'], 400];
        yield 'a negative top' => [['$top' => '-1'], 400];
        yield 'an unclosed quote' => [['$filter' => "status eq 'paid"], 400];
    }

    /** @param array<string, string> $params */
    #[DataProvider('refused')]
    public function testWhatTheFeedRefusesSaysWhy(array $params, int $status): void
    {
        try {
            $this->parse($params);
            self::fail('Accepted ' . json_encode($params));
        } catch (FeedQueryException $e) {
            self::assertSame($status, $e->status);
            self::assertNotSame('', $e->clientMessage);
        }
    }

    public function testTimesAreReadAsUtc(): void
    {
        self::assertSame('2026-01-01 00:00:00', FeedRequestParser::utc('2026-01-01'));
        self::assertSame('2026-01-01 00:00:00', FeedRequestParser::utc('2026-01-01T00:00Z'));
        self::assertSame('2025-12-31 21:00:00.500000', FeedRequestParser::utc('2026-01-01T00:00:00.5+03:00'));
        self::assertNull(FeedRequestParser::utc('2026-01-01 00:00:00'));
    }

    /**
     * @param array<string, string> $params
     * @return array{query: \Whity\Core\Report\Feed\FeedQuery, token: string|null, hash: string}
     */
    private function parse(array $params): array
    {
        return FeedRequestParser::parse(new InvoicesDataset(new \PDO('sqlite::memory:')), $params);
    }
}
