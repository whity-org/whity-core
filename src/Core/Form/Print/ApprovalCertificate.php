<?php

declare(strict_types=1);

namespace Whity\Core\Form\Print;

/**
 * The approval certificate: one page printed in front of an approved form
 * response's printout, so the PDF a route issues opens on the decision rather
 * than on page one of the application.
 *
 * Top to bottom: the workspace letterhead, centred, with its logo or crest;
 * the certificate's title; a sentence certifying the decision; the subject
 * (the form's project-title answer, not the form's name); the reference,
 * decision, decided date and conditions; the people the route template names
 * (the applicant, the student…) and how long the approval is valid, when the
 * template says so, with the verification QR and its reference
 * beside them when the workspace prints QR codes; the approvals, one row per
 * stage; and, when the template asks for it, a place for one or two people to
 * sign the printed page by hand.
 *
 * Every heading is unnumbered, and every text is capped so the page holds in
 * both languages: Whity Render refuses a cover that runs over its page
 * (`coverPages`), so a certificate that did not fit would cost the document.
 *
 * `layout: formal` (WHIT-2254) sets the same facts as a committee's own formal
 * certificate instead ({@see self::formal()}).
 *
 * What it prints is set on the route template's final document stage, as
 * `rule_config.certificate` ({@see self::config()}); everything has a default.
 *
 * Pure: everything it needs comes in through {@see build()}.
 */
final class ApprovalCertificate
{
    /** The decisions a certificate is printed for. */
    public const STATUSES = ['approved', 'conditional'];

    public const TITLE_MAX = 80;
    public const ISSUER_MAX = 160;
    public const SUBJECT_MAX = 160;
    public const CONDITIONS_MAX = 150;
    public const ROWS_MAX = 4;
    public const ROW_VALUE_MAX = 64;
    public const APPROVALS_MAX = 6;
    public const SIGNATURES_MAX = 2;
    public const VALID_MONTHS_MAX = 120;
    /** The formal layout: one page of its own, set smaller when its answers are long. */
    public const HEADER_MAX = 4;
    public const FORMAL_ROWS_MAX = 7;
    public const FORMAL_SIGNATURES_MAX = 6;
    public const PARAGRAPHS_MAX = 6;
    public const PARAGRAPH_MAX = 800;
    public const FORMAL_VALUE_MAX = 240;
    public const FORMAL_TEXT_MAX = 600;
    /** Its top and bottom margins: it carries no header or footer. */
    public const FORMAL_MARGIN = ['topMm' => 15.75, 'bottomMm' => 14.5];
    private const FORMAL_ONLY = ['header', 'subject_label', 'statement'];
    public const SIGNATURE_LABEL_MAX = 80;
    public const SIGNATURE_NAME_MAX = 64;

    /** Field keys taken for the subject when the template names none. */
    private const SUBJECT_KEYS = ['project_title', 'title', 'subject'];

    /**
     * The stage's `certificate` options, checked: what an author may set.
     *
     * - `title`: {en, ar} or a string; default "Certificate of approval".
     * - `issuer`: {en, ar} or a string, who certifies; default the workspace's name.
     * - `subject`: the question whose answer is the subject; default a question
     *   keyed `project_title`, `title` or `subject`, else the form's title.
     * - `rows`: up to four people or facts, each `{label, field}`,
     *   `{label, fields: [from, to]}` (a period) or `{label, text}` (the same on
     *   every certificate). `column` prints one column of a table's rows, and
     *   `plain` prints the answer unmarked in the formal layout. Default the
     *   person who submitted.
     * - `valid_months`: how long the approval is valid, in whole months from the
     *   day it was decided; prints that period. Default none, and nothing prints.
     * - `dates`: `{start, end?}`, the questions that ask when the work starts and
     *   ends ({@see self::datesWhenIssued()}); `end` needs `valid_months`.
     * - `signatures`: one or two people who sign the printed page by hand, each
     *   `{label, name?}`: the role ({en, ar} or a string) and, when known, the
     *   name. Each prints a blank line to sign on and one for the date; default none.
     * - `layout`: `formal` for a committee's formal certificate, with up to seven
     *   rows and six people who sign, and three options of its own: `header`, up
     *   to four centred lines, each text or `{field}` (default the workspace's
     *   name); `subject_label`, what the subject is called; and `statement`,
     *   `{title, paragraphs}`.
     *
     * @return array{layout?: string, title?: array<string, string>, issuer?: array<string, string>, subject?: string, subject_label?: array<string, string>, header?: list<array<string, string>>, rows?: list<array{label: array<string, string>, fields?: list<string>, text?: array<string, string>, column?: string, plain?: bool}>, valid_months?: int, dates?: array{start: string, end?: string}, statement?: array{title: array<string, string>, paragraphs: list<array<string, string>>}, signatures?: list<array{label: array<string, string>, name?: string}>}
     *
     * @throws \InvalidArgumentException with a message for the template's author
     */
    public static function config(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw new \InvalidArgumentException("'certificate' must be an object.");
        }
        $unknown = array_diff(array_keys($raw), ['title', 'issuer', 'subject', 'rows', 'valid_months', 'dates', 'signatures', 'layout', ...self::FORMAL_ONLY]);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("'certificate' has no option '" . (string) reset($unknown) . "'; use title, issuer, subject, rows, valid_months, dates, signatures, layout, header, subject_label or statement.");
        }
        $out = [];
        if (isset($raw['layout'])) {
            if ($raw['layout'] !== 'formal') {
                throw new \InvalidArgumentException("'certificate.layout' must be formal, or left out.");
            }
            $out['layout'] = 'formal';
        }
        $formal = isset($out['layout']);
        foreach (self::FORMAL_ONLY as $key) {
            if (isset($raw[$key]) && !$formal) {
                throw new \InvalidArgumentException("'certificate.{$key}' needs the formal layout.");
            }
        }
        if (isset($raw['subject_label'])) {
            $out['subject_label'] = self::text($raw['subject_label'], "'certificate.subject_label'", 80);
        }
        if (isset($raw['header'])) {
            $out['header'] = self::header($raw['header']);
        }
        if (isset($raw['statement'])) {
            $out['statement'] = self::statement($raw['statement']);
        }
        foreach (['title' => self::TITLE_MAX, 'issuer' => self::ISSUER_MAX] as $key => $max) {
            if (isset($raw[$key])) {
                $out[$key] = self::text($raw[$key], "'certificate.{$key}'", $max);
            }
        }
        if (isset($raw['subject'])) {
            $out['subject'] = self::fieldKey($raw['subject'], "'certificate.subject'");
        }
        if (isset($raw['rows'])) {
            $max = $formal ? self::FORMAL_ROWS_MAX : self::ROWS_MAX;
            if (!is_array($raw['rows']) || !array_is_list($raw['rows']) || count($raw['rows']) > $max) {
                throw new \InvalidArgumentException("'certificate.rows' must be a list of up to {$max} rows.");
            }
            $out['rows'] = [];
            foreach ($raw['rows'] as $i => $row) {
                $at = "'certificate.rows[" . $i . "]'";
                if (!is_array($row)) {
                    throw new \InvalidArgumentException("{$at} must be {label, field}, {label, fields} or {label, text}.");
                }
                $label = self::text($row['label'] ?? null, "{$at}.label", 80);
                $plain = ($row['plain'] ?? false) === true ? ['plain' => true] : [];
                if (isset($row['text'])) {
                    $out['rows'][] = ['label' => $label, 'text' => self::text($row['text'], "{$at}.text", self::ROW_VALUE_MAX)] + $plain;
                    continue;
                }
                $fields = isset($row['fields']) ? $row['fields'] : (isset($row['field']) ? [$row['field']] : null);
                if (!is_array($fields) || $fields === [] || count($fields) > 2 || !array_is_list($fields)) {
                    throw new \InvalidArgumentException("{$at} must name one question (field) or two (fields: from, to).");
                }
                $out['rows'][] = [
                    'label' => $label,
                    'fields' => array_map(static fn (mixed $f): string => self::fieldKey($f, "{$at}.field"), $fields),
                ] + (isset($row['column']) ? ['column' => self::fieldKey($row['column'], "{$at}.column")] : []) + $plain;
            }
        }
        if (isset($raw['valid_months'])) {
            if (!is_int($raw['valid_months']) || $raw['valid_months'] < 1 || $raw['valid_months'] > self::VALID_MONTHS_MAX) {
                throw new \InvalidArgumentException("'certificate.valid_months' must be a whole number of months from 1 to " . self::VALID_MONTHS_MAX . '.');
            }
            $out['valid_months'] = $raw['valid_months'];
        }
        if (isset($raw['dates'])) {
            $dates = $raw['dates'];
            if (!is_array($dates) || !isset($dates['start']) || array_diff(array_keys($dates), ['start', 'end']) !== []) {
                throw new \InvalidArgumentException("'certificate.dates' must be {start, end?}: the questions with those dates.");
            }
            if (isset($dates['end']) && !isset($out['valid_months'])) {
                throw new \InvalidArgumentException("'certificate.dates.end' needs 'certificate.valid_months', which says when the approval ends.");
            }
            $out['dates'] = ['start' => self::fieldKey($dates['start'], "'certificate.dates.start'")]
                + (isset($dates['end']) ? ['end' => self::fieldKey($dates['end'], "'certificate.dates.end'")] : []);
        }
        if (isset($raw['signatures'])) {
            $out['signatures'] = self::signatures($raw['signatures'], $formal ? self::FORMAL_SIGNATURES_MAX : self::SIGNATURES_MAX);
        }

        return $out;
    }

    /** @return list<array<string, string>> each `{en, ar}` text, or `{field}` */
    private static function header(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > self::HEADER_MAX) {
            throw new \InvalidArgumentException("'certificate.header' must be a list of 1 to " . self::HEADER_MAX . ' lines.');
        }
        $out = [];
        foreach ($raw as $i => $line) {
            $at = "'certificate.header[" . $i . "]'";
            $out[] = is_array($line) && isset($line['field'])
                ? ['field' => self::fieldKey($line['field'], "{$at}.field")]
                : self::text($line, $at, self::ISSUER_MAX);
        }

        return $out;
    }

    /** @return array{title: array<string, string>, paragraphs: list<array<string, string>>} */
    private static function statement(mixed $raw): array
    {
        $paragraphs = is_array($raw) ? ($raw['paragraphs'] ?? null) : null;
        if (!is_array($raw) || !is_array($paragraphs) || !array_is_list($paragraphs) || $paragraphs === [] || count($paragraphs) > self::PARAGRAPHS_MAX) {
            throw new \InvalidArgumentException("'certificate.statement' must be {title, paragraphs} with 1 to " . self::PARAGRAPHS_MAX . ' paragraphs.');
        }

        return [
            'title' => self::text($raw['title'] ?? null, "'certificate.statement'.title", self::TITLE_MAX),
            'paragraphs' => array_map(static fn (mixed $p): array => self::text($p, "'certificate.statement'.paragraphs", self::PARAGRAPH_MAX), $paragraphs),
        ];
    }

    /** @return list<array{label: array<string, string>, name?: string}> */
    private static function signatures(mixed $raw, int $max): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > $max) {
            throw new \InvalidArgumentException("'certificate.signatures' must be a list of 1 to {$max} people who sign.");
        }
        $out = [];
        foreach ($raw as $i => $signer) {
            $at = "'certificate.signatures[" . $i . "]'";
            if (!is_array($signer) || array_diff(array_keys($signer), ['label', 'name']) !== []) {
                throw new \InvalidArgumentException("{$at} must be {label, name?}.");
            }
            $entry = ['label' => self::text($signer['label'] ?? null, "{$at}.label", self::SIGNATURE_LABEL_MAX)];
            $name = $signer['name'] ?? '';
            if (!is_string($name) || mb_strlen($name) > self::SIGNATURE_NAME_MAX) {
                throw new \InvalidArgumentException("{$at}.name must be text of " . self::SIGNATURE_NAME_MAX . ' characters or fewer.');
            }
            if (trim($name) !== '') {
                $entry['name'] = trim($name);
            }
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * The certificate's blocks, or [] when the decision is not one a
     * certificate is printed for.
     *
     * @param array{
     *   config: array<string, mixed>,
     *   workspace: array{name: string, lines?: list<string>, logo?: ?string, nameAr?: ?string, linesAr?: list<string>},
     *   formTitle: string,
     *   fields: list<array<string, mixed>>,
     *   answers: array<string, mixed>,
     *   reference: string,
     *   submittedBy?: ?string,
     *   decision: array<string, mixed>,
     *   verify?: ?array{url: string, reference?: ?string},
     *   frame?: bool,
     *   boxed?: bool,
     * } $in `frame`: the page has the workspace's official header, so it prints
     *       no letterhead of its own, and its subject is a row of the grid;
     *       `boxed`: its title is in a box
     * @param \Closure(array<string, mixed>, mixed): string $display an answer as one line of text
     * @return list<array<string, mixed>>
     */
    public function build(array $in, FormPrintLabels $t, \Closure $display): array
    {
        $decision = $in['decision'];
        $status = (string) ($decision['status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) {
            return [];
        }
        $config = $in['config'];
        $workspace = $in['workspace'];
        $nameAr = trim((string) ($workspace['nameAr'] ?? ''));
        $arabic = $t->lang === 'ar' && $nameAr !== '';
        $name = $arabic ? $nameAr : $workspace['name'];
        $lines = $arabic ? ($workspace['linesAr'] ?? []) : ($workspace['lines'] ?? []);
        $lines = array_values(array_filter(array_map('strval', $lines), static fn (string $l): bool => trim($l) !== ''));

        $start = ['name' => $name];
        if (($workspace['logo'] ?? null) !== null) {
            $start['image'] = ['src' => (string) $workspace['logo'], 'alt' => $name, 'heightMm' => 14];
        }
        if ($lines !== []) {
            $start['lines'] = [implode(' · ', array_slice($lines, 0, 2))];
        }
        if (($config['layout'] ?? null) === 'formal') {
            return [$this->formal($in, $t, $display, $name)];
        }
        $framed = ($in['frame'] ?? false) === true;
        $blocks = $framed ? [] : [['type' => 'letterhead', 'layout' => 'centred', 'start' => $start]];

        $title = self::clip($t->pick($config['title'] ?? null), self::TITLE_MAX) ?: $t->get('certificate');
        $blocks[] = $framed
            ? ['type' => 'formTitle', 'title' => $title] + (($in['boxed'] ?? false) === true ? ['style' => 'boxed'] : [])
            : ['type' => 'heading', 'level' => 1, 'unnumbered' => true, 'inContents' => false, 'text' => $title];

        $issuer = self::clip($t->pick($config['issuer'] ?? null), self::ISSUER_MAX) ?: $name;
        $certify = $t->get($status === 'conditional' ? 'certifyConditional' : 'certifyApproved', ['issuer' => $issuer]);
        if (($in['verify'] ?? null) !== null) {
            $certify .= ' ' . $t->get('certifyVerify');
        }
        $blocks[] = ['type' => 'paragraph', 'text' => $certify];

        $fields = [];
        foreach ($in['fields'] as $field) {
            $fields[(string) ($field['field_key'] ?? '')] = $field;
        }
        $subject = $this->subject($config['subject'] ?? null, $fields, $in['answers'], $display);
        $subject = self::clip($subject !== '' ? $subject : $in['formTitle'], self::SUBJECT_MAX) ?: $title;
        $blocks[] = $framed
            ? ['type' => 'paperRow', 'cells' => [
                ['kind' => 'label', 'text' => $t->get('certificateSubject'), 'width' => 20],
                ['kind' => 'answer', 'paragraphs' => [$subject], 'width' => 80],
            ]]
            : ['type' => 'heading', 'level' => 3, 'unnumbered' => true, 'inContents' => false, 'text' => $subject];

        // One block: the decision in large type, the facts and the people as
        // rows, and the verification QR beside them.
        $rows = [];
        if ($in['reference'] !== '') {
            $rows[] = ['label' => $t->get('reference'), 'value' => $in['reference'], 'mono' => true];
        }
        if (($decision['decidedAt'] ?? null) !== null) {
            $rows[] = ['label' => $t->get('decided'), 'value' => $t->date((string) $decision['decidedAt'])];
        }
        $conditions = trim((string) ($decision['conditions'] ?? ''));
        // Long conditions print in full in the decision at the end of the
        // printout; the certificate says so rather than run over its page.
        $conditions = self::clip($conditions, PHP_INT_MAX);
        $rows[] = ['label' => $t->get('conditions'), 'value' => $conditions === '' ? $t->get('none')
            : (mb_strlen($conditions) > self::CONDITIONS_MAX ? self::clip($conditions, self::CONDITIONS_MAX) . ' ' . $t->get('conditionsInFull') : $conditions)];
        foreach ($this->rows($config['rows'] ?? null, $fields, $in['answers'], $display, $t, (string) ($in['submittedBy'] ?? ''), self::ROW_VALUE_MAX) as [$label, $value]) {
            $rows[] = ['label' => $label, 'value' => $value];
        }
        $valid = isset($config['valid_months']) ? $t->period($decision['decidedAt'] ?? null, (int) $config['valid_months']) : '';
        if ($valid !== '') {
            $rows[] = ['label' => $t->get('approvalValid'), 'value' => $valid];
        }
        $block = ['type' => 'decisionBlock', 'status' => $status, 'word' => self::clip((string) ($decision['word'] ?? $t->get($status)), 40), 'rows' => $rows];
        $verify = $in['verify'] ?? null;
        if ($verify !== null) {
            $block['qr'] = $this->qr($verify, $t);
        }
        $blocks[] = $block;

        // One line per stage: what it decided, who, and when.
        $approvals = [];
        foreach (array_slice($decision['approvals'] ?? [], -self::APPROVALS_MAX) as $a) {
            $approvals[] = array_filter([
                'status' => 'approved',
                'word' => self::clip((string) ($a['outcome'] ?? ''), 24) ?: $t->get('approvedWord'),
                'name' => self::clip((string) ($a['name'] ?? ''), 30) ?: '—',
                'role' => self::clip((string) ($a['role'] ?? ''), $framed ? 80 : 40) ?: null,
                'at' => $t->date($a['at'] ?? null, true) ?: null,
            ], static fn (?string $v): bool => $v !== null);
        }
        if ($approvals !== []) {
            $blocks[] = ['type' => 'approvals', 'title' => $t->get('approvals'), 'rows' => $approvals];
        }

        // Last on the page: a place to sign the printed page by hand.
        $signers = [];
        foreach ($config['signatures'] ?? [] as $signer) {
            $signers[] = ['role' => $t->pick($signer['label'])] + (isset($signer['name']) ? ['name' => $signer['name']] : []);
        }
        if ($signers !== []) {
            $blocks[] = ['type' => 'signByHand', 'signature' => $t->get('signHere'), 'date' => $t->get('date'), 'signers' => $signers];
        }

        return $blocks;
    }

    /**
     * The formal certificate, one block that fills its page: the crest and the
     * header lines, the title, the reference and the rows, the subject, the
     * decision with its dates, the statement, the conditions, and a line for
     * each person who signs. Whity Render sets it smaller when it runs over.
     *
     * @param array<string, mixed> $in as {@see build()}
     * @param \Closure(array<string, mixed>, mixed): string $display
     * @return array<string, mixed>
     */
    private function formal(array $in, FormPrintLabels $t, \Closure $display, string $name): array
    {
        $config = $in['config'];
        $decision = $in['decision'];
        $fields = array_column($in['fields'], null, 'field_key');

        $lines = [];
        foreach ($config['header'] ?? [] as $line) {
            $key = $line['field'] ?? null;
            $text = $key === null ? $t->pick($line)
                : (isset($fields[$key]) && array_key_exists($key, $in['answers']) ? $display($fields[$key], $in['answers'][$key]) : '');
            $lines[] = self::clip($text, self::ISSUER_MAX);
        }
        $lines = array_values(array_filter($lines, static fn (string $l): bool => $l !== ''));

        $rows = $in['reference'] !== '' ? [['label' => $t->get('certificateReference'), 'value' => $in['reference']]] : [];
        foreach ($this->rows($config['rows'] ?? null, $fields, $in['answers'], $display, $t, (string) ($in['submittedBy'] ?? ''), self::FORMAL_VALUE_MAX) as $row) {
            $rows[] = ['label' => $row[0], 'value' => $row[1]] + (($row[2] ?? false) ? ['plain' => true] : []);
        }

        $word = self::clip((string) ($decision['word'] ?? $t->get((string) $decision['status'])), 40);
        $outcome = [['label' => $t->get('formalDecision'), 'value' => mb_strtoupper($word)]];
        $decided = $decision['decidedAt'] ?? null;
        foreach (['decisionDate' => 0, 'validUntil' => $config['valid_months'] ?? null] as $label => $months) {
            $date = $months === null ? '' : $t->shortDate($decided, $months);
            if ($date !== '') {
                $outcome[] = ['label' => $t->get($label), 'value' => $date];
            }
        }

        $subject = $this->subject($config['subject'] ?? null, $fields, $in['answers'], $display);
        $conditions = self::clip((string) ($decision['conditions'] ?? ''), PHP_INT_MAX);
        $block = [
            'type' => 'certificate',
            'lines' => $lines === [] ? [$name] : $lines,
            'title' => self::clip($t->pick($config['title'] ?? null), self::TITLE_MAX) ?: $t->get('certificate'),
            'rows' => $rows,
            'subject' => [
                'title' => ($t->pick($config['subject_label'] ?? null) ?: $t->get('certificateSubject')) . ':',
                'text' => $t->get('quoted', ['text' => self::clip($subject !== '' ? $subject : $in['formTitle'], self::FORMAL_TEXT_MAX)]),
            ],
            'outcome' => $outcome,
            'conditions' => [
                'title' => $t->get('formalConditions'),
                'text' => $conditions === '' ? $t->get('none')
                    : (mb_strlen($conditions) > self::FORMAL_TEXT_MAX ? self::clip($conditions, self::FORMAL_TEXT_MAX) . ' ' . $t->get('conditionsInFull') : $conditions),
            ],
        ];
        if (($in['workspace']['logo'] ?? null) !== null) {
            $block['logo'] = ['src' => (string) $in['workspace']['logo'], 'alt' => $name];
        }
        if (($in['verify'] ?? null) !== null) {
            $block['qr'] = $this->qr($in['verify'], $t);
        }
        if (isset($config['statement'])) {
            $block['statement'] = ['title' => $t->pick($config['statement']['title']), 'paragraphs' => array_map($t->pick(...), $config['statement']['paragraphs'])];
        }
        if (($config['signatures'] ?? []) !== []) {
            $block['signatures'] = [
                'title' => $t->get('committeeSignatures'),
                'name' => $t->get('signerName'),
                'signature' => $t->get('signHere') . ':',
                'signers' => array_map(static fn (array $s): array => ['role' => $t->pick($s['label'])] + (isset($s['name']) ? ['name' => $s['name']] : []), $config['signatures']),
            ];
        }

        return $block;
    }

    /**
     * The answers as the issued document prints them (WHIT-2345). Nobody can start
     * before they are approved, so a start day that had passed by the day of the
     * decision prints as that day. Every approval ends `valid_months` after it was
     * issued, whenever the work starts, so the end day prints as that day. Only a
     * start that is later still leaves both as written. What the person answered
     * stays stored; only the document differs.
     *
     * @param array<string, mixed> $config the options, as {@see self::config()} gives them
     * @param array<string, mixed> $answers
     * @return array<string, mixed>
     */
    public static function datesWhenIssued(array $config, array $answers, ?string $decidedAt, FormPrintLabels $t): array
    {
        $start = $config['dates']['start'] ?? null;
        $issued = $t->day($decidedAt);
        if ($start === null || $issued === null) {
            return $answers;
        }
        $starts = self::isDay($answers[$start] ?? null) ? max((string) $answers[$start], $issued) : null;
        if ($starts !== null) {
            $answers[$start] = $starts;
        }
        $end = $config['dates']['end'] ?? null;
        $ends = $t->day($decidedAt, (int) ($config['valid_months'] ?? 0));
        if ($end !== null && $ends !== null && self::isDay($answers[$end] ?? null) && ($starts ?? $issued) < $ends) {
            $answers[$end] = $ends;
        }

        return $answers;
    }

    /**
     * What {@see self::datesWhenIssued()} changed, for the activity history:
     * nobody should have to guess later why the document says another day than
     * the application does. Empty when it changed nothing.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $wrote   the answers
     * @param array<string, mixed> $printed the answers as they print
     * @return array<string, string> `start_wrote` and `start_printed`, `end_wrote` and `end_printed`
     */
    public static function datesSet(array $config, array $wrote, array $printed): array
    {
        $set = [];
        foreach ($config['dates'] ?? [] as $which => $key) {
            if (($wrote[$key] ?? null) !== ($printed[$key] ?? null)) {
                $set[$which . '_wrote'] = (string) $wrote[$key];
                $set[$which . '_printed'] = (string) $printed[$key];
            }
        }

        return $set;
    }

    private static function isDay(mixed $answer): bool
    {
        return is_string($answer) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $answer) === 1;
    }

    /**
     * @param array{url: string, reference?: ?string} $verify
     * @return array{value: string, caption: string, reference?: string}
     */
    private function qr(array $verify, FormPrintLabels $t): array
    {
        $reference = (string) ($verify['reference'] ?? '');

        return ['value' => $verify['url'], 'caption' => $t->get('scanToVerify')] + ($reference !== '' ? ['reference' => $reference] : []);
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     */
    private function subject(mixed $key, array $fields, array $answers, \Closure $display): string
    {
        $keys = is_string($key) && $key !== '' ? [$key] : self::SUBJECT_KEYS;
        foreach ($keys as $k) {
            if (isset($fields[$k]) && array_key_exists($k, $answers)) {
                $text = trim($display($fields[$k], $answers[$k]));
                if ($text !== '') {
                    return $text;
                }
            }
        }

        return '';
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     * @return list<array{0: string, 1: string, 2?: bool}> the last says it prints unmarked
     */
    private function rows(mixed $config, array $fields, array $answers, \Closure $display, FormPrintLabels $t, string $submittedBy, int $max): array
    {
        if (!is_array($config) || $config === []) {
            return $submittedBy !== '' ? [[$t->get('applicant'), self::clip($submittedBy, $max)]] : [];
        }
        $out = [];
        foreach (array_slice($config, 0, self::FORMAL_ROWS_MAX) as $row) {
            $values = isset($row['text']) ? [$t->pick($row['text'])] : [];
            foreach ((array) ($row['fields'] ?? []) as $key) {
                $key = (string) $key;
                $field = $fields[$key] ?? null;
                if ($field !== null && isset($row['column'], $field['validation']['columns'])) {
                    $field['validation']['columns'] = array_values(array_filter($field['validation']['columns'], static fn (mixed $c): bool => is_array($c) && ($c['key'] ?? null) === $row['column']));
                }
                $values[] = $field !== null && array_key_exists($key, $answers) ? trim($display($field, $answers[$key])) : '';
            }
            $value = count($values) === 2 && $values[0] !== '' && $values[1] !== ''
                ? $t->get('to', ['from' => $values[0], 'to' => $values[1]])
                : implode('', array_filter($values, static fn (string $v): bool => $v !== ''));
            if ($value === '') {
                continue;
            }
            $label = $t->pick($row['label'] ?? null);
            $out[] = [self::clip($label, 80), self::clip($value, $max), ($row['plain'] ?? false) === true];
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function text(mixed $value, string $at, int $max): array
    {
        if (is_string($value)) {
            $value = ['en' => $value];
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException("{$at} must be text, or {en, ar}.");
        }
        $out = [];
        foreach ($value as $lang => $text) {
            if (!in_array($lang, ['en', 'ar'], true) || !is_string($text) || mb_strlen($text) > $max) {
                throw new \InvalidArgumentException("{$at} must be {en, ar} text of {$max} characters or fewer.");
            }
            if (trim($text) !== '') {
                $out[$lang] = trim($text);
            }
        }
        if ($out === []) {
            throw new \InvalidArgumentException("{$at} must not be empty.");
        }

        return $out;
    }

    private static function fieldKey(mixed $value, string $at): string
    {
        if (!is_string($value) || preg_match('/^[a-z0-9_\-]{1,128}$/i', $value) !== 1) {
            throw new \InvalidArgumentException("{$at} must be a question's key.");
        }

        return $value;
    }

    private static function clip(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }
}
