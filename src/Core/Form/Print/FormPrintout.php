<?php

declare(strict_types=1);

namespace Whity\Core\Form\Print;

use Whity\Core\Document\Theme\OfficialFrame;
use Whity\Core\Form\FieldType;
use Whity\Core\Form\FormFieldRepository;

/**
 * A form response as Whity Render's flowing payload: the automatic layout of
 * design 3.4 (FP.1, FP.3; `DocFormPrintout`). Any form prints from its own
 * sections and questions, with no template, in the workspace theme's `form`
 * options ({@see \Whity\Core\Document\Theme\FormPrintStyle}).
 *
 * The page, top to bottom: the letterhead and the form's title and byline;
 * the decision line carrying the office details (or the office strip); the
 * form's description as a notice; each section with its questions; the
 * signatures; the questions the office answers ("For official use"); the
 * decision block with the verification QR and the approvals, with the people
 * a step left out listed as "Not counted". From page 2 a running header
 * replaces the letterhead; the footer carries the reference, "Page x of y",
 * the client's marks and, as an option, a small QR.
 *
 * Every word is decided here and the render service only draws, so a stored
 * response prints the same way every time its inputs are the same.
 *
 * Pure: everything it needs comes in through {@see build()}.
 */
final class FormPrintout
{
    /** FP.3: more options than this always print the chosen only. */
    public const ALL_OPTIONS_MAX = 8;
    /** A run of this many Yes / No / N/A questions prints as one list. */
    /**
     * Whity Render's line between a short answer (one unit with its question)
     * and a long one that flows (render-service/src/flow/form.js renderQuestion).
     */
    public const LONG_ANSWER_CHARS = 600;
    private const YES_NO_RUN = 3;
    private const NA_WORDS = ['na', 'n/a', 'n.a.', 'not applicable', 'not_applicable', 'لا ينطبق'];
    private const YES_WORDS = ['yes', 'نعم', 'true'];
    private const NO_WORDS = ['no', 'لا', 'false'];

    private FormPrintLabels $t;
    /** Attachments numbered through one printout (WHIT-1164). The paper layout shares the count. */
    public int $attachments = 0;
    /** The questions carry numbers of their own ("1.3a"), so one without a number has none. */
    public bool $ownNumbers = false;
    /** @var array<string, mixed> */
    private array $style;
    /** @var callable(string, int): ?string */
    private $names;

    /**
     * @param array{
     *   lang: string,
     *   style: array<string, mixed>,
     *   theme?: array<string, mixed>,
     *   workspace: array{name: string, lines?: list<string>, logo?: ?string, nameAr?: ?string, linesAr?: list<string>},
     *   form: array{title: mixed, description?: mixed, sections?: list<array<string, mixed>>, fields: list<array<string, mixed>>},
     *   answers: array<string, mixed>,
     *   office?: list<array{label: mixed, value: string, by?: ?string, at?: ?string, stage?: string}>,
     *   submission: array{reference?: ?string, submittedAt?: ?string, submittedBy?: ?string},
     *   decision?: ?array{status: string, word?: string, decidedAt?: ?string, approvals?: list<array{name: string, role?: ?string, at?: ?string}>, notCounted?: list<array{name: string, question?: ?string}>},
     *   verify?: ?array{url: string, reference?: ?string},
     *   link?: ?string,
     *   stages?: list<array<string, mixed>>,
     *   marks?: list<array{src: string, alt?: string}>,
     *   names?: callable(string, int): ?string,
     *   timezone?: ?string,
     *   arabicMonths?: ?\Whity\Sdk\I18n\ArabicMonths,
     *   certificate?: ?array<string, mixed>,
     *   certificateStyle?: array<string, mixed>,
     *   preview?: bool,
     *   expectedReference?: ?string,
     * } $in `certificate`: the route's certificate options; when given and the
     *        response is approved, a certificate page prints in front
     *        ({@see ApprovalCertificate}); `link`: where the small QR points when
     *        there is no verification code; `stages`: the route's stages that ask
     *        for values, for the paper layout ({@see PaperFormLayout});
     *        `preview`: the certificate alone, before anybody approved;
     *        `expectedReference`: the reference approving now would give, for a preview
     * @return array<string, mixed>
     */
    public function build(array $in): array
    {
        $this->t = new FormPrintLabels($in['lang'], $in['timezone'] ?? null, $in['arabicMonths'] ?? null);
        $this->attachments = 0;
        $this->style = $in['style'];
        $this->names = $in['names'] ?? static fn (string $type, int $id): ?string => null;
        $t = $this->t;

        $title = $t->pick($in['form']['title']) ?: 'Form';
        $reference = trim((string) ($in['submission']['reference'] ?? ''));
        $workspace = $in['workspace'];
        $decision = $in['decision'] ?? null;
        $verify = $in['verify'] ?? null;

        $paper = $this->style['questions'] === 'paper';
        // The official header prints on every page, so page 1 has no letterhead.
        $content = $this->style['header'] === 'official' ? [] : [$this->letterhead($workspace)];
        $byline = ($in['submission']['submittedBy'] ?? '') !== ''
            ? $t->get('submittedBy', ['workspace' => $workspace['name'], 'name' => (string) $in['submission']['submittedBy'], 'date' => $t->date($in['submission']['submittedAt'] ?? null)])
            : $t->get('submittedAnon', ['workspace' => $workspace['name'], 'date' => $t->date($in['submission']['submittedAt'] ?? null)]);
        $boxed = $this->style['titleStyle'] === 'boxed';
        $content[] = $boxed ? ['type' => 'formTitle', 'title' => $title, 'style' => 'boxed'] : ['type' => 'formTitle', 'title' => $title, 'byline' => $byline];
        // WHIT-2158: the paper form itself, cell by cell, when the theme has it.
        $template = $paper && is_array($this->style['layout'] ?? null) ? $this->style['layout'] : null;

        $atTop = in_array($this->style['decision'], ['topAndEnd', 'top'], true);
        // The full block is the certificate: only once there is a decision.
        $decided = $decision !== null && in_array($decision['status'], ['approved', 'conditional', 'rejected'], true);
        $atEnd = $decided && in_array($this->style['decision'], ['topAndEnd', 'end'], true);
        $office = $this->officeItems($reference, $in['submission']['submittedAt'] ?? null, $decision);
        if ($template !== null) {
            array_push($content, ...(new PaperTemplate($this, $t))->build($template, $in['form']['fields'], $in['answers'], $in['stages'] ?? [], $decision, $reference, $in['submission']['submittedAt'] ?? null));
        } elseif ($this->style['officeDetails'] === 'box') {
            $content[] = $this->officeBox($reference, $in['submission']['submittedAt'] ?? null, $decision);
        } elseif ($this->style['officeDetails'] === 'strip') {
            $content[] = ['type' => 'officeStrip', 'title' => $t->get('officeStrip'), 'items' => array_slice($office, 0, 4)];
            if ($atTop && $decision !== null) {
                $content[] = $this->decisionLine($decision, [], $atEnd);
            }
        } elseif ($atTop || !$decided) {
            $content[] = $this->decisionLine($decision, array_values(array_filter($office, static fn (array $i): bool => !isset($i['status']))), $atEnd);
        }

        $description = $t->pick($in['form']['description'] ?? null);
        // A paper form has no such notice; its guidance is in its questions.
        if ($description !== '' && !$paper) {
            $content[] = ['type' => 'notice', 'text' => mb_substr($description, 0, 2000)];
        }

        $fields = array_values(array_filter(array_map($this->asPrinted(...), $in['form']['fields'])));
        if ($template !== null) {
            // What was answered and has no place on the paper prints after it.
            $placed = PaperTemplate::placed($template);
            $fields = array_values(array_filter($fields, fn (array $f): bool => !in_array($f['field_key'], $placed, true) && !$this->isBlank($in['answers'][(string) $f['field_key']] ?? null)));
        }
        $this->ownNumbers = array_filter($fields, fn (array $f): bool => self::numbered($t->pick($f['label'] ?? null))[0] !== null) !== [];
        $sections = $template === null ? $this->sections($in['form']['sections'] ?? [], $fields)
            : ($fields === [] ? [] : [['key' => null, 'title' => $t->get('moreAnswers'), 'description' => '', 'fields' => $fields]]);
        if ($paper) {
            $sections = $this->joined($sections);
        }
        $number = 0;
        $titled = count(array_filter($sections, static fn (array $s): bool => $s['title'] !== ''));
        foreach ($sections as $section) {
            if ($section['fields'] === [] && $section['title'] === '') {
                continue;
            }
            if ($template !== null) {
                $content[] = $this->sectionHeading('', $section['title'], null);
                (new PaperFormLayout($this, $t, $this->style))->section($content, $section['fields'], $in['answers'], '');
                continue;
            }
            $number += $section['title'] !== '' ? 1 : 0;
            $this->section($content, $section, $section['fields'], $in['answers'], $number, $titled);
        }
        if ($paper && $template === null) {
            (new PaperFormLayout($this, $t, $this->style))->end($content, $in['stages'] ?? []);
        } elseif (!$paper && ($in['office'] ?? []) !== []) {
            $this->officialUse($content, $in['office']);
        }
        if ($boxed && !$paper) {
            $content[] = ['type' => 'formNote', 'text' => rtrim($byline, '.') . ($reference !== '' ? ' · ' . $t->get('referenceIs', ['reference' => $reference]) : '')];
        }
        if ($atEnd && !$paper) {
            if ($this->style['decision'] !== 'top') {
                $content[] = ['type' => 'pageBreak'];
            }
            $content[] = $this->sectionHeading('✓', $t->get('committeeDecision'), null);
            $content[] = $this->decisionBlock($decision, $reference, $title, $in['submission'], $verify);
            $content[] = $this->approvals($decision);
        }

        $cover = [];
        $framed = OfficialFrame::applies($this->style);
        $preview = ($in['preview'] ?? false) === true;
        $expected = $preview && $reference === '' ? (string) ($in['expectedReference'] ?? '') : '';
        $placeholder = $expected !== '' ? $t->get('referenceExpected', ['reference' => $expected]) : $t->get('referencePreview');
        if (is_array($in['certificate'] ?? null) && $decision !== null) {
            $crest = ($in['certificateStyle'] ?? $this->style)['logo']['src'] ?? $workspace['logo'] ?? null;
            $cover = (new ApprovalCertificate())->build([
                'config' => $in['certificate'],
                'workspace' => ($in['certificate']['layout'] ?? null) === 'formal' ? ['logo' => $crest] + $workspace : $workspace,
                'formTitle' => $title,
                'fields' => $in['form']['fields'],
                'answers' => $in['answers'],
                'reference' => $reference === '' && $preview ? $placeholder : $reference,
                'submittedBy' => $in['submission']['submittedBy'] ?? null,
                'decision' => $decision,
                'verify' => $verify,
                'frame' => $framed,
                'boxed' => $boxed,
            ], $t, fn (array $field, mixed $answer): string => $this->line($field, $answer));
        }
        // The formal certificate is a page of its own, without the frame.
        $formal = ($cover[0]['type'] ?? '') === 'certificate';
        if ($preview) {
            // Its own pages, not a cover: one too long for a page still shows.
            $payload = $this->page([['type' => 'notice', 'text' => $t->get($expected !== '' ? 'previewOnlyExpected' : 'previewOnly')], ...$cover], $title, '', $workspace, $in['theme'] ?? [], [], null);
            $payload['header'] = [];
            $payload['footer'] = [];
            if ($formal) {
                $payload['page']['margin'] = ApprovalCertificate::FORMAL_MARGIN + $payload['page']['margin'];
            } elseif ($framed) {
                $own = $in['certificateStyle'] ?? ['control' => [], 'stamp' => null] + $this->style;
                $payload['header'] = OfficialFrame::header($own, $workspace, $t);
                $payload['footer'] = OfficialFrame::footer(['marks' => $in['marks'] ?? []] + $own, $t);
                $payload['theme'] = ($payload['theme'] ?? []) + ['grid' => true];
            }

            return $payload;
        }
        if ($cover !== []) {
            // The certificate is a cover: unnumbered, and the printout after it
            // numbers and heads its pages exactly as it would on its own.
            $content = [...$cover, ['type' => 'pageBreak'], ...$content];
        }

        $payload = $this->page($content, $title, $reference, $workspace, $in['theme'] ?? [], $in['marks'] ?? [], $verify, $in['link'] ?? null);
        if ($cover !== []) {
            $payload['coverPages'] = 1;
            if ($formal) {
                $payload['coverMargin'] = ApprovalCertificate::FORMAL_MARGIN;
            } elseif ($framed) {
                // The frame on the certificate as well, with its own control
                // lines and stamp, never the form's. Its code is on the page.
                $own = $in['certificateStyle'] ?? ['control' => [], 'stamp' => null] + $this->style;
                $payload['coverHeader'] = OfficialFrame::header($own, $workspace, $t);
                $payload['coverFooter'] = OfficialFrame::footer(['marks' => $in['marks'] ?? []] + $own, $t);
                $payload['theme'] = ($payload['theme'] ?? []) + ['grid' => true];
            } elseif ($payload['page']['margin']['bottomMm'] !== 22) {
                // No bands on the certificate, so it keeps its own margins.
                $payload['coverMargin'] = ['topMm' => 22, 'bottomMm' => 22];
            }
        }

        return $payload;
    }

    /**
     * An answer as one line, for the certificate: the words the printout
     * would print for it, a table's rows joined, N/A rows left out.
     *
     * @param array<string, mixed> $field
     */
    private function line(array $field, mixed $answer): string
    {
        if ($this->isBlank($answer)) {
            return '';
        }
        $block = [];
        $out = $this->answer($field, $answer, $block);
        if (($out['kind'] ?? '') === 'empty' || ($out['paragraphs'] ?? null) === [$this->t->get('notAnswered')]) {
            return '';
        }

        return match ($out['kind'] ?? '') {
            'text' => implode(' ', array_map('strval', $out['paragraphs'] ?? [])),
            'yesNo' => (string) ($out['word'] ?? ''),
            'choices' => implode(', ', array_map(static fn (array $o): string => (string) $o['text'], array_filter($out['options'] ?? [], static fn (array $o): bool => $o['chosen'] === true))),
            'table' => implode('; ', array_filter(array_map(
                fn (array $row): string => implode(', ', array_filter(array_map('strval', $row), fn (string $c): bool => trim($c) !== '' && !in_array(mb_strtolower(trim($c)), self::NA_WORDS, true))),
                $out['rows'] ?? [],
            ), static fn (string $r): bool => $r !== '')),
            default => '',
        };
    }

    /* --------------------------------------------------------------- page */

    /**
     * @param list<array<mixed>> $content
     * @param array<string, mixed> $workspace
     * @param array<string, mixed> $theme
     * @param list<array{src: string, alt?: string}> $marks
     * @param array{url: string, reference?: ?string}|null $verify
     * @return array<string, mixed>
     */
    private function page(array $content, string $title, string $reference, array $workspace, array $theme, array $marks, ?array $verify, ?string $link = null): array
    {
        $footer = $this->style['footer'];
        $pageOf = $this->t->lang === 'ar' ? 'صفحة {{page}} من {{pages}}' : 'Page {{page}} of {{pages}}';
        $end = [];
        if ($footer['marks'] && $marks !== []) {
            $end['marks'] = array_map(static fn (array $m): array => ['image' => ['src' => $m['src'], 'alt' => (string) ($m['alt'] ?? '')]], array_slice($marks, 0, 3));
        }
        // The verification code once there is one, else a link to the response
        // for the people who may read it (WHIT-1708).
        $qr = $footer['qrEveryPage'] ? ($verify['url'] ?? $link) : null;
        if ($qr !== null && $qr !== '') {
            $end['qr'] = ['value' => $qr];
        }
        $start = $footer['reference'] && $reference !== '' ? $reference . '   ' . $pageOf : $pageOf;
        // The name at the start, the form's title in the middle, the reference at
        // the end: three short lines, so none of them wraps (WHIT-1164).
        $header = ['start' => ['text' => $workspace['name']], 'center' => $title, 'end' => $reference, 'fromPage' => 2];
        if (($workspace['logo'] ?? null) !== null) {
            $header['start']['image'] = ['src' => $workspace['logo'], 'alt' => $workspace['name'], 'heightMm' => 7];
        }

        $officialHeader = $this->style['header'] === 'official';
        $officialFooter = $officialHeader || $this->style['control'] !== [] || $this->style['stamp'] !== null;
        if ($officialHeader) {
            $header = OfficialFrame::header($this->style, $workspace, $this->t);
        }
        $running = ['start' => $this->style['pageNumbers'] === 'short' ? str_replace($pageOf, '{{page}}-{{pages}}', $start) : $start] + ($end !== [] ? ['end' => $end] : []);
        if ($officialFooter) {
            $running = OfficialFrame::footer(['marks' => $marks] + $this->style, $this->t, $qr !== null && $qr !== ''
                ? ['value' => $qr, 'caption' => $this->t->get($verify !== null ? 'scanToVerify' : 'scanToOpen')]
                : null);
        }
        $side = $this->style['questions'] === 'paper' ? 20 : 16;

        $payload = [
            'title' => $title,
            'direction' => $this->t->lang === 'ar' ? 'rtl' : 'ltr',
            'lang' => $this->t->lang,
            // FP: A4 at 16 mm; the bottom margin holds the footer and its marks.
            'page' => ['widthMm' => 210, 'heightMm' => 297, 'margin' => ['topMm' => $officialHeader ? 40 : 22, 'rightMm' => $side, 'bottomMm' => $officialFooter ? 34 : 22, 'leftMm' => $side]],
            'content' => $content,
            'header' => $header,
            'footer' => $running,
        ];
        $accent = $theme['accent'] ?? null;
        if (is_string($accent) && preg_match('/^#[0-9A-Fa-f]{6}$/', $accent) === 1) {
            $payload['theme'] = ['accent' => $accent];
        }
        if (($theme['titleFace'] ?? null) === 'noto') {
            $payload['theme'] = ($payload['theme'] ?? []) + ['titleFace' => 'noto'];
        }
        if (($theme['largePrint'] ?? false) === true) {
            $payload['theme'] = ($payload['theme'] ?? []) + ['largePrint' => true];
        }
        // WHIT-1708: sent only when set, so an older Whity Render keeps
        // printing every theme that uses none of them.
        $paper = OfficialFrame::theme($this->style);
        if ($paper !== []) {
            $payload['theme'] = ($payload['theme'] ?? []) + $paper;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $workspace
     * @return array<string, mixed>
     */
    private function letterhead(array $workspace): array
    {
        $start = ['name' => (string) $workspace['name']];
        if (($workspace['logo'] ?? null) !== null) {
            $start['image'] = ['src' => $workspace['logo'], 'alt' => (string) $workspace['name'], 'heightMm' => 15];
        }
        $lines = array_values(array_filter(array_map('strval', $workspace['lines'] ?? []), static fn (string $l): bool => trim($l) !== ''));
        $header = $this->style['header'];
        if ($header === 'bilingual' && trim((string) ($workspace['nameAr'] ?? '')) !== '') {
            return [
                'type' => 'letterhead', 'layout' => 'bilingual',
                'start' => $start + ['lines' => array_slice($lines, 0, 2)],
                'alt' => ['name' => (string) $workspace['nameAr'], 'lines' => array_slice(array_values($workspace['linesAr'] ?? []), 0, 2)],
            ];
        }
        if ($header === 'centred' || $header === 'bilingual') {
            return ['type' => 'letterhead', 'layout' => 'centred', 'start' => $start + ['lines' => [implode(' · ', array_slice($lines, 0, 3))]]];
        }

        return ['type' => 'letterhead', 'start' => $start, 'end' => ['lines' => $lines === [] ? [] : [implode(' · ', array_slice($lines, 0, 3))]]];
    }

    /**
     * "Office use only" (WHIT-1708): the date received and the approval number,
     * empty until there is one; any other outcome is said in a line of its own.
     *
     * @param array<string, mixed>|null $decision
     * @return array<string, mixed>
     */
    private function officeBox(string $reference, ?string $receivedAt, ?array $decision): array
    {
        $t = $this->t;
        $status = $decision['status'] ?? 'waiting';
        $approved = in_array($status, ['approved', 'conditional'], true);
        $rows = [
            ['label' => $t->get('dateReceived'), 'value' => $t->date($receivedAt)],
            ['label' => $t->pick($this->style['approvalLabel']) ?: $t->get('approvalNumber'), 'hint' => $t->get('filledOnApproval'), 'value' => $approved ? $reference : ''],
        ];
        // A paper form says it in the committee's own table.
        if ($decision !== null && !in_array($status, ['approved', 'waiting'], true) && $this->style['questions'] !== 'paper') {
            $rows[] = ['label' => $t->get('decision'), 'value' => (string) ($decision['word'] ?? $this->statusWord($status))];
        }

        return ['type' => 'officeBox', 'committee' => $t->pick($this->style['committee']), 'label' => $t->get('officeOnly'), 'rows' => $rows];
    }

    /* ------------------------------------------------------------ decision */

    /**
     * The office details (FP.3): reference, received and, once decided, the decision and its date.
     *
     * @param array<string, mixed>|null $decision
     * @return list<array<string, mixed>>
     */
    private function officeItems(string $reference, ?string $receivedAt, ?array $decision): array
    {
        $t = $this->t;
        $items = [];
        if ($reference !== '') {
            $items[] = ['label' => $t->get('reference'), 'value' => $reference, 'mono' => true];
        }
        $items[] = ['label' => $t->get('received'), 'value' => $t->date($receivedAt)];
        if ($decision !== null) {
            $items[] = ['label' => $t->get('decision'), 'value' => ($decision['word'] ?? $this->statusWord($decision['status'])), 'status' => $this->status($decision['status'])];
            if (($decision['decidedAt'] ?? null) !== null) {
                $items[] = ['label' => $t->get('decided'), 'value' => $t->date($decision['decidedAt'])];
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed>|null $decision
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function decisionLine(?array $decision, array $items, bool $pointToEnd): array
    {
        $status = $decision === null ? 'waiting' : $this->status($decision['status']);
        $word = $decision === null ? $this->t->get('received') : ($decision['word'] ?? $this->statusWord($decision['status']));
        if ($decision === null) {
            $items = array_values(array_filter($items, fn (array $i): bool => $i['label'] !== $this->t->get('received')));
        }
        $line = ['type' => 'decisionLine', 'status' => $status, 'word' => $word, 'items' => array_map(
            static fn (array $i): array => array_intersect_key($i, ['label' => 1, 'value' => 1, 'mono' => 1]),
            array_slice($items, 0, 8),
        )];
        if ($pointToEnd) {
            $line['note'] = $this->t->get('fullDecision');
        }

        return $line;
    }

    /**
     * @param array<string, mixed> $decision
     * @param array<string, mixed> $submission
     * @param array{url: string, reference?: ?string}|null $verify
     * @return array<string, mixed>
     */
    private function decisionBlock(array $decision, string $reference, string $title, array $submission, ?array $verify): array
    {
        $t = $this->t;
        $rows = [];
        if ($reference !== '') {
            $rows[] = ['label' => $t->get('reference'), 'value' => $reference, 'mono' => true];
        }
        $rows[] = ['label' => $t->get('project'), 'value' => $title];
        if (($submission['submittedBy'] ?? '') !== '') {
            $rows[] = ['label' => $t->get('applicant'), 'value' => (string) $submission['submittedBy']];
        }
        if (($decision['decidedAt'] ?? null) !== null) {
            $rows[] = ['label' => $t->get('decided'), 'value' => $t->date($decision['decidedAt'])];
        }
        // FP.5: conditions always print, even "None".
        $rows[] = ['label' => $t->get('conditions'), 'value' => trim((string) ($decision['conditions'] ?? '')) ?: $t->get('none')];
        $block = ['type' => 'decisionBlock', 'status' => $this->status($decision['status']), 'word' => ($decision['word'] ?? $this->statusWord($decision['status'])), 'rows' => $rows];
        if ($verify !== null) {
            $block['qr'] = ['value' => $verify['url'], 'caption' => $t->get('scanToVerify')];
            if (($verify['reference'] ?? '') !== '') {
                $block['qr']['reference'] = (string) $verify['reference'];
            }
        }

        return $block;
    }

    /**
     * FP.6: one row per approver; supervisors left out are named under it.
     *
     * @param array<string, mixed> $decision
     * @return array<string, mixed>
     */
    private function approvals(array $decision): array
    {
        $t = $this->t;
        $cards = $this->style['approvals'] === 'cards';
        $rows = [];
        foreach (array_slice($decision['approvals'] ?? [], 0, 40) as $a) {
            $rows[] = array_filter([
                'status' => 'approved',
                'word' => $cards ? $t->get('approvedInWhity') : $t->get('approvedWord'),
                'name' => (string) $a['name'],
                'role' => isset($a['role']) && $a['role'] !== '' ? (string) $a['role'] : null,
                'at' => $t->date($a['at'] ?? null, true) ?: null,
            ], static fn ($v): bool => $v !== null);
        }
        $block = ['type' => 'approvals', 'title' => $t->get('approvals'), 'rows' => $rows];
        if ($cards) {
            $block['style'] = 'cards';
        }
        $left = $decision['notCounted'] ?? [];
        if ($left !== []) {
            $names = array_map(fn (array $p): string => ($p['question'] ?? '') !== ''
                ? $t->get('namedAs', ['name' => $p['name'], 'question' => $p['question']])
                : (string) $p['name'], $left);
            $block['notCounted'] = $t->get('notCounted', ['names' => implode($t->lang === 'ar' ? '؛ ' : '; ', $names)]);
        }

        return $block;
    }

    private function status(string $status): string
    {
        return match ($status) {
            'approved' => 'approved',
            'conditional' => 'conditional',
            'rejected' => 'rejected',
            'revisions' => 'revisions',
            // The render service knows no "withdrawn" mark; it reads as declined.
            'withdrawn' => 'declined',
            default => 'waiting',
        };
    }

    private function statusWord(string $status): string
    {
        return $this->t->get(match ($status) {
            'approved' => 'approved',
            'conditional' => 'conditional',
            'rejected' => 'rejected',
            'revisions' => 'revisions',
            'withdrawn' => 'withdrawn',
            default => 'waiting',
        });
    }

    /* ------------------------------------------------------------ sections */

    /**
     * The form's sections in order, each with its questions; questions in no
     * section come first, under no heading.
     *
     * @param list<array<string, mixed>> $sections
     * @param list<array<string, mixed>> $fields
     * @return list<array{key: ?string, title: string, description: string, fields: list<array<string, mixed>>}>
     */
    private function sections(array $sections, array $fields): array
    {
        $byKey = [];
        foreach ($fields as $field) {
            $byKey[(string) ($field['section_key'] ?? '')][] = $field;
        }
        $out = [];
        $known = [];
        foreach ($sections as $section) {
            $key = (string) ($section['key'] ?? '');
            $known[$key] = true;
            $out[] = [
                'key' => $key,
                // A section with no title prints its key as words ("project_details": "Project details").
                'title' => $this->t->pick($section['title'] ?? null) ?: self::humanise($key),
                'description' => $this->t->pick($section['description'] ?? null),
                'fields' => $byKey[$key] ?? [],
            ];
        }
        $loose = [];
        foreach ($byKey as $key => $list) {
            if (!isset($known[(string) $key])) {
                array_push($loose, ...$list);
            }
        }
        if ($loose !== []) {
            array_unshift($out, ['key' => null, 'title' => '', 'description' => '', 'fields' => $loose]);
        }

        return $out;
    }

    /**
     * @param array{label: string, summary?: string}|null $na
     * @return array<string, mixed>
     */
    private function sectionHeading(string $number, string $title, ?int $total, ?string $note = null, ?array $na = null): array
    {
        $style = $this->style['sectionStyle'];
        $block = ['type' => 'formSection', 'style' => $style, 'number' => $number, 'title' => $title];
        if ($style === 'capitals') {
            // "SECTION 1: PROJECT DETAILS"; a title that says so itself stays.
            $line = ctype_digit($number) && preg_match('/^\s*(section|القسم)\b/iu', $title) !== 1 ? $this->t->get('sectionN', ['n' => $number, 'title' => $title]) : $title;
            $block['title'] = mb_strtoupper($line);
        }
        if (ctype_digit($number) && $total !== null && $total >= (int) $number) {
            $of = $this->t->lang === 'ar' ? 'القسم %s من %s' : 'Section %s of %s';
            $block['eyebrow'] = $style === 'tab'
                ? ($this->t->lang === 'ar' ? 'القسم ' . $number : 'Section ' . $number)
                : sprintf($of, str_pad($number, 2, '0', STR_PAD_LEFT), str_pad((string) $total, 2, '0', STR_PAD_LEFT));
            if ($style === 'rail' && $total <= 30) {
                $block['rail'] = ['current' => (int) $number, 'total' => $total];
            }
        }
        if ($note !== null && $note !== '') {
            $block['note'] = mb_substr($note, 0, 600);
        }
        if ($na !== null) {
            $block['notApplicable'] = $na;
        }

        return $block;
    }

    /**
     * @param list<array<mixed>> $content
     * @param array{key: ?string, title: string, description: string, fields: list<array<string, mixed>>} $section
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     */
    private function section(array &$content, array $section, array $fields, array $answers, int $number, int $total): void
    {
        $t = $this->t;
        $empty = $this->style['empty'];
        $paper = $this->style['questions'] === 'paper' ? new PaperFormLayout($this, $t, $this->style) : null;
        // A question a condition hid and nobody answered was never asked. A
        // paper form that prints everything still shows it, with an empty cell.
        $fields = $paper !== null && $empty === 'printAll'
            ? $fields
            : array_values(array_filter($fields, fn (array $f): bool => ($f['visible_when'] ?? null) === null || !$this->isBlank($answers[(string) $f['field_key']] ?? null)));

        // FP.9: a section whose every answered question says N/A (the rest left
        // empty, as their "if yes, …" follow-ups are) prints as one line.
        $answered = array_values(array_filter($fields, fn (array $f): bool => !$this->isBlank($answers[(string) $f['field_key']] ?? null)));
        $allNa = $answered !== [] && array_filter($answered, fn (array $f): bool => !$this->isNa($f, $answers[(string) $f['field_key']] ?? null)) === [];
        if ($allNa && $empty !== 'printAll') {
            if ($empty === 'hide') {
                return;
            }
            $names = array_map(fn (array $f): string => self::numbered($t->pick($f['label'] ?? null))[1], array_slice($answered, 0, 6));
            $content[] = $this->sectionHeading((string) $number, $section['title'], $total, null, [
                'label' => $t->get('notApplicable'),
                'summary' => mb_substr($t->get('allNa', ['n' => count($answered), 'names' => implode(', ', $names) . (count($answered) > 6 ? '…' : '')]), 0, 600),
            ]);

            return;
        }

        if ($section['title'] !== '') {
            $content[] = $this->sectionHeading((string) $number, $section['title'], $total, $section['description']);
        }
        $prefix = $section['title'] !== '' ? $number . '.' : '';
        if ($paper !== null) {
            $paper->section($content, $fields, $answers, $prefix);

            return;
        }
        $q = 0;
        /** @var list<array{block: array<string, mixed>, key: string, text: string, value: string, word: string}> $run */
        $run = [];
        /** @param array{number: string, text: string}|null $heading */
        $flush = function (?array $heading = null) use (&$run, &$content): void {
            if (count($run) >= self::YES_NO_RUN || ($run !== [] && ($this->style['yesNo'] === 'threeColumns' || $heading !== null))) {
                $content[] = $this->yesNoRows($run, $heading);
            } else {
                foreach ($run as $item) {
                    $content[] = $item['block'];
                }
            }
            $run = [];
        };
        // Questions sharing a print group (validation.printGroup) print together.
        $units = [];
        foreach ($fields as $field) {
            $group = $this->printGroup($field);
            $last = count($units) - 1;
            if ($group !== null && $last >= 0 && ($units[$last]['group'] ?? null) === $group) {
                $units[$last]['fields'][] = $field;
                continue;
            }
            $units[] = ['group' => $group, 'fields' => [$field]];
        }
        foreach ($units as $unit) {
            if ($unit['group'] !== null && count($unit['fields']) > 1) {
                $flush();
                $this->group($content, $unit['group'], $unit['fields'], $answers, $prefix, $q, $flush, $run);
                continue;
            }
            $field = $unit['fields'][0];
            $answer = $answers[(string) $field['field_key']] ?? null;
            if (($field['field_type'] ?? '') === FieldType::SIGNATURE) {
                $flush();
                // An optional signature slot nobody signed is not a signer.
                if (!($field['is_required'] ?? false) && $this->isBlank($answer)) {
                    continue;
                }
                $content[] = $this->signature($field, $answer, count(array_filter($fields, static fn (array $f): bool => ($f['field_type'] ?? '') === FieldType::SIGNATURE)) > 1);
                continue;
            }
            if ($this->foldAttachment($field, $answer, $run)) {
                continue;
            }
            if ($this->isBlank($answer) && $empty === 'hide') {
                continue;
            }
            $q++;
            $block = $this->question($prefix . $q, $field, $answer);
            $isYesNo = ($block['answer']['kind'] ?? '') === 'yesNo' && !isset($block['guidance']);
            if ($isYesNo) {
                $run[] = ['block' => $block, 'key' => (string) $field['field_key'], 'text' => (string) $block['text'], 'value' => (string) $block['answer']['value'], 'word' => (string) $block['answer']['word']];
                continue;
            }
            $flush();
            $content[] = $block;
        }
        $flush();
    }

    /**
     * A print group (WHIT-1164): questions authored apart that read as one, such
     * as an applicant's name, ID, email and phone, or a checklist. Short answers
     * print as one block of facts under the group's number and title; a group of
     * Yes / No / N/A questions prints as one list, its files folded into their
     * rows; anything longer prints after, as its own question.
     *
     * @param list<array<mixed>> $content
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     * @param list<array{block: array<string, mixed>, key: string, text: string, value: string, word: string}> $run
     */
    private function group(array &$content, string $title, array $fields, array $answers, string $prefix, int &$q, \Closure $flush, array &$run): void
    {
        $t = $this->t;
        $own = self::numbered($t->pick($fields[0]['label'] ?? null))[0];
        $q++;
        $number = $own !== null ? (preg_replace('/[a-z]+$/', '', $own) ?? $own) : $prefix . $q;
        $facts = [];
        $after = [];
        $allYesNo = true;
        foreach ($fields as $field) {
            $answer = $answers[(string) $field['field_key']] ?? null;
            if ($this->foldAttachment($field, $answer, $run)) {
                continue;
            }
            if (($field['field_type'] ?? '') === FieldType::SIGNATURE) {
                $allYesNo = false;
                if (($field['is_required'] ?? false) || !$this->isBlank($answer)) {
                    $after[] = $this->signature($field, $answer, true);
                }
                continue;
            }
            if ($this->isBlank($answer) && $this->style['empty'] === 'hide') {
                continue;
            }
            $block = $this->question($number, $field, $answer);
            $kind = $block['answer']['kind'] ?? '';
            if ($kind === 'yesNo') {
                $run[] = ['block' => $block, 'key' => (string) $field['field_key'], 'text' => (string) $block['text'], 'value' => (string) $block['answer']['value'], 'word' => (string) $block['answer']['word']];
                continue;
            }
            $allYesNo = false;
            $short = match ($kind) {
                'text' => count($block['answer']['paragraphs']) === 1 && mb_strlen($block['answer']['paragraphs'][0]) <= 160 && !isset($block['answer']['wordCount']) ? $block['answer']['paragraphs'][0] : null,
                'empty' => $block['answer']['text'],
                'choices' => count($block['answer']['options']) <= 3 ? implode(', ', array_column(array_filter($block['answer']['options'], static fn (array $o): bool => $o['chosen']), 'text')) : null,
                default => null,
            };
            if ($short !== null && count($facts) < 24) {
                $facts[] = ['label' => mb_substr($block['text'], 0, 120), 'value' => $short === '' ? $t->get('notAnswered') : mb_substr($short, 0, 300)];
                continue;
            }
            $after[] = $block;
        }
        // A title that carries its own number prints it once, as a question does.
        [$own, $title] = self::numbered($title);
        $number = $own ?? $number;
        $heading = ['number' => $number, 'text' => mb_substr($title, 0, 600)];
        if ($run !== [] && $allYesNo && $facts === []) {
            $flush($heading);
        } else {
            $flush();
            if ($facts !== []) {
                $content[] = ['type' => 'formQuestion', 'number' => $number, 'text' => $heading['text'], 'answer' => ['kind' => 'facts', 'items' => $facts]];
            } elseif ($after !== []) {
                $content[] = ['type' => 'formQuestion', 'number' => $number, 'text' => $heading['text'], 'answer' => ['kind' => 'empty', 'text' => '']];
            }
        }
        foreach ($after as $block) {
            $block['number'] = '';
            $content[] = $block;
        }
    }

    /**
     * A file asked for only when a Yes / No / N/A question just above says Yes
     * (a checklist's "attach it"): folded into that question's row as
     * "Yes · Attachment 3", numbered through the printout (WHIT-1164).
     *
     * @param array<string, mixed> $field
     * @param list<array{block: array<string, mixed>, key: string, text: string, value: string, word: string}> $run
     */
    private function foldAttachment(array $field, mixed $answer, array &$run): bool
    {
        if (($field['field_type'] ?? '') !== FieldType::FILE || $run === []) {
            return false;
        }
        $controller = is_array($field['visible_when'] ?? null) ? ($field['visible_when']['field'] ?? null) : null;
        $last = count($run) - 1;
        if ($controller === null || $run[$last]['key'] !== $controller) {
            return false;
        }
        if (!$this->isBlank($answer)) {
            $count = is_array($answer) ? count($answer) : 1;
            $names = [];
            for ($i = 0; $i < $count && $i < 5; $i++) {
                $names[] = $this->t->get('attachmentN', ['n' => ++$this->attachments]);
            }
            $run[$last]['word'] .= ' · ' . implode(', ', $names);
        }

        return true;
    }

    /**
     * A table cell as a reader reads it: a choice column's option label
     * (WHIT-1164), anything else as it was typed.
     */
    private function cellText(mixed $column, string $value): string
    {
        if (!is_array($column) || !is_array($column['options'] ?? null)) {
            return $value;
        }
        foreach ($column['options'] as $option) {
            if (is_array($option) && (string) ($option['value'] ?? '') === $value) {
                return $this->t->pick($option['label'] ?? null) ?: $value;
            }
        }

        return $value;
    }

    /**
     * A question as it prints: in its printed words when it has some
     * (`validation.printLabel` and `printHelp`), or null when it stays off the
     * printout (`printOff`), such as one that only the screen needs.
     *
     * @param array<string, mixed> $field
     * @return array<string, mixed>|null
     */
    private function asPrinted(array $field): ?array
    {
        $rules = is_array($field['validation'] ?? null) ? $field['validation'] : [];
        if (($rules['printOff'] ?? false) === true) {
            return null;
        }
        $label = $this->t->pick($rules['printLabel'] ?? null);
        if ($label !== '') {
            $field['label'] = $label;
        }
        if (isset($rules['printHelp'])) {
            $field['help_text_i18n'] = null;
            $field['help_text'] = $this->t->pick($rules['printHelp']);
        }

        return $field;
    }

    /**
     * Sections split only for the screen ("Checklist (1 of 2)"): one whose
     * first question carries on the print group that ended the section before
     * it is the same section on paper.
     *
     * @param list<array{key: ?string, title: string, description: string, fields: list<array<string, mixed>>}> $sections
     * @return list<array{key: ?string, title: string, description: string, fields: list<array<string, mixed>>}>
     */
    private function joined(array $sections): array
    {
        $out = [];
        foreach ($sections as $section) {
            $previous = array_pop($out);
            if ($previous === null) {
                $out[] = $section;
                continue;
            }
            $ending = $previous['fields'] === [] ? null : $this->printGroup($previous['fields'][count($previous['fields']) - 1]);
            if ($ending === null || $section['fields'] === [] || $this->printGroup($section['fields'][0]) !== $ending) {
                $out[] = $previous;
                $out[] = $section;
                continue;
            }
            $out[] = [
                'key' => $previous['key'],
                'title' => preg_replace('/\s*\(\s*\d+\s*(?:of|من|\/)\s*\d+\s*\)\s*$/u', '', $previous['title']) ?? $previous['title'],
                // What it says is about its own part only.
                'description' => '',
                'fields' => [...$previous['fields'], ...$section['fields']],
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $field */
    public function printGroup(array $field): ?string
    {
        $rules = is_array($field['validation'] ?? null) ? $field['validation'] : [];
        $group = $this->t->pick($rules['printGroup'] ?? null);

        return $group !== '' ? $group : null;
    }

    /**
     * @param list<array{block: array<string, mixed>, key: string, text: string, value: string, word: string}> $run
     * @param array<string, mixed>|null $heading
     * @return array<string, mixed>
     */
    private function yesNoRows(array $run, ?array $heading = null): array
    {
        $t = $this->t;
        $rows = array_map(static fn (array $r): array => ['text' => $r['text'], 'value' => $r['value'], 'word' => $r['word']], $run);
        $answer = ['kind' => 'yesNoRows', 'rows' => $rows];
        if ($this->style['yesNo'] === 'threeColumns') {
            $answer['style'] = 'threeColumns';
            $answer['headers'] = ['item' => $t->get('item'), 'yes' => $t->get('yes'), 'no' => $t->get('no'), 'na' => $t->get('na')];
        }
        return ['type' => 'formQuestion', 'number' => (string) ($heading['number'] ?? ''), 'text' => (string) ($heading['text'] ?? ''), 'answer' => $answer];
    }

    /* ----------------------------------------------------------- questions */

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private function question(string $number, array $field, mixed $answer): array
    {
        $t = $this->t;
        [$own, $text] = self::numbered($t->pick($field['label'] ?? null) ?: (string) $field['field_key']);
        // A label that carries its own number ("1.1 Project title", as forms
        // copied from a paper original do) prints with that number.
        $block = ['type' => 'formQuestion', 'number' => $own ?? $number, 'text' => mb_substr($text, 0, 600)];
        $guidance = $t->pick($field['help_text_i18n'] ?? null) ?: (string) ($field['help_text'] ?? '');
        if (!($field['is_required'] ?? false) && $this->isBlank($answer)) {
            $guidance = trim($guidance . ' ' . $t->get('optional'));
        }
        if (trim($guidance) !== '') {
            $block['guidance'] = mb_substr(trim($guidance), 0, 600);
        }
        $block['answer'] = $this->answer($field, $answer, $block);
        if ($this->style['questions'] === 'twoColumns' && !in_array($block['answer']['kind'], ['table', 'facts'], true)
            && !self::isLongText($block['answer'])) {
            $block['layout'] = 'row';
        }

        return $block;
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    public function answer(array $field, mixed $answer, array &$block): array
    {
        $t = $this->t;
        $type = (string) ($field['field_type'] ?? '');
        $options = is_array($field['options'] ?? null) ? array_values($field['options']) : [];

        if ($this->isBlank($answer)) {
            if (in_array($type, [FieldType::SELECT, FieldType::MULTISELECT], true) && $this->style['empty'] === 'printAll' && $this->style['choices'] === 'allOptions' && count($options) <= self::ALL_OPTIONS_MAX && $options !== []) {
                return ['kind' => 'choices', 'options' => array_map(fn (array $o): array => ['text' => $this->optionLabel($o), 'chosen' => false], $options)];
            }

            return ['kind' => 'empty', 'text' => $t->get('notAnswered')];
        }

        if ($type === FieldType::CHECKBOX || is_bool($answer)) {
            $yes = $answer === true || $answer === 'true' || $answer === 1 || $answer === '1';

            return ['kind' => 'yesNo', 'value' => $yes ? 'yes' : 'no', 'word' => $t->get($yes ? 'yes' : 'no')];
        }
        if ($type === FieldType::SELECT && $this->yesNoOptions($options)) {
            $kind = $this->yesNoValue($answer, $options) ?? 'na';

            return ['kind' => 'yesNo', 'value' => $kind, 'word' => $this->optionText($options, $answer) ?: $t->get($kind)];
        }
        if (in_array($type, [FieldType::SELECT, FieldType::MULTISELECT], true) && $options !== []) {
            $chosen = array_map('strval', is_array($answer) ? $answer : [$answer]);
            $all = $this->style['choices'] === 'allOptions' && count($options) <= self::ALL_OPTIONS_MAX;
            $list = [];
            foreach ($options as $o) {
                $on = in_array((string) ($o['value'] ?? ''), $chosen, true);
                if ($all || $on) {
                    $list[] = ['text' => mb_substr($this->optionLabel($o), 0, 300), 'chosen' => $on];
                }
            }
            if ($list === []) {
                return ['kind' => 'text', 'paragraphs' => [implode(', ', $chosen)]];
            }

            return ['kind' => 'choices', 'options' => array_slice($list, 0, 60)];
        }
        if ($type === FieldType::REPEATING && is_array($answer)) {
            return $this->table($field, $answer);
        }
        if ($type === FieldType::FILE) {
            return ['kind' => 'text', 'paragraphs' => [$t->files(is_array($answer) ? count($answer) : 1)]];
        }
        if ($type === FieldType::PROFILE_REF || $type === FieldType::OU_REF) {
            $ids = is_array($answer) ? $answer : [$answer];
            $names = [];
            foreach ($ids as $id) {
                if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                    $names[] = ($this->names)($type === FieldType::PROFILE_REF ? 'profile' : 'ou', (int) $id) ?? '—';
                }
            }

            return ['kind' => 'text', 'paragraphs' => [implode(', ', $names) ?: '—']];
        }
        if ($type === FieldType::DATE && is_string($answer)) {
            return ['kind' => 'text', 'paragraphs' => [$t->date($answer)]];
        }
        if (is_int($answer) || is_float($answer)) {
            return ['kind' => 'text', 'paragraphs' => [(string) $answer]];
        }

        $text = is_string($answer) ? $answer : (string) json_encode($answer, JSON_UNESCAPED_UNICODE);
        $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\R+/u', $text) ?: [$text]), static fn (string $p): bool => $p !== ''));
        $paragraphs = array_slice(array_map(static fn (string $p): string => mb_substr($p, 0, 20000), $paragraphs), 0, 400);
        $out = ['kind' => 'text', 'paragraphs' => $paragraphs === [] ? [$text] : $paragraphs];
        if ($this->style['longAnswers'] === 'countAndContinued' && $type === FieldType::TEXTAREA) {
            $block['continued'] = $t->get('continued');
            $max = is_array($field['validation'] ?? null) ? (int) ($field['validation']['maxWords'] ?? 0) : 0;
            if ($max > 0) {
                $out['wordCount'] = $t->get('wordsOf', ['n' => self::words($text), 'max' => $max]);
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $field
     * @param array<mixed> $rows
     * @return array<string, mixed>
     */
    private function table(array $field, array $rows): array
    {
        $t = $this->t;
        $columns = is_array($field['validation']['columns'] ?? null) ? array_slice($field['validation']['columns'], 0, 8) : [];
        if ($columns === []) {
            return ['kind' => 'text', 'paragraphs' => [$t->get('notAnswered')]];
        }
        $heads = array_map(fn ($c): string => is_array($c) ? ($t->pick($c['label'] ?? null) ?: (string) ($c['key'] ?? '')) : '', $columns);
        $out = [];
        foreach (array_slice($rows, 0, 200) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [];
            foreach ($columns as $c) {
                $v = is_array($c) ? ($row[(string) ($c['key'] ?? '')] ?? null) : null;
                // WHIT-1162: a person column prints the person's name, never the id.
                if (is_array($c) && ($c['type'] ?? null) === FieldType::PROFILE_REF && (is_int($v) || (is_string($v) && ctype_digit($v)))) {
                    $cells[] = mb_substr(($this->names)('profile', (int) $v) ?? '—', 0, 500);
                    continue;
                }
                $cells[] = is_bool($v) ? $t->get($v ? 'yes' : 'no') : (is_scalar($v) ? mb_substr($this->cellText($c, (string) $v), 0, 500) : '');
            }
            $out[] = $cells;
        }

        return ['kind' => 'table', 'columns' => $heads, 'rows' => $out];
    }

    /* ---------------------------------------------------------- signatures */

    /**
     * FP.7: "Confirmed in Whity" with the date and time, beside the signature
     * drawn on a touch screen; none drawn, a dashed line.
     *
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private function signature(array $field, mixed $answer, bool $several): array
    {
        $t = $this->t;
        $style = match ($this->style['signatures']) {
            'confirmedOnly' => 'confirmedOnly',
            'withPaperLines' => 'paper',
            default => 'drawn',
        };
        $label = $t->pick($field['label'] ?? null);
        $name = is_array($answer) ? trim((string) ($answer['name'] ?? '')) : (is_string($answer) ? trim($answer) : '');
        $row = ['type' => 'signatureRow', 'name' => mb_substr($name !== '' ? $name : $label, 0, 200), 'style' => $style];
        if ($several || $name === '') {
            $row['role'] = mb_substr($label, 0, 200);
        }
        if ($name !== '' && is_array($answer) && ($answer['signed_at'] ?? '') !== '') {
            $row['confirmed'] = $t->get('confirmed', ['at' => $t->date((string) $answer['signed_at'], true)]);
        } else {
            $row['waiting'] = $t->get('notConfirmed');
        }
        $drawing = self::drawing(is_array($answer) ? ($answer['drawing'] ?? null) : null);
        if ($drawing !== null) {
            $row['drawing'] = $drawing;
        } else {
            $row['noDrawing'] = $t->get('noDrawing');
        }
        if ($style === 'paper') {
            $row['paper'] = ['signature' => $t->get('signature', ['name' => $row['name']]), 'date' => $t->get('date')];
        }

        return $row;
    }

    /**
     * "For official use" (merge map A3): what the office entered at the route's
     * steps, with who entered it and when.
     *
     * @param list<array<mixed>> $content
     * @param list<array{label: mixed, value: string, by?: ?string, at?: ?string, stage?: string}> $office
     */
    private function officialUse(array &$content, array $office): void
    {
        $t = $this->t;
        $content[] = $this->sectionHeading('i', $t->get('officeUse'), null);
        // WHIT-1164: one block per stage (Faculty committee, Dean, IRB), with
        // each value it asked for and who entered them, when.
        $stages = [];
        foreach ($office as $entry) {
            $stage = trim((string) ($entry['stage'] ?? ''));
            $key = $stage !== '' ? 'stage:' . $stage : 'value:' . count($stages);
            $stages[$key] ??= ['title' => $stage, 'entries' => []];
            $stages[$key]['entries'][] = $entry;
        }
        foreach ($stages as $stage) {
            $items = [];
            $by = null;
            $at = null;
            foreach ($stage['entries'] as $entry) {
                $items[] = ['label' => mb_substr($t->pick($entry['label']) ?: '—', 0, 120), 'value' => mb_substr($entry['value'], 0, 300)];
                $by = ($entry['by'] ?? '') !== '' ? (string) $entry['by'] : $by;
                $at = ($entry['at'] ?? '') !== '' ? (string) $entry['at'] : $at;
            }
            if ($by !== null) {
                $items[] = ['label' => $t->get('by'), 'value' => $by];
            }
            if ($at !== null) {
                $items[] = ['label' => $t->get('date'), 'value' => $t->date($at)];
            }
            $title = $stage['title'] !== '' ? $stage['title'] : $items[0]['label'];
            if ($stage['title'] === '' && count($stage['entries']) === 1) {
                $items[0]['label'] = $t->get('answer');
            }
            $content[] = ['type' => 'formQuestion', 'number' => '', 'text' => mb_substr($title, 0, 600), 'answer' => ['kind' => 'facts', 'items' => array_slice($items, 0, 24)]];
        }
    }

    /* ------------------------------------------------------------- helpers */

    public function isBlank(mixed $answer): bool
    {
        return $answer === null || $answer === '' || $answer === [] || (is_string($answer) && trim($answer) === '');
    }

    /** @param array<string, mixed> $field */
    private function isNa(array $field, mixed $answer): bool
    {
        $options = is_array($field['options'] ?? null) ? array_values($field['options']) : [];
        if (is_array($answer) || $this->isBlank($answer)) {
            return false;
        }
        if (in_array(mb_strtolower(trim((string) $answer)), self::NA_WORDS, true)) {
            return true;
        }

        return in_array(mb_strtolower($this->optionText($options, $answer)), self::NA_WORDS, true);
    }

    /** @param list<mixed> $options */
    public function yesNoOptions(array $options): bool
    {
        if (count($options) < 2 || count($options) > 3) {
            return false;
        }
        $kinds = [];
        foreach ($options as $o) {
            $kind = is_array($o) ? $this->kindOf($o) : null;
            if ($kind === null) {
                return false;
            }
            $kinds[$kind] = true;
        }

        return isset($kinds['yes'], $kinds['no']);
    }

    /** @param list<mixed> $options */
    public function yesNoValue(mixed $answer, array $options): ?string
    {
        foreach ($options as $o) {
            if (is_array($o) && (string) ($o['value'] ?? '') === (string) $answer) {
                return $this->kindOf($o);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $option */
    public function kindOf(array $option): ?string
    {
        $words = [mb_strtolower(trim((string) ($option['value'] ?? '')))];
        $label = $option['label'] ?? null;
        foreach (is_array($label) ? $label : [$label] as $l) {
            if (is_string($l)) {
                $words[] = mb_strtolower(trim($l));
            }
        }
        foreach ($words as $w) {
            if (in_array($w, self::YES_WORDS, true)) {
                return 'yes';
            }
            if (in_array($w, self::NO_WORDS, true)) {
                return 'no';
            }
            if (in_array($w, self::NA_WORDS, true)) {
                return 'na';
            }
        }

        return null;
    }

    /** @param list<mixed> $options */
    private function optionText(array $options, mixed $answer): string
    {
        foreach ($options as $o) {
            if (is_array($o) && (string) ($o['value'] ?? '') === (string) $answer) {
                return $this->optionLabel($o);
            }
        }

        return is_scalar($answer) ? (string) $answer : '';
    }

    /** @param array<string, mixed> $option */
    public function optionLabel(array $option): string
    {
        return $this->t->pick($option['label'] ?? null) ?: (string) ($option['value'] ?? '');
    }

    /**
     * A label's own leading number, and the label without it.
     *
     * @return array{0: ?string, 1: string}
     */
    public static function numbered(string $label): array
    {
        if (preg_match('/^\s*(\d{1,3}(?:\.\d{1,3}){0,3}[a-z]?)\.?\s+(\S.*)$/su', $label, $m) === 1) {
            return [$m[1], trim($m[2])];
        }

        return [null, $label];
    }

    private static function humanise(string $key): string
    {
        $words = trim(str_replace(['_', '-'], ' ', $key));

        return $words === '' ? $key : mb_strtoupper(mb_substr($words, 0, 1)) . mb_substr($words, 1);
    }

    /**
     * A drawn signature as Whity Render takes it: the strokes as SVG path data
     * in their own box ({@see \Whity\Core\Document\Signing\SignatureAppearance}).
     *
     * @return array{viewBox: array{0: int|float, 1: int|float}, paths: list<string>}|null
     */
    public static function drawing(mixed $drawing): ?array
    {
        if (!is_array($drawing)) {
            return null;
        }
        if (is_array($drawing['paths'] ?? null) && is_array($drawing['viewBox'] ?? null)) {
            /** @var array{0: int|float, 1: int|float} $box */
            $box = array_values($drawing['viewBox']);

            return ['viewBox' => $box, 'paths' => array_values(array_map('strval', $drawing['paths']))];
        }
        $w = $drawing['width'] ?? null;
        $h = $drawing['height'] ?? null;
        if (!is_int($w) || !is_int($h) || !is_array($drawing['strokes'] ?? null)) {
            return null;
        }
        $paths = [];
        foreach (array_slice($drawing['strokes'], 0, 200) as $stroke) {
            $d = '';
            foreach (is_array($stroke) ? $stroke : [] as $i => $point) {
                if (is_array($point) && count($point) === 2 && is_numeric($point[0]) && is_numeric($point[1])) {
                    $d .= ($d === '' ? 'M' : ' L') . round((float) $point[0], 1) . ' ' . round((float) $point[1], 1);
                }
            }
            if ($d !== '') {
                // A single point is a dot: a zero-length line with round caps.
                $paths[] = str_contains($d, 'L') ? $d : $d . ' l0.1 0';
            }
        }

        return $paths === [] ? null : ['viewBox' => [$w, $h], 'paths' => $paths];
    }

    /**
     * A long text answer prints stacked and flows across pages under its
     * "continued" line (FP.8): more than one paragraph, or one longer than
     * Whity Render's {@see self::LONG_ANSWER_CHARS}. In two columns such an
     * answer was one row that is never split, and an answer longer than a page
     * refused the whole printout (WHIT-1370).
     *
     * @param array<string, mixed> $answer
     */
    public static function isLongText(array $answer): bool
    {
        if (($answer['kind'] ?? null) !== 'text' || !is_array($answer['paragraphs'] ?? null)) {
            return false;
        }

        return count($answer['paragraphs']) > 1
            || mb_strlen((string) ($answer['paragraphs'][0] ?? '')) > self::LONG_ANSWER_CHARS;
    }

    /** Words as a reader counts them: runs of letters and digits, in any script. */
    public static function words(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\p{M}\'’-]*/u', $text);
    }
}
