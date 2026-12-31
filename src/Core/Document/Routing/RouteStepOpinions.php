<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use InvalidArgumentException;
use Whity\Core\Db\DbBool;

/**
 * A step's options for asking opinions (WHIT-1712): whose opinion may be asked
 * (`opinion_role_id`), how many days they get (`opinion_days`), and whether one
 * holder passing the item on closes the others' items (`first_act_closes`).
 *
 * The three travel together from a route design to a route, so they are read,
 * checked and stored here. Absent, a step asks nobody and every holder keeps
 * their own item, as before.
 *
 * Stateless — worker-safe.
 *
 * @phpstan-type OpinionOptions array{opinion_role_id: int|null, opinion_days: int, first_act_closes: bool, answer_days: int|null}
 */
final class RouteStepOpinions
{
    public const DEFAULT_DAYS = 3;
    public const MAX_DAYS = 90;

    /** What a step that says nothing carries. */
    public const NONE = ['opinion_role_id' => null, 'opinion_days' => self::DEFAULT_DAYS, 'first_act_closes' => false, 'answer_days' => null];

    /**
     * Static helper only — never instantiated.
     */
    private function __construct()
    {
    }

    /**
     * Read and check the options of one declared step.
     *
     * @param array<string, mixed> $step
     * @return OpinionOptions
     *
     * @throws InvalidArgumentException With a sentence naming what is wrong.
     */
    public static function parse(array $step, bool $decision, string $satisfiedBy, ?string $kind): array
    {
        $roleId = $step['opinion_role_id'] ?? null;
        if ($roleId !== null && (!is_int($roleId) || $roleId < 1)) {
            throw new InvalidArgumentException("'opinion_role_id' must be the id of a role.");
        }
        $days = $step['opinion_days'] ?? self::DEFAULT_DAYS;
        self::assertDays($days, "'opinion_days'");
        $firstCloses = $step['first_act_closes'] ?? false;
        if (!is_bool($firstCloses)) {
            throw new InvalidArgumentException("'first_act_closes' must be true or false.");
        }

        $acts = $satisfiedBy === RouteSatisfaction::ACT && $kind === null;
        if ($roleId !== null && (!$acts || $decision)) {
            throw RouteStepRefused::because(
                'Opinions are asked for at a stage where people review and pass it on. This stage decides, signs or only tells.',
                'opinions_not_here',
            );
        }
        if ($firstCloses && !$acts) {
            throw new InvalidArgumentException("'first_act_closes' only means something at a stage where people act.");
        }

        // WHIT-2133: working days to answer; null follows the workspace's setting.
        $answerDays = $step['answer_days'] ?? null;
        if ($answerDays !== null) {
            self::assertDays($answerDays, "'answer_days'");
            if ($satisfiedBy !== RouteSatisfaction::ACT || $kind === RouteStepKind::FINALISE) {
                throw new InvalidArgumentException("'answer_days' only means something at a stage that waits for somebody's answer.");
            }
        }

        return ['opinion_role_id' => $roleId, 'opinion_days' => (int) $days, 'first_act_closes' => $firstCloses, 'answer_days' => $answerDays === null ? null : (int) $answerDays];
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertDays(mixed $days, string $name = "'days'"): void
    {
        if (!is_int($days) || $days < 1 || $days > self::MAX_DAYS) {
            throw RouteStepRefused::because($name . ' must be a whole number from 1 to ' . self::MAX_DAYS . '.', 'days_out_of_range', ['limit' => self::MAX_DAYS]);
        }
    }

    /**
     * The options as a stored row or a declared step holds them.
     *
     * @param array<string, mixed> $row
     * @return OpinionOptions
     */
    public static function of(array $row): array
    {
        return [
            'opinion_role_id' => isset($row['opinion_role_id']) ? (int) $row['opinion_role_id'] : null,
            'opinion_days' => isset($row['opinion_days']) ? (int) $row['opinion_days'] : self::DEFAULT_DAYS,
            'first_act_closes' => DbBool::of($row['first_act_closes'] ?? false),
            'answer_days' => isset($row['answer_days']) ? (int) $row['answer_days'] : null,
        ];
    }

    /**
     * The options as query parameters.
     *
     * @param array<string, mixed> $step
     * @return array<string, int|null>
     */
    public static function bind(array $step): array
    {
        $options = self::of($step);

        return [
            ':opinion_role_id' => $options['opinion_role_id'],
            ':opinion_days' => $options['opinion_days'],
            // 1/0, never a PHP bool: `(string) false` is '' and PostgreSQL refuses it.
            ':first_act_closes' => $options['first_act_closes'] ? 1 : 0,
            ':answer_days' => $options['answer_days'],
        ];
    }

    /** What a person at such a step is told when they try to end it there. */
    public const PASS_ON = 'Pass it on to the next step, or send it back for changes. Somebody after this step decides.';

    /**
     * Whether a holder may end their part by acknowledging. At a stage where one
     * holder settles it for all, or that collects opinions, acknowledging would
     * finish the route with nobody deciding, so it is passed on or sent back.
     *
     * @param array<string, mixed> $step
     */
    public static function mayAcknowledge(array $step): bool
    {
        $options = self::of($step);

        return $options['opinion_role_id'] === null && !$options['first_act_closes'];
    }
}
