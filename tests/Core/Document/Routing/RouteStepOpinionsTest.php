<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Core\Document\Routing\RouteStepOpinions;

/** WHIT-1712: the options that let a step ask for opinions. */
final class RouteStepOpinionsTest extends TestCase
{
    public function testAStepThatSaysNothingAsksNobody(): void
    {
        self::assertSame(RouteStepOpinions::NONE, RouteStepOpinions::parse([], false, 'act', null));
        self::assertTrue(RouteStepOpinions::mayAcknowledge([]));
        self::assertFalse(RouteStepOpinions::mayAcknowledge(['opinion_role_id' => 5]));
        self::assertFalse(RouteStepOpinions::mayAcknowledge(['first_act_closes' => true]));
    }

    /** @param array<string, mixed> $step */
    #[DataProvider('refused')]
    public function testWhatItRefuses(array $step, bool $decision, string $satisfiedBy, ?string $kind): void
    {
        $this->expectException(InvalidArgumentException::class);
        RouteStepOpinions::parse($step, $decision, $satisfiedBy, $kind);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool, 2: string, 3: ?string}> */
    public static function refused(): array
    {
        return [
            'a role that is not an id' => [['opinion_role_id' => 'reviewer'], false, 'act', null],
            'no days' => [['opinion_days' => 0], false, 'act', null],
            'too many days' => [['opinion_days' => 91], false, 'act', null],
            'days in words' => [['opinion_days' => '7'], false, 'act', null],
            'no days to answer' => [['answer_days' => 0], false, 'act', null],
            'days to answer where people only read' => [['answer_days' => 3], false, 'delivery', null],
            'first act not yes or no' => [['first_act_closes' => 'yes'], false, 'act', null],
            'opinions where people decide' => [['opinion_role_id' => 5], true, 'act', null],
            'opinions where people only read' => [['opinion_role_id' => 5], false, 'delivery', null],
            'opinions where people sign' => [['opinion_role_id' => 5], false, 'act', 'sign'],
            'first act where people only read' => [['first_act_closes' => true], false, 'delivery', null],
        ];
    }

    public function testTheOptionsTravelFromTheTemplateToTheRoute(): void
    {
        $flow = new Flow();
        $stages = $flow->templates->stepsFor($flow->template(['opinion_days' => 12, 'answer_days' => 5], 'Twelve days'), Flow::TENANT);
        self::assertSame(
            ['opinion_role_id' => Flow::ROLE_REVIEWER, 'opinion_days' => 12, 'first_act_closes' => true, 'answer_days' => 5],
            RouteStepOpinions::of($stages[0])
        );
        self::assertSame(RouteStepOpinions::NONE, RouteStepOpinions::of($stages[1]));

        [, $route] = $flow->send();
        $steps = $flow->steps->listForRoute((int) $route['id'], Flow::TENANT);
        self::assertSame([Flow::ROLE_REVIEWER, null], array_column($steps, 'opinion_role_id'));
        self::assertSame([true, false], array_column($steps, 'first_act_closes'));
    }
}
