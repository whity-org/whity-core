<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\RouteTemplate;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Audience\ExplicitRuleResolver;
use Whity\Core\Document\RouteTemplate\RouteTemplateGraph;
use Whity\Core\Document\RouteTemplate\RouteTemplateRejectedException;
use Whity\Core\Document\Routing\RoleBelowActorRuleResolver;
use Whity\Core\Document\Routing\RoleRuleResolver;
use Whity\Core\Document\Routing\RouteStepExclusions;
use Whity\Core\Document\Routing\RouteStepInputs;
use Whity\Core\Document\Routing\RouteStepOpinions;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Group\GroupResolver;
use Whity\Core\Group\GroupRuleResolver;
use Whity\Core\Group\UserGroupRepository;
use Whity\Sdk\Routing\RoutingRuleContext;
use Whity\Sdk\Routing\RoutingRuleResolverInterface;

/**
 * Validating a whole flow before a row is written (#1027).
 *
 * Every assertion here is about an OUTCOME the author would see — the request
 * refused, and refused with a message naming the stage — rather than about the
 * shape of an intermediate. The two failures worth naming, because they are the
 * ones a template can produce that nothing downstream would ever report:
 *
 *  - AN EDGE LEAVING A NON-DECISION STAGE. It can never fire, because such a
 *    stage produces no verdict. Saved, it would sit on the canvas looking like
 *    part of the design and route nothing, forever.
 *
 *  - A QUORUM ON A NON-DECISION STAGE. It can never be consulted, and a stored
 *    value nothing reads is indistinguishable on screen from one that works.
 *
 * Both are the stored-intention failure migration 112 names for configured
 * effects, reached through a different door.
 */
final class RouteTemplateGraphTest extends TestCase
{
    private RouteTemplateGraph $graph;

    protected function setUp(): void
    {
        $registry = new RoutingRuleRegistry();
        // A kind whose validate() refuses a config, so the "the resolver's own
        // message reaches the author" path is exercised against a real registry
        // and a real resolver rather than a mock of either.
        $registry->register('acme', ['committee' => new FakeCommitteeResolver()]);

        $this->graph = new RouteTemplateGraph($registry);
    }

    /**
     * A minimal valid stage naming the fake kind.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function stage(int $position, array $overrides = []): array
    {
        return array_merge([
            'position' => $position,
            'rule_kind' => 'acme:committee',
            'rule_config' => ['committee_id' => 4],
            'decision' => false,
        ], $overrides);
    }

    public function testAcceptsALinearFlowWithNoEdgesAtAll(): void
    {
        $result = $this->graph->validate([$this->stage(1), $this->stage(2)], [], 20);

        self::assertCount(2, $result['steps']);
        self::assertSame([], $result['edges']);
        // Absent coordinates default to the origin rather than being refused: a
        // graph authored through the API has no canvas, and the editor lays one
        // out on first open.
        self::assertSame(0, $result['steps'][0]['canvas_x']);
    }

    public function testRefusesAnEdgeLeavingAStageThatProducesNoVerdict(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('is not a decision step');

        $this->graph->validate(
            [$this->stage(1), $this->stage(2)],
            [['from' => 1, 'to' => 2, 'verdict' => 'approved']],
            20
        );
    }

    public function testAcceptsBothVerdictEdgesFromOneDecisionStage(): void
    {
        // The motivating shape: approve goes on, reject diverges.
        $result = $this->graph->validate(
            [$this->stage(1, ['decision' => true]), $this->stage(2), $this->stage(3)],
            [
                ['from' => 1, 'to' => 2, 'verdict' => 'approved'],
                ['from' => 1, 'to' => 3, 'verdict' => 'rejected'],
            ],
            20
        );

        self::assertSame(
            [
                ['from' => 1, 'to' => 2, 'verdict' => 'approved'],
                ['from' => 1, 'to' => 3, 'verdict' => 'rejected'],
            ],
            $result['edges']
        );
    }

    public function testAcceptsARejectEdgePointingBackwards(): void
    {
        // "Send it back to the author to fix" is a cycle, and it is the single
        // most common real approval design. A validator that refused cycles would
        // refuse the feature's motivating example.
        $result = $this->graph->validate(
            [$this->stage(1), $this->stage(2, ['decision' => true])],
            [['from' => 2, 'to' => 1, 'verdict' => 'rejected']],
            20
        );

        self::assertSame([['from' => 2, 'to' => 1, 'verdict' => 'rejected']], $result['edges']);
    }

    public function testRefusesTwoEdgesForOneVerdict(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage("two 'approved' edges");

        $this->graph->validate(
            [$this->stage(1, ['decision' => true]), $this->stage(2), $this->stage(3)],
            [
                ['from' => 1, 'to' => 2, 'verdict' => 'approved'],
                ['from' => 1, 'to' => 3, 'verdict' => 'approved'],
            ],
            20
        );
    }

    public function testRefusesAnEdgeToAPositionThatIsNotOnTheCanvas(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('no step at position 9');

        $this->graph->validate(
            [$this->stage(1, ['decision' => true])],
            [['from' => 1, 'to' => 9, 'verdict' => 'approved']],
            20
        );
    }

    public function testRefusesASelfLoop(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('cannot lead to itself');

        $this->graph->validate(
            [$this->stage(1, ['decision' => true])],
            [['from' => 1, 'to' => 1, 'verdict' => 'rejected']],
            20
        );
    }

    public function testRefusesAQuorumOnAStageThatAsksForNoVerdict(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('only means something on a decision step');

        $this->graph->validate(
            [$this->stage(1, ['decision' => false, 'decision_quorum' => 'any'])],
            [],
            20
        );
    }

    public function testAcceptsAQuorumOnADecisionStage(): void
    {
        $result = $this->graph->validate(
            [$this->stage(1, ['decision' => true, 'decision_quorum' => 'majority'])],
            [],
            20
        );

        self::assertSame('majority', $result['steps'][0]['decision_quorum']);
    }

    public function testTreatsAnAbsentQuorumAsDeferredRatherThanResolvingIt(): void
    {
        // NULL means "follow the tenant setting". Resolving it here would freeze
        // today's answer onto a design whose whole point is that the setting can
        // change it later.
        $result = $this->graph->validate([$this->stage(1, ['decision' => true])], [], 20);

        self::assertNull($result['steps'][0]['decision_quorum']);
    }

    public function testRefusesAQuorumOutsideTheVocabulary(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('decision_quorum');

        $this->graph->validate(
            [$this->stage(1, ['decision' => true, 'decision_quorum' => 'two_thirds'])],
            [],
            20
        );
    }

    public function testRefusesAVerdictOutsideTheVocabularyAndSaysWhyThereIsNoUnconditionalEdge(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('falls through to the next position');

        $this->graph->validate(
            [$this->stage(1, ['decision' => true]), $this->stage(2)],
            [['from' => 1, 'to' => 2, 'verdict' => 'always']],
            20
        );
    }

    public function testRefusesAnUnregisteredRuleKind(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage("no routing rule 'acme:ghost' is registered");

        $this->graph->validate([$this->stage(1, ['rule_kind' => 'acme:ghost'])], [], 20);
    }

    public function testRelaysTheResolversOwnMessageAboutItsOwnConfig(): void
    {
        // The resolver decides whether its config is usable, and its message was
        // written for this author to read. Re-validating here would be a second
        // implementation of a rule's semantics — wrong for every plugin kind by
        // construction.
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage("needs a 'committee_id'");

        $this->graph->validate([$this->stage(1, ['rule_config' => []])], [], 20);
    }

    /** @return iterable<string, array{array<string, string|int>, list<array<string, mixed>>, 2?: list<array<string, mixed>>, 3?: bool}> */
    public static function mistakes(): iterable
    {
        $decide = ['decision' => true];
        $final  = ['kind' => 'finalise', 'rule_kind' => 'finalise', 'rule_config' => []];
        $value  = ['key' => 'meeting', 'label' => 'Meeting'];
        $edge   = static fn (string $verdict, int $from, int $to): array => ['from' => $from, 'to' => $to, 'verdict' => $verdict];

        yield 'nobody chosen' => [['code' => 'choose_who', 'step' => 2], [[], ['rule_kind' => 'role', 'rule_config' => []]]];
        yield 'an add-on that is gone' => [['code' => 'rule_missing', 'step' => 1], [['rule_kind' => 'acme:ghost']]];
        yield 'more stages than allowed' => [['code' => 'too_many_steps', 'count' => 5, 'limit' => 4], [[], [], [], [], []]];
        yield 'a long name' => [['code' => 'step_name_too_long', 'step' => 1, 'limit' => 160], [['label' => str_repeat('a', 161)]]];
        yield 'a decision that only tells' => [['code' => 'decides_and_tells', 'step' => 1], [['decision' => true, 'satisfied_by' => 'delivery']]];
        yield 'too many values' => [['code' => 'too_many_values', 'limit' => 5, 'step' => 1], [['inputs' => array_fill(0, 6, $value)]]];
        yield 'a value with no name' => [['code' => 'value_name_missing', 'value' => 2, 'step' => 1], [['inputs' => [$value, ['key' => 'room', 'label' => ' ']]]]];
        yield 'a value with a long name' => [['code' => 'value_name_too_long', 'limit' => 80, 'step' => 1], [['inputs' => [['key' => 'room', 'label' => str_repeat('a', 81)]]]]];
        yield 'one choice only' => [['code' => 'value_options_count', 'value' => 1, 'limit' => RouteStepInputs::MAX_OPTIONS, 'step' => 1], [['inputs' => [$value + ['type' => 'choice', 'options' => [['value' => 'a', 'label' => 'A']]]]]]];
        yield 'a choice with no name' => [['code' => 'value_option_incomplete', 'value' => 1, 'step' => 1], [['inputs' => [$value + ['type' => 'choice', 'options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => '']]]]]]];
        yield 'values where nobody acts' => [['code' => 'values_not_here', 'step' => 1], [['satisfied_by' => 'delivery', 'inputs' => [$value]]]];
        yield 'too many questions to leave out by' => [['code' => 'too_many_left_out', 'limit' => RouteStepExclusions::MAX, 'step' => 1], [['exclude_named_in' => array_map(static fn (int $n): string => 'q' . $n, range(0, RouteStepExclusions::MAX))]]];
        yield 'opinions at a decision' => [['code' => 'opinions_not_here', 'step' => 1], [$decide + ['opinion_role_id' => 4]]];
        yield 'too many days' => [['code' => 'days_out_of_range', 'limit' => RouteStepOpinions::MAX_DAYS, 'step' => 1], [['opinion_days' => 9999]]];
        yield 'two final documents' => [['code' => 'one_final_only'], [[], $final, $final]];
        yield 'the final document is not last' => [['code' => 'final_not_last'], [$final, []]];
        yield 'no PDFs here' => [['code' => 'final_unavailable'], [[], $final], [], false];
        yield 'a stage leads to itself' => [['code' => 'step_to_itself', 'step' => 1], [$decide, []], [$edge('approved', 1, 1)]];
        yield 'a path from a stage that asks nothing' => [['code' => 'not_a_decision', 'step' => 1], [[], []], [$edge('approved', 1, 2)]];
        yield 'a rejection to the final document' => [['code' => 'rejection_to_final', 'step' => 1], [$decide, $final], [$edge('rejected', 1, 2)]];
        yield 'two paths for one answer' => [['code' => 'two_ways', 'step' => 1], [$decide, [], []], [$edge('approved', 1, 2), $edge('approved', 1, 3)]];
    }

    /**
     * What a screen needs to say it in the reader's language (#3480).
     *
     * @param array<string, string|int>  $details
     * @param list<array<string, mixed>> $stages
     * @param list<array<string, mixed>> $edges
     */
    #[DataProvider('mistakes')]
    public function testAMistakeInTheDrawingHasAFixedCode(array $details, array $stages, array $edges = [], bool $pdfs = true): void
    {
        $pdo   = $this->createStub(\PDO::class);
        $rules = new RoutingRuleRegistry();
        $rules->register('acme', ['committee' => new FakeCommitteeResolver()]);
        $rules->registerCoreRoutingRules(
            new RoleRuleResolver($pdo),
            new RoleBelowActorRuleResolver($pdo),
            new ExplicitRuleResolver(),
            new GroupRuleResolver(new GroupResolver($pdo, new UserGroupRepository($pdo), static fn (): RoutingRuleRegistry => $rules)),
        );
        $steps = array_map(fn (array $stage, int $at): array => $this->stage($at + 1, $stage), $stages, array_keys($stages));

        try {
            (new RouteTemplateGraph($rules, static fn (): bool => $pdfs))->validate($steps, $edges, 4);
            self::fail('This drawing must be refused.');
        } catch (RouteTemplateRejectedException $e) {
            self::assertSame($details, $e->details, $e->clientMessage);
        }
    }

    public function testAPluginsOwnRuleKeepsItsOwnSentence(): void
    {
        try {
            $this->graph->validate([$this->stage(1, ['rule_config' => []])], [], 20);
            self::fail('This drawing must be refused.');
        } catch (RouteTemplateRejectedException $e) {
            self::assertSame([], $e->details);
        }
    }

    public function testRefusesDuplicatePositions(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('share position 1');

        $this->graph->validate([$this->stage(1), $this->stage(1)], [], 20);
    }

    public function testRefusesMoreStagesThanTheTenantCeilingAndNamesTheSetting(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('documents.routing_max_steps');

        $this->graph->validate([$this->stage(1), $this->stage(2), $this->stage(3)], [], 2);
    }

    public function testRefusesAJsonObjectWhereAListOfStagesWasMeant(): void
    {
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('JSON array, not an object');

        $this->graph->validate(['a' => $this->stage(1)], [], 20);
    }

    public function testRefusesACoordinateFarOutsideTheCanvas(): void
    {
        // A node at 10^9 is not visible, is not reachable by fit-to-view, and
        // looks to its author exactly like a node that vanished.
        $this->expectException(RouteTemplateRejectedException::class);
        $this->expectExceptionMessage('canvas_x');

        $this->graph->validate([$this->stage(1, ['canvas_x' => 1000000000])], [], 20);
    }

    public function testKeepsNegativeCoordinatesBecauseAnRtlFlowUsesThem(): void
    {
        // Not an edge case to be clamped away: under RTL every horizontal axis is
        // mirrored, so a perfectly ordinary right-to-left flow has negative x on
        // every stage but the first.
        $result = $this->graph->validate([$this->stage(1, ['canvas_x' => -296])], [], 20);

        self::assertSame(-296, $result['steps'][0]['canvas_x']);
    }
}

/**
 * A plugin-contributed kind, so the registry path under test is the real one.
 */
final class FakeCommitteeResolver implements RoutingRuleResolverInterface
{
    public function label(): string
    {
        return 'Everyone on a committee';
    }

    public function validate(array $config): void
    {
        if (!isset($config['committee_id'])) {
            throw new InvalidArgumentException("the 'committee' rule needs a 'committee_id'");
        }
    }

    public function resolve(RoutingRuleContext $context): array
    {
        return [];
    }
}
