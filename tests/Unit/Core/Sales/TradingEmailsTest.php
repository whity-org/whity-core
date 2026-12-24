<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Sales;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Tests\Unit\Core\Mail\CapturingMailer;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Sales\TradingEmails;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * The trading emails (WHIT-1323, design section 34 §5, TR.2-TR.4): the words
 * of `handoff/emails/` in English and Arabic, one main button, amounts in the
 * row's currency, and the workspace's switch for each.
 */
final class TradingEmailsTest extends TestCase
{
    private const TENANT = 1;

    private PDO $pdo;
    private CapturingMailer $mailer;
    private SettingsService $settings;
    private TradingEmails $emails;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setGlobal('site_name', 'Example Bakery');
        $this->mailer = new CapturingMailer();
        $sender = new BrandedEmailSender($this->mailer, new EmailLayout(), $this->settings);
        $sender->useGate(new EmailGate($this->settings, $this->pdo));
        $this->emails = new TradingEmails($sender, $this->settings);
    }

    public function testAQuoteHasItsTotalItsDateAndOneButtonToAccept(): void
    {
        self::assertTrue($this->emails->quote(self::TENANT, 'cafe@example.test', $this->quote(), 'https://app.example.test/quote/abc'));

        [$to, $subject, $text] = $this->mailer->sent[0];
        self::assertSame('cafe@example.test', $to);
        self::assertSame('Quote QUO-0318 from Example Bakery', $subject);
        self::assertStringContainsString('Your quote, Example Café', $text);
        self::assertStringContainsString('As promised, here is our quote for Birthday cake.', $text);
        self::assertStringContainsString('$139.20', $text);
        self::assertStringContainsString('21 December 2026', $text);
        self::assertStringContainsString('Review and accept: https://app.example.test/quote/abc', $text);
    }

    public function testInArabicTheWordsAreArabicAndTheAmountStaysLeftToRight(): void
    {
        $this->settings->setTenant(self::TENANT, SettingsRegistry::LOCALE, 'ar');

        self::assertTrue($this->emails->quote(self::TENANT, 'cafe@example.test', $this->quote(), 'https://app.example.test/quote/abc'));

        [, $subject, $text] = $this->mailer->sent[0];
        self::assertSame('عرض السعر QUO-0318 من Example Bakery', $subject);
        self::assertStringContainsString('راجع واقبل', $text);
        self::assertStringContainsString("\u{2066}\$139.20\u{2069}", $text);
        self::assertStringContainsString('21 ديسمبر 2026', $text, 'no country is known');

        $this->settings->setTenant(self::TENANT, SettingsRegistry::TIMEZONE, 'Asia/Amman');
        self::assertTrue($this->emails->quote(self::TENANT, 'cafe@example.test', $this->quote(), 'https://app.example.test/quote/abc'));
        self::assertStringContainsString('21 كانون الأول 2026', $this->mailer->sent[1][2]);
    }

    public function testAProposalSaysWhatItIsItsTotalAndThatPhasesAreAcceptedOneByOne(): void
    {
        $proposal = ['number' => 'PRP-0042', 'title' => 'Ordering app', 'customer' => 'Ibrahim Mansour', 'language' => 'en', 'phases' => 2, 'total_minor' => 1595000, 'currency' => 'JOD', 'valid_until' => '2026-12-13'];
        self::assertTrue($this->emails->proposal(self::TENANT, 'ibrahim@example.test', $proposal, 'https://app.example.test/proposal/abc'));
        self::assertTrue($this->emails->proposal(self::TENANT, 'ibrahim@example.test', ['language' => 'ar', 'phases' => 1] + $proposal, 'https://app.example.test/proposal/abc'));

        [, $subject, $text] = $this->mailer->sent[0];
        self::assertSame('Proposal PRP-0042 from Example Bakery', $subject);
        foreach (['Ordering app', 'JOD 1,595.000', '13 December 2026', 'Each phase is accepted on its own', 'Review and accept: https://app.example.test/proposal/abc'] as $words) {
            self::assertStringContainsString($words, $text);
        }
        self::assertStringContainsString('راجع واقبل', $this->mailer->sent[1][2]);
        self::assertStringNotContainsString('كل مرحلة', $this->mailer->sent[1][2], 'one phase needs no explaining');
    }

    /** WHIT-1536: a proposal in both languages is written in both, the workspace's first. */
    public function testAProposalInBothLanguagesIsWrittenInBoth(): void
    {
        $proposal = ['number' => 'PRP-0001', 'title' => 'Staff health 2027', 'customer' => 'Sara Haddad', 'language' => 'both', 'phases' => 1, 'total_minor' => 208800, 'currency' => 'USD', 'valid_until' => '2026-12-16'];
        self::assertTrue($this->emails->proposal(self::TENANT, 'sara@example.test', $proposal, 'https://app.example.test/proposal/abc'));

        [, $subject, $text] = $this->mailer->sent[0];
        self::assertSame('Proposal PRP-0001 from Example Bakery · عرض المشروع PRP-0001 من Example Bakery', $subject);
        foreach (['Hello Sara Haddad', 'مرحبًا Sara Haddad', 'Review and accept', 'راجع واقبل', '$2,088.00', '16 December 2026'] as $words) {
            self::assertStringContainsString($words, $text);
        }

        $this->settings->setTenant(self::TENANT, SettingsRegistry::LOCALE, 'ar');
        self::assertTrue($this->emails->proposal(self::TENANT, 'sara@example.test', $proposal, 'https://app.example.test/proposal/abc'));
        self::assertStringStartsWith('عرض المشروع PRP-0001', $this->mailer->sent[1][1], 'the workspace language leads');
        self::assertStringContainsString('Hello Sara Haddad', $this->mailer->sent[1][2]);
    }

    /**
     * WHIT-1536: a workspace that named nothing of its own, on an instance that
     * kept Whity's default name, sends as itself, not as "Whity".
     */
    public function testAWorkspaceWithNoSiteNameSendsAsItself(): void
    {
        $this->settings->setGlobal('site_name', 'Whity');
        $sender = new BrandedEmailSender($this->mailer, new EmailLayout(), $this->settings);
        $sender->useGate(new EmailGate($this->settings, $this->pdo));
        $sender->useBranding(new \Whity\Core\Branding\BrandingService($this->settings));
        $sender->useWorkspaceNames(new \Whity\Core\Document\Print\WorkspaceName($this->pdo));
        $emails = new TradingEmails($sender, $this->settings);

        $proposal = ['number' => 'PRP-0001', 'title' => 'Staff health 2027', 'customer' => 'Sara Haddad', 'language' => 'en', 'phases' => 1, 'total_minor' => 208800, 'currency' => 'USD', 'valid_until' => '2026-12-16'];
        self::assertTrue($emails->proposal(self::TENANT, 'sara@example.test', $proposal, 'https://app.example.test/proposal/abc'));
        self::assertSame('Proposal PRP-0001 from Example Bakery', $this->mailer->sent[0][1]);
        self::assertStringStartsWith('Example Bakery', $this->mailer->sent[0][2]);

        // An operator's own name still wins.
        $this->settings->setGlobal('site_name', 'Example Hosting');
        self::assertTrue($emails->proposal(self::TENANT, 'sara@example.test', $proposal, 'https://app.example.test/proposal/abc'));
        self::assertSame('Proposal PRP-0001 from Example Hosting', $this->mailer->sent[1][1]);
    }

    public function testAnInvoiceOffersPayNowOnlyWithAPaymentLink(): void
    {
        $invoice = ['number' => 'INV-1042', 'customer' => 'Example Clinic', 'total_minor' => 301600, 'currency' => 'JOD', 'due_date' => '2026-12-05'];

        self::assertTrue($this->emails->invoice(self::TENANT, 'clinic@example.test', $invoice, 'https://app.example.test/i/1'));
        self::assertTrue($this->emails->invoice(self::TENANT, 'clinic@example.test', $invoice, 'https://app.example.test/i/1', 'https://pay.example.test/x'));

        self::assertStringContainsString('View the invoice: https://app.example.test/i/1', $this->mailer->sent[0][2]);
        self::assertStringContainsString('Pay now: https://pay.example.test/x', $this->mailer->sent[1][2]);
        self::assertStringContainsString('JOD 301.600', $this->mailer->sent[0][1], 'the subject carries the total in its own currency');
    }

    public function testAReminderAssumesTheyMayHavePaid(): void
    {
        $invoice = ['number' => 'INV-1042', 'customer' => 'Example Clinic', 'total_minor' => 30160, 'currency' => 'USD', 'due_date' => '2026-11-10'];

        self::assertTrue($this->emails->reminder(self::TENANT, 'clinic@example.test', $invoice, 'https://app.example.test/i/1'));
        self::assertStringContainsString("If you've already paid, thank you, and please ignore this.", $this->mailer->sent[0][2]);
    }

    public function testAReceiptThanksForThePayment(): void
    {
        $payment = ['amount_minor' => 20300, 'currency' => 'USD', 'for' => 'INV-1042', 'paid_on' => '2026-11-21', 'method' => 'cliq'];

        self::assertTrue($this->emails->receipt(self::TENANT, 'clinic@example.test', $payment));
        self::assertSame('Thank you: we received $203.00', $this->mailer->sent[0][1]);
        self::assertStringContainsString('CliQ', $this->mailer->sent[0][2]);
    }

    public function testTheWorkspaceCanTurnEachOneOff(): void
    {
        $this->settings->setTenant(self::TENANT, SettingsRegistry::SALES_EMAIL_QUOTE, 'false');

        self::assertFalse($this->emails->quote(self::TENANT, 'cafe@example.test', $this->quote(), 'https://app.example.test/quote/abc'));
        self::assertSame([], $this->mailer->sent);
        self::assertTrue($this->emails->enabled(self::TENANT, TradingEmails::INVOICE), 'the others stay on');
    }

    public function testAnInvoiceAPersonSendsGoesWhenTheAutomaticOneIsOffInTheLanguageTheyChose(): void
    {
        $this->settings->setTenant(self::TENANT, SettingsRegistry::SALES_EMAIL_INVOICE, 'false');
        $invoice = ['number' => 'INV-1042', 'customer' => 'Example Clinic', 'total_minor' => 301600, 'currency' => 'JOD', 'due_date' => '2026-12-05'];

        self::assertFalse($this->emails->invoice(self::TENANT, 'clinic@example.test', $invoice, 'https://app.example.test/i/1'), 'the automatic one stays off');
        self::assertTrue($this->emails->invoice(self::TENANT, 'clinic@example.test', $invoice, 'https://app.example.test/@example-bakery/bills/invoices/7', asked: true, language: 'ar'));

        [, $subject, $text] = $this->mailer->sent[0];
        self::assertSame("فاتورة INV-1042 من Example Bakery: \u{2066}JOD 301.600\u{2069}", $subject);
        self::assertStringContainsString('اعرض الفاتورة: https://app.example.test/@example-bakery/bills/invoices/7', $text);

        self::assertTrue($this->emails->invoice(self::TENANT, 'clinic@example.test', $invoice, '', asked: true, language: 'en'));
        self::assertStringNotContainsString('View the invoice', $this->mailer->sent[1][2], 'no customer area, no button');
    }

    public function testNoEmailIsSentToSomethingThatIsNotAnAddress(): void
    {
        self::assertFalse($this->emails->quote(self::TENANT, 'not an address', $this->quote(), 'https://app.example.test/quote/abc'));
        self::assertSame([], $this->mailer->sent);
    }

    /** @return array{number: string, customer: string, what: string, total_minor: int, currency: string, valid_until: string} */
    private function quote(): array
    {
        return ['number' => 'QUO-0318', 'customer' => 'Example Café', 'what' => 'Birthday cake', 'total_minor' => 13920, 'currency' => 'USD', 'valid_until' => '2026-12-21'];
    }
}
