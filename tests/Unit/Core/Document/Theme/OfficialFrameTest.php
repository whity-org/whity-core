<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\Theme;

use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Theme\FormPrintStyle;
use Whity\Core\Document\Theme\OfficialFrame;
use Whity\Core\Form\Print\FormPrintout;

/** WHIT-1708: an official paper's page frame on everything a workspace prints. */
final class OfficialFrameTest extends TestCase
{
    private const IMAGE = ['src' => 'data:image/png;base64,iVBORw0KGgo=', 'alt' => 'mark'];

    private const FORM = [
        'header' => 'official', 'titleStyle' => 'boxed', 'font' => 'serif', 'answerColor' => '#0070C0', 'pageNumbers' => 'short',
        'department' => ['en' => 'Procurement', 'ar' => 'المشتريات'],
        'stamp' => self::IMAGE, 'marks' => [self::IMAGE],
        'prints' => [
            'form:supplier' => ['control' => ['PO-F1'], 'stamp' => true],
            'template:5' => ['control' => ['PO-L2, Rev. a'], 'stamp' => true],
        ],
    ];

    private const WORKSPACE = ['name' => 'Northwind Trading', 'nameAr' => 'نورث ويند', 'logo' => null];

    /** @return array<string, mixed> */
    private static function letter(float $width = 210.0): array
    {
        return [
            'title' => 'Supplier letter', 'direction' => 'ltr',
            'page' => ['widthMm' => $width, 'heightMm' => 297.0, 'margin' => ['topMm' => 16, 'rightMm' => 16, 'bottomMm' => 16, 'leftMm' => 16]],
            'content' => [['type' => 'letterhead', 'start' => ['name' => 'Northwind Trading'], 'end' => ['title' => 'Supplier letter']], ['type' => 'paragraph', 'text' => 'Hello']],
            'header' => ['start' => 'Northwind Trading', 'fromPage' => 2],
            'footer' => ['start' => 'Page {{page}} of {{pages}}'],
        ];
    }

    public function testADocumentTakesTheFrameAndKeepsWhatItsLetterheadSaid(): void
    {
        $style = FormPrintStyle::resolve(self::FORM, true, 'template:5');
        $out = OfficialFrame::around(self::letter(), $style, self::WORKSPACE, 'en', ['reference' => 'LET-7', 'date' => '2 November 2026', 'lines' => ['12 Example Road', 'Tax no. 123']]);

        self::assertSame(['formTitle', 'formNote', 'paperRow', 'paragraph'], array_column($out['content'], 'type'));
        self::assertSame('boxed', $out['content'][0]['style']);
        self::assertSame('12 Example Road · Tax no. 123', $out['content'][1]['text']);
        self::assertSame([['LET-7'], ['2 November 2026']], array_column($out['content'][2]['cells'], 'paragraphs'));
        self::assertSame(['layout' => 'official', 'startName' => 'Northwind Trading', 'endName' => 'نورث ويند', 'department' => 'Procurement'], $out['header']);
        self::assertSame(['PO-L2, Rev. a'], $out['footer']['lines']);
        self::assertSame('{{page}}-{{pages}}', $out['footer']['page']);
        self::assertArrayHasKey('stamp', $out['footer']);
        self::assertSame(['face' => 'serif', 'answerColor' => '#0070C0', 'grid' => true], $out['theme']);
        self::assertSame(OfficialFrame::MARGIN, $out['page']['margin']);
    }

    public function testNoDocumentCarriesAnotherOnesCodeOrStamp(): void
    {
        foreach ([null, 'certificate', 'template:6'] as $print) {
            $out = OfficialFrame::around(self::letter(), FormPrintStyle::resolve(self::FORM, true, $print), self::WORKSPACE, 'en');
            self::assertSame([], $out['footer']['lines']);
            self::assertArrayNotHasKey('stamp', $out['footer']);
            self::assertNotSame([], $out['footer']['marks']);
        }
    }

    public function testWithoutTheOfficialHeaderOrTheRoomADocumentPrintsAsBefore(): void
    {
        self::assertSame(self::letter(), OfficialFrame::around(self::letter(), FormPrintStyle::resolve(null, true), self::WORKSPACE, 'en'));
        self::assertSame(self::letter(), OfficialFrame::around(self::letter(), FormPrintStyle::resolve(self::FORM, false), self::WORKSPACE, 'en'));
        self::assertSame(self::letter(148.0), OfficialFrame::around(self::letter(148.0), FormPrintStyle::resolve(self::FORM, true), self::WORKSPACE, 'en'));
    }

    public function testTheVerificationCodeSitsInTheFrameOrAtTheEndAsBefore(): void
    {
        $framed = OfficialFrame::around(self::letter(), FormPrintStyle::resolve(self::FORM, true), self::WORKSPACE, 'ar');
        $with = OfficialFrame::withQr($framed, 'https://app.example/verify/abc', 'ABC');
        self::assertSame(['value' => 'https://app.example/verify/abc', 'caption' => 'امسح للتحقق'], $with['footer']['qr']);
        self::assertSame($framed['content'], $with['content']);
        self::assertSame('نورث ويند', $with['header']['startName']);

        $plain = OfficialFrame::withQr(self::letter(), 'https://app.example/verify/abc', 'ABC');
        self::assertSame(['type' => 'qr', 'value' => 'https://app.example/verify/abc', 'reference' => 'ABC'], $plain['content'][2]);
    }

    public function testTheCertificateTakesTheFrameWithItsOwnDetails(): void
    {
        $build = static fn (?array $form): array => (new FormPrintout())->build([
            'lang' => 'en',
            'style' => FormPrintStyle::resolve($form, true, 'form:supplier'),
            'certificateStyle' => FormPrintStyle::resolve($form, true, 'certificate'),
            'marks' => [self::IMAGE],
            'workspace' => self::WORKSPACE,
            'form' => ['title' => ['en' => 'Supplier form'], 'sections' => [], 'fields' => []],
            'answers' => [],
            'submission' => ['reference' => 'SUP-7', 'submittedAt' => '2026-11-02 09:00:00', 'submittedBy' => 'Awss Haddad'],
            'decision' => ['status' => 'approved', 'word' => 'Approved', 'decidedAt' => '2026-11-03', 'approvals' => []],
            'verify' => ['url' => 'https://app.example/verify/abc', 'reference' => 'ABC'],
            'certificate' => ['signatures' => [['label' => ['en' => 'Director']]]],
        ]);

        $out = $build(self::FORM);
        self::assertSame(['formTitle', 'paragraph', 'paperRow', 'decisionBlock', 'signByHand', 'pageBreak'], array_slice(array_column($out['content'], 'type'), 0, 6));
        self::assertSame('Supplier form', $out['content'][2]['cells'][1]['paragraphs'][0]);
        self::assertSame('official', $out['coverHeader']['layout']);
        self::assertSame([], $out['coverFooter']['lines']);
        self::assertArrayNotHasKey('stamp', $out['coverFooter']);
        self::assertArrayNotHasKey('qr', $out['coverFooter'], 'its code is on the page already');
        self::assertSame(['PO-F1'], $out['footer']['lines']);
        self::assertTrue($out['theme']['grid']);
        self::assertArrayNotHasKey('coverMargin', $out);

        $standard = $build(null);
        self::assertSame('letterhead', $standard['content'][0]['type']);
        self::assertSame([], array_intersect(['coverHeader', 'coverFooter', 'theme'], array_keys($standard)));
    }
}
