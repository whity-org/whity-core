<?php

declare(strict_types=1);

namespace Whity\Tests\Unit\Core\Form\Print;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Form\Print\ApprovalCertificate;

/**
 * The approval certificate's options, set on a route template's final
 * document stage (`rule_config.certificate`).
 */
final class ApprovalCertificateTest extends TestCase
{
    public function testEveryOptionHasADefault(): void
    {
        self::assertSame([], ApprovalCertificate::config(null));
        self::assertSame([], ApprovalCertificate::config([]));
    }

    public function testATitleInBothLanguagesTheSubjectAndThePeople(): void
    {
        self::assertSame([
            'title' => ['en' => 'Certificate of Ethics Approval', 'ar' => 'شهادة الموافقة الأخلاقية'],
            'issuer' => ['en' => 'the Institutional Review Board'],
            'subject' => 'title',
            'rows' => [
                ['label' => ['en' => 'Applicant'], 'fields' => ['applicant_person']],
                ['label' => ['en' => 'Project period', 'ar' => 'مدة المشروع'], 'fields' => ['start', 'end']],
            ],
        ], ApprovalCertificate::config([
            'title' => ['en' => ' Certificate of Ethics Approval ', 'ar' => 'شهادة الموافقة الأخلاقية'],
            'issuer' => 'the Institutional Review Board',
            'subject' => 'title',
            'rows' => [
                ['label' => 'Applicant', 'field' => 'applicant_person'],
                ['label' => ['en' => 'Project period', 'ar' => 'مدة المشروع'], 'fields' => ['start', 'end']],
            ],
        ]));
    }

    public function testOneOrTwoPeopleWhoSignByHand(): void
    {
        $config = ApprovalCertificate::config(['signatures' => [
            ['label' => ['en' => 'Board secretary', 'ar' => 'أمين سر المجلس'], 'name' => ' Awss Haddad '],
            ['label' => 'Board chair', 'name' => ''],
        ]]);

        self::assertSame(['signatures' => [
            ['label' => ['en' => 'Board secretary', 'ar' => 'أمين سر المجلس'], 'name' => 'Awss Haddad'],
            ['label' => ['en' => 'Board chair']],
        ]], $config);
        self::assertSame($config, ApprovalCertificate::config($config), 'what was stored is accepted again');
        self::assertSame([], ApprovalCertificate::config(['signatures' => null]));
    }

    public function testHowLongTheApprovalIsValid(): void
    {
        self::assertSame(['valid_months' => 12], ApprovalCertificate::config(['valid_months' => 12]));
        self::assertSame([], ApprovalCertificate::config(['valid_months' => null]));
    }

    public function testTheFormalCertificatesOwnOptions(): void
    {
        $signer = ['label' => 'Committee member'];
        $config = ApprovalCertificate::config([
            'layout' => 'formal',
            'header' => ['Example University', ['field' => 'faculty']],
            'subject_label' => 'Research Title',
            'rows' => [
                ['label' => 'Category', 'text' => 'Human research'],
                ['label' => 'Student', 'field' => 'students', 'column' => 'name', 'plain' => true],
            ],
            'statement' => ['title' => 'Statement', 'paragraphs' => ['Reviewed.', ['ar' => 'روجع.']]],
            'signatures' => array_fill(0, 6, $signer),
        ]);

        self::assertSame('formal', $config['layout'] ?? null);
        self::assertSame([['en' => 'Example University'], ['field' => 'faculty']], $config['header'] ?? null);
        self::assertSame([
            ['label' => ['en' => 'Category'], 'text' => ['en' => 'Human research']],
            ['label' => ['en' => 'Student'], 'fields' => ['students'], 'column' => 'name', 'plain' => true],
        ], $config['rows'] ?? null);
        self::assertSame(['title' => ['en' => 'Statement'], 'paragraphs' => [['en' => 'Reviewed.'], ['ar' => 'روجع.']]], $config['statement'] ?? null);
        self::assertCount(6, $config['signatures'] ?? []);
        self::assertSame($config, ApprovalCertificate::config($config), 'what was stored is accepted again');
    }

    /** @return iterable<string, array{0: mixed, 1: string}> */
    public static function refused(): iterable
    {
        yield 'a list' => [['a'], 'must be an object'];
        yield 'an unknown option' => [['colour' => 'gold'], "no option 'colour'"];
        yield 'an empty title' => [['title' => ['en' => ' ']], 'must not be empty'];
        yield 'a title in another language' => [['title' => ['fr' => 'Certificat']], '{en, ar}'];
        yield 'a title too long to fit' => [['title' => str_repeat('a', ApprovalCertificate::TITLE_MAX + 1)], 'characters or fewer'];
        yield 'a subject that is no key' => [['subject' => 'Project title!'], "question's key"];
        yield 'too many rows' => [['rows' => array_fill(0, ApprovalCertificate::ROWS_MAX + 1, ['label' => 'x', 'field' => 'x'])], 'up to 4 rows'];
        yield 'a row naming no question' => [['rows' => [['label' => 'Applicant']]], 'must name one question'];
        $signer = ['label' => 'Chair'];
        yield 'nobody to sign' => [['signatures' => []], 'a list of 1 to 2'];
        yield 'three to sign' => [['signatures' => [$signer, $signer, $signer]], 'a list of 1 to 2'];
        yield 'signatures that are no list' => [['signatures' => $signer], 'a list of 1 to 2'];
        yield 'a signature with no role' => [['signatures' => [['name' => 'Awss Haddad']]], "signatures[0]'.label must be text"];
        yield 'a signature with an empty role' => [['signatures' => [['label' => ' ']]], 'must not be empty'];
        yield 'a role too long to fit' => [['signatures' => [['label' => str_repeat('a', ApprovalCertificate::SIGNATURE_LABEL_MAX + 1)]]], 'characters or fewer'];
        yield 'a name too long to fit' => [['signatures' => [$signer + ['name' => str_repeat('a', ApprovalCertificate::SIGNATURE_NAME_MAX + 1)]]], '64 characters or fewer'];
        yield 'a name that is no text' => [['signatures' => [$signer + ['name' => 7]]], '64 characters or fewer'];
        yield 'a drawn signature' => [['signatures' => [$signer + ['drawing' => 'x']]], '{label, name?}'];
        yield 'an unknown layout' => [['layout' => 'fancy'], 'must be formal'];
        yield 'a header without the formal layout' => [['header' => ['x']], 'needs the formal layout'];
        yield 'too many header lines' => [['layout' => 'formal', 'header' => ['a', 'b', 'c', 'd', 'e']], '1 to 4 lines'];
        yield 'a statement with no words' => [['layout' => 'formal', 'statement' => ['title' => 'x', 'paragraphs' => []]], '1 to 6 paragraphs'];
        yield 'seven to sign' => [['layout' => 'formal', 'signatures' => array_fill(0, 7, $signer)], 'a list of 1 to 6'];
        yield 'valid for no time' => [['valid_months' => 0], 'from 1 to 120'];
        yield 'valid for longer than fits' => [['valid_months' => ApprovalCertificate::VALID_MONTHS_MAX + 1], 'from 1 to 120'];
        yield 'a validity in words' => [['valid_months' => '12'], 'whole number of months'];
        yield 'a row naming three' => [['rows' => [['label' => 'Period', 'fields' => ['a', 'b', 'c']]]], 'must name one question'];
    }

    #[DataProvider('refused')]
    public function testRefusesWhatCannotPrint(mixed $config, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ApprovalCertificate::config($config);
    }
}
