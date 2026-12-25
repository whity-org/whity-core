<?php

declare(strict_types=1);

namespace Whity\Sdk\Learning;

/**
 * Core's learning in the workspace the call runs in (SDK 1.272, WHIT-1662,
 * design 57). From `$ctx->learning()`, after declaring
 * {@see \Whity\Sdk\Context\Service::LEARNING}.
 *
 * What a plugin may do, and what it may not:
 *  - list courses and their questions, drafts included;
 *  - add a question, or a new draft version of one, by its `uid`. It is
 *    marked as written by a plugin and waits for a person to approve and
 *    publish it: a published question never changes silently;
 *  - enrol a contact in a course, and end an enrolment;
 *  - read a course's totals by topic and skill. Never a learner's own
 *    results, and nothing at all for a group of fewer than five learners.
 *
 * Every text is given by language: `['en' => '…', 'ar' => '…']`.
 * Refusals throw {@see LearningRefused}.
 */
interface WorkspaceLearning
{
    /** @return list<array{id: int, handle: string, title: array<string, string>, status: string}> */
    public function courses(): array;

    /**
     * The course's questions with their newest version and the one learners
     * get. `$status` is draft, in_review, approved, published or retired.
     *
     * @return list<array<string, mixed>>
     */
    public function items(int $courseId, ?string $status = null): array;

    /**
     * Adds a question, or a new draft of the one with this `uid`.
     * `$type` is mcq_single, mcq_multi, true_false or numeric. `$draft` holds
     * stem, options (id, text, reason), answer_key, explanation, key_point,
     * refs, difficulty and est_seconds; every choice needs a reason.
     *
     * @param array<string, mixed> $draft
     *
     * @return array{item_id: int, version_id: int, version_no: int, created: bool}
     */
    public function saveDraft(int $courseId, string $uid, string $type, array $draft): array;

    /** Enrols a contact of this workspace, in an optional group (a class or a year). */
    public function enrol(int $courseId, int $contactId, ?string $group = null): void;

    /** Ends an enrolment. The answers are kept for the workspace's keeping time. */
    public function endEnrolment(int $courseId, int $contactId): void;

    /**
     * A course's totals: `learners`, `shown` (false under five learners),
     * `overall`, `by_facet_value` and `by_skill`, each with `total` and
     * `correct` answers.
     *
     * @return array{learners: int, shown: bool, overall: array{total: int, correct: int}, by_facet_value: list<array<string, int>>, by_skill: list<array<string, int>>}
     */
    public function totals(int $courseId): array;
}
