<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Agent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Agent\AnswerLinks;

final class AnswerLinksTest extends TestCase
{
    /** @return iterable<string, array{0: mixed, 1: list<string>}> */
    public static function answers(): iterable
    {
        yield 'plain text, without the full stop after it' => ['See https://example.com/a?b=1. Or (http://example.com/c)', ['https://example.com/a?b=1', 'http://example.com/c']];
        yield 'anywhere in data, once' => [['data' => [['page' => 'https://example.com/x'], ['page' => 'https://example.com/x']]], ['https://example.com/x']];
        yield 'an address inside the workspace, where the name says it is one' => [['viewUrl' => '/admin/forms/3', 'link' => '/f/abc', 'path' => '/not/one'], ['/admin/forms/3', '/f/abc']];
        yield 'nothing a browser would run' => [['url' => 'javascript:alert(1)', 'link' => 'data:text/html,x', 'href' => 'ftp://example.com'], []];
        $many = array_map(static fn (int $n): string => "https://example.com/{$n}", range(1, 30));
        yield 'no more than ten' => [['all' => implode(' ', $many)], array_slice($many, 0, 10)];
    }

    /** @param list<string> $links */
    #[DataProvider('answers')]
    public function testTheAddressesInAnAnswer(mixed $answer, array $links): void
    {
        $text = is_string($answer) ? $answer : (string) json_encode($answer);

        self::assertSame($links, AnswerLinks::of(['content' => [['type' => 'text', 'text' => $text]]]));
    }

    public function testNothingToReadGivesNoLinks(): void
    {
        self::assertSame([], AnswerLinks::of(null));
        self::assertSame([], AnswerLinks::of(['content' => []]));
    }
}
