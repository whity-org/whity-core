<?php

declare(strict_types=1);

namespace Whity\Sdk\Learning;

/**
 * Core's learning in the workspace the call runs in (SDK 1.280, WHIT-1662,
 * design 57). From `$ctx->learning()`, after declaring
 * {@see \Whity\Sdk\Context\Service::LEARNING}.
 *
 * What a plugin may do, and what it may not:
 *  - list courses and their questions, drafts included;
 *  - add a question, or a new draft version of one, by its `uid`. It is
 *    marked as written by a plugin and waits for a person to approve and
 *    publish it: a published question never changes silently;
 *  - name a course's topics and skills, and tag a question with them by key;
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
     * stem, options (id, text, and a reason, which is optional), answer_key,
     * explanation, key_point, refs, difficulty and est_seconds.
     *
     * @param array<string, mixed> $draft
     *
     * @return array{item_id: int, version_id: int, version_no: int, created: bool}
     */
    public function saveDraft(int $courseId, string $uid, string $type, array $draft): array;

    /**
     * Adds or renames a topic group of a course (such as `chapter`) and its
     * values, by key (SDK 1.288). A value left out keeps its name; nothing is removed.
     * Keys are lower-case letters, digits, dashes or underscores.
     *
     * @param array<string, string>                                  $name   by language
     * @param list<array{key: string, name: array<string, string>}> $values
     */
    public function saveTopic(int $courseId, string $key, array $name, array $values): void;

    /**
     * Adds or renames a skill of a course, by key (SDK 1.288).
     *
     * @param array<string, string> $title by language
     */
    public function saveSkill(int $courseId, string $key, array $title): void;

    /**
     * Sets the topics and skills of the question with this `uid`, replacing
     * what it had. Every key must already be in the course (SDK 1.288).
     *
     * @param array<array-key, list<string>> $topics topic key => value keys; a key of digits arrives as a number
     * @param list<string>                   $skills skill keys
     */
    public function tag(int $courseId, string $uid, array $topics, array $skills): void;

    /** Enrols a contact of this workspace, in an optional group (a class or a year). */
    public function enrol(int $courseId, int $contactId, ?string $group = null): void;

    /** Ends an enrolment. The answers are kept for the workspace's keeping time. */
    public function endEnrolment(int $courseId, int $contactId): void;

    /**
     * A course's totals: `learners`, `shown` (false under five learners),
     * `overall`, `by_facet_value` and `by_skill`, each with `total` and
     * `correct` answers. A topic row names its group (`topic`), its value
     * (`key`) and the value's `name` by language; a skill row its `key` and
     * `name` (SDK 1.288).
     *
     * @return array{learners: int, shown: bool, overall: array{total: int, correct: int}, by_facet_value: list<array{id: int, topic: string, key: string, name: array<string, string>, total: int, correct: int}>, by_skill: list<array{id: int, key: string, name: array<string, string>, total: int, correct: int}>}
     */
    public function totals(int $courseId): array;
}
