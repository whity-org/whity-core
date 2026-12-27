<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\RouteTemplate;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Document\RouteTemplate\GuidedReview;

/** WHIT-1857: which routes the easy review pages can show. */
final class GuidedReviewTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $steps
     * @param list<array{from: int, to: int, verdict: string}> $edges
     */
    #[DataProvider('fits')]
    public function testShapesThatFit(array $steps, array $edges = []): void
    {
        self::assertSame([], GuidedReview::problems($steps, $edges));
    }

    /** @return iterable<string, array{0: list<array<string, mixed>>, 1?: list<array{from: int, to: int, verdict: string}>}> */
    public static function fits(): iterable
    {
        yield 'review, then a decision' => [[self::review(1), self::decide(2)]];
        yield 'two reviews and a final document' => [[self::review(1), self::review(2), self::decide(3), self::finalise(4)]];
        yield 'positions with a gap' => [[self::review(1), self::decide(5)], []];
        yield 'an approval drawn to the next stage' => [
            [self::review(1), self::decide(2), self::finalise(3)],
            [['from' => 2, 'to' => 3, 'verdict' => 'approved']],
        ];
        yield 'one named person decides' => [[self::review(1), self::decide(2, ['rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [4]]])]];
        yield 'one of several named people is enough' => [[
            self::review(1),
            self::decide(2, ['rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [4, 5]], 'decision_quorum' => 'any']),
        ]];
    }

    /**
     * @param list<array{code: string, position: int|null}> $expected
     * @param list<array<string, mixed>> $steps
     * @param list<array{from: int, to: int, verdict: string}> $edges
     */
    #[DataProvider('doesNotFit')]
    public function testShapesThatDoNotFitSayWhyAndWhere(array $expected, array $steps, array $edges = []): void
    {
        self::assertSame($expected, GuidedReview::problems($steps, $edges));
        foreach ($expected as $problem) {
            self::assertNotSame(GuidedReview::message('unknown'), GuidedReview::message($problem['code']));
        }
    }

    /** @return iterable<string, array{0: list<array{code: string, position: int|null}>, 1: list<array<string, mixed>>, 2?: list<array{from: int, to: int, verdict: string}>}> */
    public static function doesNotFit(): iterable
    {
        yield 'nothing drawn' => [[self::problem('no_stages', null)], []];
        yield 'nobody decides' => [[self::problem('no_decision', null)], [self::review(1)]];
        yield 'nobody reviews' => [[self::problem('no_review', null)], [self::decide(1)]];
        yield 'a second decision' => [[self::problem('after_decision', 3)], [self::review(1), self::decide(2), self::decide(3)]];
        yield 'a review after the decision' => [[self::problem('after_decision', 3)], [self::review(1), self::decide(2), self::review(3)]];
        yield 'two named people decide together' => [
            [self::problem('several_deciders', 2)],
            [self::review(1), self::decide(2, ['rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [4, 5]]])],
        ];
        yield 'a majority decides' => [[self::problem('several_deciders', 2)], [self::review(1), self::decide(2, ['decision_quorum' => 'majority'])]];
        yield 'everybody at a review has to act' => [
            [self::problem('all_must_act', 1)],
            [self::review(1, ['first_act_closes' => false]), self::decide(2)],
        ];
        yield 'a stage that only tells' => [
            [self::problem('tells_only', 2)],
            [self::review(1), self::review(2, ['satisfied_by' => 'delivery']), self::decide(3)],
        ];
        yield 'a signature' => [[self::problem('signs', 2)], [self::review(1), self::review(2, ['kind' => 'sign']), self::decide(3)]];
        yield 'a stamp' => [[self::problem('signs', 2)], [self::review(1), self::review(2, ['kind' => 'stamp']), self::decide(3)]];
        yield 'something to fill in, which the pages ask for' => [
            [],
            [self::review(1, ['inputs' => [['key' => 'supervisor', 'type' => 'person']]]), self::decide(2, ['inputs' => [['key' => 'grade', 'type' => 'text']]])],
        ];
        yield 'people chosen by a plugin' => [
            [self::problem('plugin_rule', 1)],
            [self::review(1, ['rule_kind' => 'acme:supervisor']), self::decide(2)],
        ];
        yield 'a rejection that goes back' => [
            [self::problem('branches', 2)],
            [self::review(1), self::decide(2)],
            [['from' => 2, 'to' => 1, 'verdict' => 'rejected']],
        ];
        yield 'an approval that jumps' => [
            [self::problem('branches', 2)],
            [self::review(1), self::decide(2), self::finalise(3)],
            [['from' => 2, 'to' => 1, 'verdict' => 'approved']],
        ];
    }

    /** @return array{code: string, position: int|null} */
    private static function problem(string $code, ?int $position): array
    {
        return ['code' => $code, 'position' => $position];
    }

    /**
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function review(int $position, array $with = []): array
    {
        return $with + self::decide($position, ['decision' => false, 'first_act_closes' => true]);
    }

    /**
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function decide(int $position, array $with = []): array
    {
        return $with + [
            'position' => $position,
            'rule_kind' => 'role',
            'rule_config' => ['role_id' => 7],
            'decision' => true,
            'decision_quorum' => null,
            'satisfied_by' => 'act',
            'kind' => null,
            'inputs' => [],
            'first_act_closes' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function finalise(int $position): array
    {
        return self::decide($position, ['decision' => false, 'kind' => 'finalise', 'rule_kind' => 'finalise', 'rule_config' => []]);
    }
}
