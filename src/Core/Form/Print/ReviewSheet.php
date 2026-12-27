<?php

declare(strict_types=1);

namespace Whity\Core\Form\Print;

/**
 * The first page of an application somebody reviews on paper (WHIT-2156): what
 * their stage asks, with boxes to tick, lines to write on and a place to sign.
 * The application follows it, with room for notes after each section.
 *
 * The questions and the words of the choices are the ones on the screen, in the
 * same order, so what was written is quick to enter afterwards.
 *
 * Pure: everything it needs comes in through {@see build()}.
 *
 * @phpstan-type Sheet array{
 *   kind: string,
 *   stage: ?string,
 *   subject: string,
 *   reference: string,
 *   receivedAt: ?string,
 *   dueAt?: ?string,
 *   asker?: ?string,
 *   message?: ?string,
 *   person: string,
 *   inputs?: list<array{label: string, options: list<string>, long: bool}>,
 *   canAsk?: bool,
 *   canSendBack?: bool,
 *   returnsTo?: ?string,
 *   boxed?: bool,
 * }
 * @phpstan-type Question array{text: string, options: list<string>, lines: int, note?: ?string}
 */
final class ReviewSheet
{
    public const OPINION = 'opinion';
    public const REVIEW = 'review';
    public const DECISION = 'decision';

    private const NOTE_LINES = 3;
    private const CLIP = 300;
    private const PAGE = 176;
    private const FEWEST_LINES = 1;

    /**
     * @param Sheet $in
     * @return list<array<string, mixed>>
     */
    public function build(array $in, FormPrintLabels $t): array
    {
        $title = $t->get('reviewOnPaper');
        $blocks = [['type' => 'formTitle', 'title' => $title] + (($in['boxed'] ?? false) === true ? ['style' => 'boxed'] : [])];

        // The stage stands over the signature, which leaves a long title its room here.
        $facts = [['label' => $t->get('reviewApplication'), 'value' => self::clip($in['subject'])]];
        $facts[] = ['label' => $t->get('received'), 'value' => $t->date($in['receivedAt'])];
        if ($in['reference'] !== '') {
            $facts[] = ['label' => $t->get('reference'), 'value' => $in['reference']];
        }
        if (($in['dueAt'] ?? null) !== null) {
            $facts[] = ['label' => $t->get('reviewDue'), 'value' => $t->date($in['dueAt'])];
        }
        $facts = array_values(array_filter($facts, static fn (array $f): bool => $f['value'] !== ''));
        $blocks[] = ['type' => 'facts', 'items' => $facts];
        $blocks[] = ['type' => 'notice', 'text' => $t->get('reviewEnter')];
        $message = trim((string) ($in['message'] ?? ''));
        if ($message !== '') {
            $asker = trim((string) ($in['asker'] ?? ''));
            $blocks[] = ['type' => 'notice', 'text' => $message] + ($asker !== '' ? ['label' => $asker] : []);
        }

        $above = 7 * (int) ceil(mb_strlen($facts[0]['value'] ?? '') / (count($facts) > 2 ? 24 : 42))
            + ($message !== '' ? 17 + 7 * (int) ceil(mb_strlen($message) / 90) : 0);
        foreach (self::onePage($this->questions($in, $t), $above) as $i => $question) {
            $block = ['type' => 'question', 'number' => (string) ($i + 1), 'text' => $question['text'], 'keepTogether' => true];
            if ($question['options'] !== []) {
                $block['choices'] = ['items' => array_map(static fn (string $text): array => ['text' => $text], $question['options']), 'columns' => 1];
            }
            if ($question['lines'] > 0) {
                $block['answer'] = ['kind' => 'lines', 'lines' => $question['lines']];
            }
            if (($question['note'] ?? null) !== null) {
                $block += ['note' => $question['note'], 'notePosition' => 'afterText'];
            }
            $blocks[] = $block;
        }
        $blocks[] = ['type' => 'signByHand', 'signature' => $t->get('signHere'), 'date' => $t->get('date'), 'signers' => [
            ['role' => self::clip((string) $in['stage']) ?: $t->get('reviewReviewer')] + ($in['person'] !== '' ? ['name' => $in['person']] : []),
        ]];

        return $blocks;
    }

    /**
     * Room to write after each section of the application, and once at its end
     * when it has none.
     *
     * @param list<array<string, mixed>> $content
     * @return list<array<string, mixed>>
     */
    public function withNotes(array $content, FormPrintLabels $t): array
    {
        $notes = ['type' => 'question', 'text' => $t->get('reviewNotes'), 'answer' => ['kind' => 'lines', 'lines' => self::NOTE_LINES], 'keepTogether' => true];
        $out = [];
        $open = false;
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'formSection') {
                if ($open) {
                    $out[] = $notes;
                }
                // A section folded into one line has nothing to write about.
                $open = !isset($block['notApplicable']);
            }
            $out[] = $block;
        }
        if ($open || !in_array('formSection', array_column($content, 'type'), true)) {
            $out[] = $notes;
        }

        return $out;
    }

    /**
     * @param Sheet $in
     * @return list<Question>
     */
    private function questions(array $in, FormPrintLabels $t): array
    {
        if ($in['kind'] === self::OPINION) {
            return [
                ['text' => $t->get('reviewOverall'), 'options' => [$t->get('reviewGood'), $t->get('reviewChanges'), $t->get('reviewAgainst')], 'lines' => 0],
                ['text' => $t->get('reviewWhy'), 'options' => [], 'lines' => 7],
            ];
        }
        $inputs = array_map(static fn (array $input): array => [
            'text' => $input['label'],
            'options' => $input['options'],
            'lines' => $input['options'] !== [] ? 0 : ($input['long'] ? 3 : 1),
        ], $in['inputs'] ?? []);
        if ($in['kind'] === self::DECISION) {
            $back = trim((string) ($in['returnsTo'] ?? ''));

            return [
                ['text' => $t->get('reviewDecision'), 'options' => [
                    $t->get('reviewApprove'),
                    ...($back !== '' ? [$t->get('reviewReturn', ['who' => $back])] : []),
                    $t->get('reviewRefuse'),
                ], 'lines' => 0],
                ...$inputs,
                ['text' => $t->get($back !== '' ? 'reviewReasonOrQuestion' : 'reviewReason'), 'options' => [], 'lines' => 6, 'note' => $t->get('reviewReasonRead')],
            ];
        }
        $sendsBack = ($in['canSendBack'] ?? false) === true;

        return [
            ['text' => $t->get('reviewNow'), 'options' => [
                ...($sendsBack ? [$t->get('reviewSendBack')] : []),
                ...(($in['canAsk'] ?? false) === true ? [$t->get('reviewAsk')] : []),
                $t->get('reviewPassOn'),
            ], 'lines' => 0],
            ...($sendsBack ? [['text' => $t->get('reviewToChange'), 'options' => [], 'lines' => 5]] : []),
            ...$inputs,
            ['text' => $t->get('reviewSummary'), 'options' => [], 'lines' => 3],
        ];
    }

    /**
     * Fewer lines to write on, the longest answers first, until the sheet and its
     * signature fit one page. The sizes are measured, in tenths of a writing line.
     *
     * @param list<Question> $questions
     * @return list<Question>
     */
    private static function onePage(array $questions, int $above): array
    {
        $height = $above;
        foreach ($questions as $question) {
            $height += 18 + 9 * count($question['options']) + 10 * $question['lines'] + (($question['note'] ?? null) !== null ? 6 : 0);
        }
        for (; $height > self::PAGE; $height -= 10) {
            $at = null;
            foreach ($questions as $i => $question) {
                // The last of the longest: what is asked first keeps its room.
                if ($question['lines'] > self::FEWEST_LINES && ($at === null || $question['lines'] >= $questions[$at]['lines'])) {
                    $at = $i;
                }
            }
            if ($at === null) {
                break;
            }
            $shorter = $questions[$at];
            $shorter['lines']--;
            $questions = array_values(array_replace($questions, [$at => $shorter]));
        }

        return $questions;
    }

    private static function clip(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > self::CLIP ? rtrim(mb_substr($text, 0, self::CLIP - 1)) . '…' : $text;
    }
}
