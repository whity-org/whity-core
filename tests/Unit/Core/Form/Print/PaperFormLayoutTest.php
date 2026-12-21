<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Form\Print;

use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Theme\FormPrintStyle;
use Whity\Core\Form\Print\FormPrintout;

/**
 * WHIT-1708: a printout that follows the organisation's own paper form.
 */
final class PaperFormLayoutTest extends TestCase
{
    private const IMAGE = ['src' => 'data:image/png;base64,iVBORw0KGgo=', 'alt' => 'Stamp'];

    private const STYLE = [
        'header' => 'official', 'officeDetails' => 'box', 'titleStyle' => 'boxed', 'sectionStyle' => 'capitals', 'questions' => 'paper',
        'empty' => 'printAll', 'font' => 'serif', 'answerStyle' => 'italic', 'pageNumbers' => 'short', 'answerColor' => '#0070C0', 'fillColor' => '#DFDFDF',
        'department' => ['en' => 'Purchasing office', 'ar' => 'دائرة المشتريات'],
        'prints' => ['form:supplier' => [
            'committee' => ['en' => 'Supplier committee'], 'approvalLabel' => ['en' => 'Supplier approval no.'],
            'control' => ['PO-F1, Rev. b', '', 'Date: 1/2/2026'], 'stamp' => true,
        ]],
        'footer' => ['qrEveryPage' => true], 'stamp' => self::IMAGE,
    ];

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function field(string $key, string $type, string $label, array $extra = []): array
    {
        return $extra + ['field_key' => $key, 'field_type' => $type, 'label' => ['en' => $label], 'help_text' => null, 'is_required' => true, 'options' => [], 'validation' => [], 'section_key' => 's', 'visible_when' => null];
    }

    /** @return list<array<string, mixed>> */
    private static function options(string ...$labels): array
    {
        return array_values(array_map(static fn (string $l): array => ['value' => strtolower($l), 'label' => ['en' => $l]], $labels));
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     * @param array<string, mixed> $style
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function build(array $fields, array $answers = [], array $style = [], array $extra = [], string $form = 'supplier'): array
    {
        return (new FormPrintout())->build($extra + [
            'lang' => 'en',
            'style' => FormPrintStyle::resolve($style + self::STYLE, true, 'form:' . $form),
            'workspace' => ['name' => 'Northwind Trading', 'nameAr' => 'نورث ويند', 'logo' => self::IMAGE['src']],
            'form' => ['title' => ['en' => 'Supplier form'], 'sections' => [['key' => 's', 'title' => ['en' => 'Company details']]], 'fields' => $fields],
            'answers' => $answers,
            'submission' => ['reference' => 'SUP-7', 'submittedAt' => '2026-11-02 09:00:00', 'submittedBy' => 'Awss Haddad'],
            'decision' => null,
            'link' => 'https://app.example/forms/responses/7',
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private static function rows(array $payload, string $type = 'paperRow'): array
    {
        return array_values(array_filter($payload['content'], static fn (array $b): bool => $b['type'] === $type));
    }

    public function testThePageCarriesTheOfficialHeaderAndTheControlFooter(): void
    {
        self::assertSame([], FormPrintStyle::errors(self::STYLE));
        $payload = $this->build([self::field('name', 'text', '1.1 Company name')], ['name' => 'Sunrise Foods']);

        self::assertSame('official', $payload['header']['layout']);
        self::assertSame(['Northwind Trading', 'نورث ويند'], [$payload['header']['startName'], $payload['header']['endName']]);
        self::assertSame('Purchasing office', $payload['header']['department']);
        self::assertSame(['PO-F1, Rev. b', 'Date: 1/2/2026'], $payload['footer']['lines']);
        self::assertSame('{{page}}-{{pages}}', $payload['footer']['page']);
        self::assertSame(self::IMAGE, $payload['footer']['stamp']);
        self::assertSame(['face' => 'serif', 'answerStyle' => 'italic', 'answerColor' => '#0070C0', 'fillColor' => '#DFDFDF'], array_intersect_key($payload['theme'], ['face' => 1, 'answerStyle' => 1, 'answerColor' => 1, 'fillColor' => 1]));
        self::assertNotContains('letterhead', array_column($payload['content'], 'type'));
        self::assertSame('SECTION 1: COMPANY DETAILS', self::rows($payload, 'formSection')[0]['title']);
        [$head, $answer] = self::rows($payload);
        self::assertSame(['1.1', 'Company name'], [$head['cells'][0]['number'], $head['cells'][0]['text']]);
        self::assertTrue($head['keepWithNext']);
        self::assertSame(['Sunrise Foods'], $answer['cells'][0]['paragraphs']);
    }

    /** A form's code and stamp are its own: another form prints neither. */
    public function testAnotherFormCarriesNoControlLinesStampOrCommittee(): void
    {
        $payload = $this->build([self::field('name', 'text', 'Name')], [], [], [], 'leave');
        self::assertSame([], $payload['footer']['lines']);
        self::assertArrayNotHasKey('stamp', $payload['footer']);
        self::assertSame('official', $payload['header']['layout']);
        $box = self::rows($payload, 'officeBox')[0];
        self::assertSame(['', 'Approval no.'], [$box['committee'], $box['rows'][1]['label']]);
        self::assertStringNotContainsString('PO-F1', (string) json_encode($payload));
    }

    /** Nothing the paper doesn't have: no byline, decision block, approvals list or word count. */
    public function testAPaperFormCarriesNothingOfOurOwn(): void
    {
        $payload = $this->build([self::field('about', 'textarea', '1.1 About', ['validation' => ['maxWords' => 50]])], ['about' => str_repeat('word ', 20)], ['longAnswers' => 'plain'], [
            'decision' => ['status' => 'rejected', 'decidedAt' => '2026-11-12', 'approvals' => [['name' => 'Emad Nasser', 'role' => 'Buyer', 'at' => '2026-11-11']], 'notCounted' => [['name' => 'Ibrahim Mansour', 'question' => null]]],
        ]);
        self::assertSame(['formTitle', 'officeBox', 'formSection', 'paperRow', 'paperRow'], array_column($payload['content'], 'type'));
        self::assertCount(2, self::rows($payload, 'officeBox')[0]['rows']);
        self::assertDoesNotMatchRegularExpression('/Whity|Nasser|Mansour|Awss|20 of 50/', (string) json_encode($payload['content']));
    }

    public function testAQuestionCanPrintInThePapersWordsOrNotAtAll(): void
    {
        $rows = self::rows($this->build([
            self::field('n', 'text', '1.1 What is your company called?', ['help_text' => 'As registered', 'validation' => ['printLabel' => ['en' => '1.1 Company name:'], 'printHelp' => 'Attach the registration.']]),
            self::field('x', 'text', 'Your account here', ['validation' => ['printOff' => true]]),
            self::field('y', 'text', 'Trade name'),
        ]));
        self::assertCount(4, $rows);
        self::assertSame(['kind' => 'head', 'number' => '1.1', 'text' => 'Company name:', 'guidance' => 'Attach the registration.'], $rows[0]['cells'][0]);
        self::assertArrayNotHasKey('number', $rows[2]['cells'][0], 'the form numbers its own questions');
    }

    public function testASectionSplitForTheScreenPrintsAsOne(): void
    {
        $in = static fn (string $key, string $section): array => self::field($key, 'text', $key, ['section_key' => $section, 'validation' => ['printGroup' => 'Attached documents']]);
        $payload = $this->build([$in('a', 's'), $in('b', 't')], [], [], ['form' => [
            'title' => 'F', 'sections' => [['key' => 's', 'title' => ['en' => 'Checklist (1 of 2)']], ['key' => 't', 'title' => ['en' => 'Checklist (2 of 2)']]],
            'fields' => [$in('a', 's'), $in('b', 't')],
        ]]);
        self::assertSame(['SECTION 1: CHECKLIST'], array_column(self::rows($payload, 'formSection'), 'title'));
        self::assertCount(1, array_filter(self::rows($payload), static fn (array $r): bool => $r['cells'][0]['kind'] === 'head'));
    }

    public function testARequiredDeclarationPrintsItsTextWithoutABox(): void
    {
        $declaration = self::field('d', 'checkbox', '8.1 Declaration', ['help_text' => str_repeat('I agree to the rules. ', 20)]);
        $rows = self::rows($this->build([$declaration], ['d' => true]));
        self::assertSame(['head', 'text'], [$rows[0]['cells'][0]['kind'], $rows[1]['cells'][0]['kind']]);
        self::assertCount(2, $rows);
        self::assertCount(3, self::rows($this->build([['is_required' => false] + $declaration], ['d' => true])), 'an optional one shows its box');
    }

    public function testArabicPutsItsOwnNameWhereTheTextStarts(): void
    {
        $payload = $this->build([self::field('name', 'text', '1.1 Company name')], [], [], ['lang' => 'ar']);

        self::assertSame('rtl', $payload['direction']);
        self::assertSame('نورث ويند', $payload['header']['startName']);
        self::assertSame('دائرة المشتريات', $payload['header']['department']);
    }

    /** The code leads to a page that asks for a sign-in until there is a public verification page. */
    public function testTheQrOpensTheResponseUntilTheDocumentCanBeVerified(): void
    {
        $fields = [self::field('name', 'text', 'Company name')];
        self::assertSame(['value' => 'https://app.example/forms/responses/7', 'caption' => 'Scan to open'], $this->build($fields)['footer']['qr']);

        $approved = $this->build($fields, [], [], [
            'verify' => ['url' => 'https://app.example/verify/abc', 'reference' => 'SUP-7'],
            'decision' => ['status' => 'approved', 'decidedAt' => '2026-11-12 10:00:00', 'approvals' => []],
        ]);
        self::assertSame('https://app.example/verify/abc', $approved['footer']['qr']['value']);
        self::assertSame('SUP-7', self::rows($approved, 'officeBox')[0]['rows'][1]['value'], 'the approval number is filled in');

        self::assertSame('', self::rows($this->build($fields), 'officeBox')[0]['rows'][1]['value'], 'and empty before');
        self::assertArrayNotHasKey('qr', $this->build($fields, [], ['footer' => []])['footer']);
        // The standard footer has it too, with no paper form.
        $plain = $this->build($fields, [], ['header' => 'letterhead', 'prints' => []]);
        self::assertSame('https://app.example/forms/responses/7', $plain['footer']['end']['qr']['value']);
    }

    public function testAGroupPairsItsShortAnswersAndPrintsALongOneAlone(): void
    {
        $group = ['validation' => ['printGroup' => ['en' => '1.3 Contact']]];
        $rows = self::rows($this->build([
            self::field('n', 'text', '1.3a Name', $group), self::field('p', 'text', '1.3b Phone', $group), self::field('a', 'textarea', '1.3c About', $group),
        ], ['n' => 'Awss Haddad', 'p' => '000', 'a' => 'We bake bread.']));

        self::assertSame(['1.3', 'Contact'], [$rows[0]['cells'][0]['number'], $rows[0]['cells'][0]['text']]);
        self::assertSame(['Name', 'Phone'], [$rows[1]['cells'][0]['text'], $rows[1]['cells'][2]['text']]);
        self::assertCount(2, $rows[2]['cells']);
        self::assertSame('About', $rows[2]['cells'][0]['text']);
    }

    public function testYesNoQuestionsAskedTogetherAreATableAndFilesMakeItAChecklist(): void
    {
        $yn = ['options' => self::options('Yes', 'No')];
        $ask = static fn (string $k, array $extra = []): array => self::field($k, 'select', "Question {$k}", $extra + $yn);
        $payload = $this->build([$ask('a'), $ask('b'), $ask('c')], ['a' => 'yes', 'b' => 'no', 'c' => 'yes']);
        $table = self::rows($payload, 'paperTable')[0];
        self::assertSame(['Item', 'Yes', 'No'], array_column($table['columns'], 'text'));
        self::assertTrue($table['rows'][0][1]['chosen']);
        self::assertTrue($table['rows'][1][2]['chosen']);

        // One question, and others that depend on it: not one table.
        $when = ['visible_when' => ['field' => 'a', 'equals' => 'yes']];
        self::assertSame([], self::rows($this->build([$ask('a'), $ask('b', $when), $ask('c', $when)]), 'paperTable'));

        $file = self::field('a_file', 'file', 'File', ['visible_when' => ['field' => 'a', 'equals' => 'yes']]);
        $list = self::rows($this->build([$ask('a'), $file], ['a' => 'yes', 'a_file' => [['name' => 'x.pdf']]]), 'paperTable')[0];
        self::assertSame(['Yes', 'No', 'N/A', 'Item', 'Attachment label'], array_column($list['columns'], 'text'));
        self::assertSame(['Attachment 1'], $list['rows'][0][4]['paragraphs']);
    }

    public function testChoicesPrintEveryOptionAndALongListTwoColumns(): void
    {
        $long = self::options('A', 'B', 'C', 'D', 'E', 'F', 'G');
        $rows = self::rows($this->build([
            self::field('s', 'select', 'Size', ['options' => self::options('Small', 'Large')]),
            self::field('m', 'multiselect', 'Goods', ['options' => $long]),
        ], ['s' => 'large', 'm' => ['b', 'g']]));

        self::assertSame([['text' => 'Small', 'chosen' => false], ['text' => 'Large', 'chosen' => true]], $rows[1]['cells'][0]['options']);
        $grid = array_slice($rows, 3);
        self::assertCount(4, $grid);
        self::assertSame([['A'], false, ['E'], false], [$grid[0]['cells'][0]['paragraphs'], $grid[0]['cells'][1]['chosen'], $grid[0]['cells'][2]['paragraphs'], $grid[0]['cells'][3]['chosen']]);
        self::assertTrue($grid[1]['cells'][1]['chosen']);
        self::assertTrue($grid[2]['cells'][3]['chosen']);
    }

    public function testQuestionsAskedOfOneListShareATable(): void
    {
        $group = ['validation' => ['printGroup' => ['en' => 'Data']], 'options' => self::options('Named', 'Coded', 'Anonymous')];
        $table = self::rows($this->build([self::field('in', 'multiselect', 'Collected', $group), self::field('out', 'multiselect', 'Stored', $group)], ['in' => ['named'], 'out' => ['coded']]), 'paperTable')[0];

        self::assertSame(['Item', 'Collected', 'Stored'], array_column($table['columns'], 'text'));
        self::assertTrue($table['rows'][0][1]['chosen']);
        self::assertTrue($table['rows'][1][2]['chosen']);
    }

    public function testARepeatingQuestionIsATableOrAWideOneCellsForEachEntry(): void
    {
        $columns = static fn (int $n): array => ['validation' => ['columns' => array_map(static fn (int $i): array => ['key' => "c{$i}", 'type' => 'text', 'label' => ['en' => "Column {$i}"]], range(1, $n))]];
        $narrow = self::rows($this->build([self::field('r', 'repeating', 'Rows', $columns(2))], ['r' => [['c1' => 'x', 'c2' => 'y']]]), 'paperTable')[0];
        self::assertSame(['x'], $narrow['rows'][0][0]['paragraphs']);

        $wide = $this->build([self::field('r', 'repeating', 'Rows', $columns(6))], ['r' => [['c1' => 'one'], ['c1' => 'two']]]);
        self::assertSame([], self::rows($wide, 'paperTable'));
        $starts = array_values(array_filter(self::rows($wide), static fn (array $r): bool => $r['start'] ?? false));
        self::assertCount(1, $starts, 'the second entry starts after a gap');
        self::assertSame(['two'], $starts[0]['cells'][1]['paragraphs']);
    }

    public function testEmptyQuestionsPrintAnEmptyCellOrSaySo(): void
    {
        $asked = [self::field('b', 'text', 'Trade name', ['visible_when' => ['field' => 'a', 'equals' => 'yes']])];
        self::assertSame([], self::rows($this->build($asked))[1]['cells'][0]['paragraphs']);
        self::assertSame([], self::rows($this->build($asked, [], ['empty' => 'collapseAndMark'])), 'never asked, not printed');
        self::assertSame(['Not answered'], self::rows($this->build([self::field('b', 'text', 'Trade name')], [], ['empty' => 'collapseAndMark']))[1]['cells'][0]['paragraphs']);
        // An optional signature nobody gave is left out either way.
        self::assertSame([], self::rows($this->build([self::field('s', 'signature', 'Witness', ['is_required' => false])])));
    }

    public function testTheRoutesStagesAreTheCommitteesBlocks(): void
    {
        $stage = static fn (bool $done): array => ['title' => 'Committee decision', 'by' => $done ? 'Amro Saleh' : null, 'at' => $done ? '2026-11-12' : null, 'rows' => [
            ['key' => 'decision', 'label' => 'Decision', 'value' => $done ? 'approved' : '', 'options' => [['text' => 'Approved', 'chosen' => $done], ['text' => 'Not approved', 'chosen' => false]]],
            ['key' => 'conditions', 'label' => 'Conditions', 'value' => '', 'options' => []],
        ]];
        $fields = [self::field('name', 'text', 'Company name')];

        $open = array_slice(self::rows($this->build($fields, [], [], ['stages' => [$stage(false)]])), 2);
        self::assertSame('Committee decision', $open[0]['cells'][0]['text']);
        self::assertFalse($open[2]['cells'][0]['options'][0]['chosen']);
        self::assertSame([], $open[4]['cells'][0]['paragraphs'], 'empty until somebody decides');

        $decision = ['status' => 'approved', 'decidedAt' => '2026-11-12', 'approvals' => [
            ['name' => 'Amro Saleh', 'role' => 'Committee decision', 'at' => '2026-11-12'],
            ['name' => 'Emad Nasser', 'role' => 'Buyer', 'at' => '2026-11-11'],
        ]];
        $done = $this->build($fields, [], [], ['stages' => [$stage(true)], 'decision' => $decision]);
        $rows = array_slice(self::rows($done), 2);
        self::assertTrue($rows[2]['cells'][0]['options'][0]['chosen']);
        self::assertSame([], $rows[4]['cells'][0]['paragraphs']);
        self::assertSame(['Date of decision', 'Amro Saleh'], [$rows[5]['cells'][0]['text'], $rows[5]['cells'][3]['text']]);
        self::assertStringNotContainsString('Emad Nasser', (string) json_encode($done), 'the paper has no list of approvals');
    }

    public function testACertificateWithoutTheOfficialHeaderKeepsItsOwnMargins(): void
    {
        $payload = $this->build([self::field('name', 'text', 'Company name')], [], ['header' => 'letterhead'], [
            'certificate' => ['title' => ['en' => 'Certificate']],
            'decision' => ['status' => 'approved', 'decidedAt' => '2026-11-12', 'approvals' => []],
        ]);

        self::assertSame(1, $payload['coverPages']);
        self::assertSame(['topMm' => 22, 'bottomMm' => 22], $payload['coverMargin']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'a colour by name' => [['answerColor' => 'blue'], 'form.answerColor'];
        yield 'text in another language' => [['department' => ['fr' => 'Achats']], 'form.department'];
        yield 'four control lines' => [['prints' => ['form:a' => ['control' => ['a', 'b', 'c', 'd']]]], 'form.prints.form:a.control'];
        yield 'control lines for every form' => [['control' => ['a']], 'form.control'];
        yield 'a print that is no form' => [['prints' => ['all' => []]], 'form.prints.all'];
        yield 'a stamp from the web' => [['stamp' => ['src' => 'https://example.com/s.png']], 'form.stamp'];
    }

    /** @param array<string, mixed> $form */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testRefusesWhatItCannotPrint(array $form, string $path): void
    {
        self::assertArrayHasKey($path, FormPrintStyle::errors($form));
    }

    public function testWithoutThePlanNoneOfItApplies(): void
    {
        $style = FormPrintStyle::resolve(self::STYLE, false, 'form:supplier');
        self::assertSame(['letterhead', 'stacked', 'sans'], [$style['header'], $style['questions'], $style['font']]);
        self::assertSame([null, null, [], []], [$style['stamp'], $style['answerColor'], $style['control'], $style['department']]);
    }
}
