<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use Whity\Core\Document\Routing\RouteQuorum;
use Whity\Core\Document\Routing\RouteSatisfaction;
use Whity\Core\Document\Routing\RouteStepKind;
use Whity\Core\Document\Routing\RouteStepOpinions;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingRuleLabels;
use Whity\Core\Form\FormSubmissionRouteSubject;

/**
 * Whether a route can use the easy review pages (WHIT-1857).
 *
 * Those pages know one shape: one or more review stages in a line, where the
 * first person to act settles it, then one final decision, then optionally the
 * final document. Any other shape keeps the ordinary page, which shows all of
 * them.
 *
 * Asked twice: of a template, when an admin turns the pages on, and of the
 * route's own steps every time it is read. A template redrawn into another shape
 * therefore falls back on its own, and a route keeps the shape it started with.
 */
final class GuidedReview
{
    public const NO_STAGES = 'no_stages';
    public const NO_REVIEW = 'no_review';
    public const NO_DECISION = 'no_decision';
    public const AFTER_DECISION = 'after_decision';
    public const SEVERAL_DECIDERS = 'several_deciders';
    public const ALL_MUST_ACT = 'all_must_act';
    public const BRANCHES = 'branches';
    public const TELLS_ONLY = 'tells_only';
    public const SIGNS = 'signs';
    public const ASKS_VALUES = 'asks_values';
    public const PLUGIN_RULE = 'plugin_rule';

    /** What an admin turning it on is told, by reason. */
    private const MESSAGES = [
        self::NO_STAGES => 'This route has no stages yet.',
        self::NO_REVIEW => 'Add a stage where somebody reads the application and passes it on, before the decision.',
        self::NO_DECISION => 'Add one stage at the end where somebody approves or rejects.',
        self::AFTER_DECISION => 'Only the final document may come after the decision, and there can be only one decision.',
        self::SEVERAL_DECIDERS => 'Several people decide together here. Easy review works with one person deciding.',
        self::ALL_MUST_ACT => 'At a review stage everybody has to act. Let the first person who acts settle it.',
        self::BRANCHES => 'This route has branches or goes back to an earlier stage. Easy review needs one straight line.',
        self::TELLS_ONLY => 'A stage of this route only tells people. Easy review can\'t show that yet.',
        self::SIGNS => 'A stage of this route asks for a signature or a stamp. Easy review can\'t show that yet.',
        self::ASKS_VALUES => 'A stage of this route asks people to fill in something. Easy review can\'t show that yet.',
        self::PLUGIN_RULE => 'An add-on chooses the people at one stage. Easy review can\'t show that yet.',
    ];

    public function __construct(private readonly RouteTemplateRepository $templates)
    {
    }

    /**
     * Why these steps can't use the easy pages, in the order a person would fix
     * them; empty when they can. `position` is null when it is about the whole route.
     *
     * @param list<array<string, mixed>> $steps in order, as a template or a route has them
     * @param list<array{from: int, to: int, verdict: string}> $edges by position
     * @return list<array{code: string, position: int|null}>
     */
    public static function problems(array $steps, array $edges): array
    {
        if ($steps === []) {
            return [['code' => self::NO_STAGES, 'position' => null]];
        }

        $problems = [];
        $reviews = 0;
        $decidedAt = null;
        /** @var array<int, int|null> $next */
        $next = [];
        foreach ($steps as $index => $step) {
            $position = (int) $step['position'];
            $next[$position] = isset($steps[$index + 1]) ? (int) $steps[$index + 1]['position'] : null;
            $decides = ($step['decision'] ?? false) === true;
            $kind = $step['kind'] ?? null;

            if ($decidedAt !== null && $kind !== RouteStepKind::FINALISE) {
                $problems[] = ['code' => self::AFTER_DECISION, 'position' => $position];
                continue;
            }
            if ($kind === RouteStepKind::FINALISE) {
                continue;
            }

            $code = match (true) {
                in_array($kind, [RouteStepKind::SIGN, RouteStepKind::STAMP], true) => self::SIGNS,
                ($step['satisfied_by'] ?? RouteSatisfaction::ACT) !== RouteSatisfaction::ACT => self::TELLS_ONLY,
                ($step['inputs'] ?? []) !== [] => self::ASKS_VALUES,
                !in_array($step['rule_kind'], RoutingRuleLabels::CORE_KINDS, true) => self::PLUGIN_RULE,
                $decides && self::severalDecide($step) => self::SEVERAL_DECIDERS,
                !$decides && !RouteStepOpinions::of($step)['first_act_closes'] => self::ALL_MUST_ACT,
                default => null,
            };
            if ($code !== null) {
                $problems[] = ['code' => $code, 'position' => $position];
            }
            if ($decides) {
                $decidedAt = $position;
            } else {
                $reviews++;
            }
        }
        if ($decidedAt === null) {
            $problems[] = ['code' => self::NO_DECISION, 'position' => null];
        }
        if ($reviews === 0) {
            $problems[] = ['code' => self::NO_REVIEW, 'position' => null];
        }
        foreach ($edges as $edge) {
            // An approval drawn to the next stage says what happens anyway.
            if ($edge['verdict'] !== RouteVerdict::APPROVED || $edge['to'] !== ($next[$edge['from']] ?? null)) {
                $problems[] = ['code' => self::BRANCHES, 'position' => $edge['from']];
            }
        }

        return $problems;
    }

    public static function message(string $code): string
    {
        return self::MESSAGES[$code] ?? 'This route can\'t use easy review.';
    }

    /**
     * Whether this route is read on the easy pages: its template has them on now,
     * and its own steps have the shape they know.
     *
     * @param array<string, mixed> $route
     * @param list<array<string, mixed>> $steps the route's
     * @param list<array<string, mixed>> $edges the route's, by step id
     */
    public function appliesTo(int $tenantId, array $route, array $steps, array $edges): bool
    {
        if (($route['subject_type'] ?? null) !== FormSubmissionRouteSubject::TYPE || ($route['template_id'] ?? null) === null) {
            return false;
        }
        $template = $this->templates->findById((int) $route['template_id'], $tenantId);
        if ($template === null || $template['guided_review'] !== true) {
            return false;
        }

        return self::problems($steps, self::edgesByPosition($steps, $edges)) === [];
    }

    /**
     * A route's edges as {@see problems()} reads them: a route has them by step id.
     *
     * @param list<array<string, mixed>> $steps
     * @param list<array<string, mixed>> $edges
     * @return list<array{from: int, to: int, verdict: string}>
     */
    public static function edgesByPosition(array $steps, array $edges): array
    {
        $positions = array_column($steps, 'position', 'id');

        return array_map(static fn (array $edge): array => [
            'from' => (int) ($positions[$edge['from_step_id']] ?? 0),
            'to' => (int) ($positions[$edge['to_step_id']] ?? 0),
            'verdict' => (string) $edge['verdict'],
        ], $edges);
    }

    /**
     * Named people, or a majority, who all have to decide. Whoever holds a role
     * isn't known here: with `any` or `first` one of them is enough.
     *
     * @param array<string, mixed> $step
     */
    private static function severalDecide(array $step): bool
    {
        $quorum = $step['decision_quorum'] ?? null;
        if (in_array($quorum, [RouteQuorum::ANY, RouteQuorum::FIRST], true)) {
            return false;
        }
        $named = $step['rule_config']['profile_ids'] ?? null;

        return $quorum === RouteQuorum::MAJORITY || (is_array($named) && count($named) > 1);
    }
}
