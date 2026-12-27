<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Form\Print;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Theme\FormPrintStyle;
use Whity\Core\Form\Print\FormPrintout;
use Whity\Core\Form\Print\PaperTemplate;

/**
 * WHIT-2158: a printout drawn cell by cell from the organisation's paper form.
 */
final class PaperTemplateTest extends TestCase
{
    private const LAYOUT = [
        'skip' => ['agree'],
        'items' => [
            ['office' => ['committee' => 'Supplier committee', 'label' => 'Office use only', 'rows' => [
                ['label' => 'Received:', 'value' => '{submission.date}'], ['label' => 'Approval no:', 'hint' => '(filled later)', 'value' => '{approval.number}'],
            ]]],
            ['section' => 'PART 1: THE COMPANY'],
            ['cells' => [['look' => 'head', 'lines' => ['**1.1 Name:**', '<<As registered.>>']]]],
            ['cells' => [['look' => 'answer', 'lines' => ['{name}']]]],
            ['note' => 'Tell us when this changes.'],
            ['start' => true, 'cells' => [['look' => 'text', 'w' => 60, 'lines' => ['Flour']], ['w' => 40, 'centre' => true, 'lines' => ['[[goods=flour]]']]]],
            ['cells' => [['lines' => ['[[goods=other]] Other, please specify: {other|......}', '?Certificate: {attachment:proof}', '{?organic=yes:X}']]]],
            ['each' => 'people', 'min' => 2, 'items' => [['cells' => [['look' => 'label', 'lines' => ['Name']], ['look' => 'answer', 'lines' => ['{.name|nobody}']]]]]],
            ['cells' => [['lines' => ['{visits[day=mon].time}']], ['lines' => ['{visits[day=tue].time}']]]],
            ['if' => 'signed', 'cells' => [['lines' => ['{signed.name}']], ['lines' => ['{signed.date}']], ['sign' => 'signed']]],
            ['cells' => [['look' => 'label', 'w' => 30, 'lines' => ['For the oven']], ['w' => 70, 'rows' => [
                [['w' => 50, 'lines' => ['Brand']], ['w' => 50, 'look' => 'answer', 'lines' => ['{brand}']]],
                [['w' => 50, 'lines' => ['Size']], ['w' => 50, 'look' => 'answer', 'lines' => ['{size|......}']]],
            ]]]],
            ['cells' => [['lines' => ['[[decision=approved]] Approved']], ['lines' => ['{decision.conditions|......}']], ['lines' => ['{office:advice|......} {office:advice.by}']]]],
        ],
    ];

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function field(string $key, string $type = 'text', array $extra = []): array
    {
        return $extra + ['field_key' => $key, 'field_type' => $type, 'label' => ['en' => "Question {$key}"], 'help_text' => null, 'is_required' => false, 'options' => [], 'validation' => [], 'section_key' => null, 'visible_when' => null];
    }

    /**
     * @param array<string, mixed> $answers
     * @param array<string, mixed> $extra
     * @return list<array<string, mixed>>
     */
    private function content(array $answers = [], array $extra = []): array
    {
        $option = static fn (string $v): array => ['value' => $v, 'label' => ['en' => ucfirst($v)]];
        $payload = (new FormPrintout())->build($extra + [
            'lang' => 'en',
            'style' => FormPrintStyle::resolve(['questions' => 'paper', 'officeDetails' => 'box', 'titleStyle' => 'boxed', 'prints' => ['form:supplier' => ['layout' => self::LAYOUT]]], true, 'form:supplier'),
            'workspace' => ['name' => 'Example Bakery', 'nameAr' => null, 'logo' => null],
            'form' => ['title' => ['en' => 'Supplier form'], 'sections' => [], 'fields' => [
                self::field('name', 'textarea'), self::field('goods', 'multi_choice', ['options' => [$option('flour'), $option('other')]]), self::field('other'),
                self::field('proof', 'file'), self::field('organic', 'yes_no'),
                self::field('people', 'repeater', ['validation' => ['columns' => [['key' => 'name', 'type' => 'text', 'label' => ['en' => 'Name']]]]]),
                self::field('visits', 'repeater', ['validation' => ['columns' => [['key' => 'day', 'type' => 'text', 'label' => ['en' => 'Day']], ['key' => 'time', 'type' => 'text', 'label' => ['en' => 'Time']]]]]),
                self::field('signed', 'signature'), self::field('brand', 'textarea'), self::field('size'), self::field('agree', 'checkbox'), self::field('extra'),
            ]],
            'answers' => $answers,
            'submission' => ['reference' => 'SUP-7', 'submittedAt' => '2026-11-02 09:00:00', 'submittedBy' => 'Awss Haddad'],
            'decision' => null,
        ]);

        return $payload['content'];
    }

    /**
     * What each row says: `[x]` and `[ ]` for the boxes, `|` between cells.
     *
     * @param list<array<string, mixed>> $content
     * @return list<string>
     */
    private static function rows(array $content): array
    {
        $cell = static function (array $c) use (&$cell): string {
            if ($c['kind'] === 'stack') {
                return implode(' / ', array_map(static fn (array $row): string => implode(' = ', array_map($cell, $row)), $c['rows']));
            }

            return implode("\n", array_map(static fn (array $p): string => implode('', array_map(
                static fn (array $r): string => isset($r['chosen']) ? ($r['chosen'] ? '[x]' : '[ ]') : $r['text'],
                $p['runs'],
            )), $c['paragraphs'] ?? [])) . (isset($c['drawing']) ? '~' : ($c['text'] ?? ''));
        };

        return array_values(array_map(
            static fn (array $b): string => implode(' | ', array_map($cell, $b['cells'])),
            array_filter($content, static fn (array $b): bool => $b['type'] === 'paperRow'),
        ));
    }

    public function testAnswersGoWhereThePaperHasThem(): void
    {
        $content = $this->content([
            'name' => "Example Bakery\nand friends", 'goods' => ['other'], 'other' => 'Salt', 'proof' => ['a', 'b'], 'organic' => 'yes',
            'people' => [['name' => 'Ahmad Khalil']], 'visits' => [['day' => 'tue', 'time' => '9:00']],
            'signed' => ['name' => 'Emad Nasser', 'signed_at' => '2026-11-01 08:00:00'], 'brand' => 'Hot', 'agree' => true,
        ], [
            'decision' => ['status' => 'approved', 'decidedAt' => '2026-11-09 10:00:00', 'conditions' => 'Yearly check'],
            'stages' => [['title' => 'Advice', 'by' => 'Ibrahim Mansour', 'at' => '2026-11-08 10:00:00', 'note' => '', 'rows' => [['key' => 'advice', 'label' => 'Advice', 'value' => 'Good', 'options' => []]]]],
        ]);
        self::assertSame([
            "1.1 Name:\nAs registered.", "Example Bakery\nand friends", 'Flour | [ ]',
            "[x] Other, please specify: Salt\nCertificate: Attachment 1, Attachment 2\nX", 'Name | Ahmad Khalil', 'Name | nobody', ' | 9:00',
            'Emad Nasser | 1 Nov 2026 | Emad Nasser', 'For the oven | Brand = Hot / Size = ......',
            '[x] Approved | Yearly check | Good Ibrahim Mansour',
        ], self::rows($content));
        self::assertSame(['officeBox', 'formSection', 'formNote'], array_values(array_unique(array_filter(array_column($content, 'type'), static fn (string $t): bool => in_array($t, ['officeBox', 'officeStrip', 'formSection', 'formNote'], true)))));
        $box = array_values(array_filter($content, static fn (array $b): bool => $b['type'] === 'officeBox'))[0];
        self::assertSame(['2 Nov 2026', 'SUP-7'], array_column($box['rows'], 'value'));
    }

    public function testAnEmptyFormPrintsAsTheEmptyPaper(): void
    {
        $rows = self::rows($this->content());
        self::assertContains("[ ] Other, please specify: ......", array_map('trim', $rows));
        self::assertSame(2, count(array_keys($rows, 'Name | nobody', true)));
        self::assertNotContains('Emad Nasser', $rows);
        self::assertContains('[ ] Approved | ...... | ...... ', $rows);
    }

    /** An answer the paper has no place for is printed, never dropped. */
    public function testWhatHasNoPlaceOnThePaperPrintsAfterIt(): void
    {
        $with = json_encode($this->content(['extra' => 'Closed on Fridays', 'agree' => true]), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Further answers', $with);
        self::assertStringContainsString('Closed on Fridays', $with);
        self::assertStringNotContainsString('Question agree', $with, 'left out on purpose');
        self::assertStringNotContainsString('Further answers', json_encode($this->content(['name' => 'x']), JSON_THROW_ON_ERROR));
    }

    /** One row never splits, so a long answer beside a label takes rows of its own. */
    public function testALongAnswerInsideACellCanGoOnToTheNextPage(): void
    {
        $rows = array_values(array_filter($this->content(['brand' => str_repeat('Long words. ', 60)]), static fn (array $b): bool => $b['type'] === 'paperRow'));
        $oven = array_values(array_filter($rows, static fn (array $b): bool => count($b['cells']) === 3 && ($b['cells'][0]['look'] ?? '') === 'label'));
        self::assertCount(2, $oven);
        self::assertSame([30, 35.0, 35.0], array_column($oven[0]['cells'], 'width'));
        self::assertSame([], $oven[1]['cells'][0]['paragraphs']);
    }

    public function testKnowsWhichQuestionsItPlaces(): void
    {
        $placed = PaperTemplate::placed(self::LAYOUT);
        sort($placed);
        self::assertSame(['agree', 'brand', 'goods', 'name', 'organic', 'other', 'people', 'proof', 'signed', 'size', 'visits'], $placed);
    }

    #[DataProvider('mistakes')]
    public function testSaysWhatIsWrong(mixed $layout, string $says): void
    {
        self::assertStringContainsString($says, (string) PaperTemplate::error($layout));
        self::assertArrayHasKey('form.prints.form:supplier.layout', FormPrintStyle::errors(['prints' => ['form:supplier' => ['layout' => $layout]]]));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function mistakes(): iterable
    {
        yield 'not an object' => ['x', 'items'];
        yield 'no items' => [['items' => []], 'items must be a list'];
        yield 'a word it does not know' => [['items' => [['picture' => 'x']]], 'items[0]'];
        yield 'two things at once' => [['items' => [['note' => 'x', 'section' => 'y']]], 'items[0]'];
        yield 'a language' => [['lang' => 'fr', 'items' => [['note' => 'x']]], 'lang'];
        yield 'a look' => [['items' => [['cells' => [['look' => 'red']]]]], 'items[0].cells[0]'];
        yield 'a width' => [['items' => [['cells' => [['w' => 0]]]]], 'items[0].cells[0]'];
        yield 'a repeat inside a repeat' => [['items' => [['each' => 'a', 'items' => [['each' => 'b', 'items' => [['note' => 'x']]]]]]], 'not inside another'];
        yield 'rows inside rows' => [['items' => [['cells' => [['rows' => [[['rows' => [[['lines' => ['x']]]]]]]]]]]], "not inside another cell's rows"];
    }

    public function testALayoutIsValidAndBelongsToOneForm(): void
    {
        $form = ['prints' => ['form:supplier' => ['layout' => self::LAYOUT]]];
        self::assertSame([], FormPrintStyle::errors($form));
        self::assertSame(self::LAYOUT, FormPrintStyle::resolve($form, true, 'form:supplier')['layout']);
        self::assertNull(FormPrintStyle::resolve($form, true, 'form:other')['layout']);
    }
}
