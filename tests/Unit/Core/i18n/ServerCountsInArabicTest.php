<?php

declare(strict_types=1);

namespace Tests\Unit\Core\i18n;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Tests\Unit\Core\Mail\CapturingMailer;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentRepository;
use Whity\Core\Agent\AgentStatsRepository;
use Whity\Core\Chat\ChatPushNotifier;
use Whity\Core\Chat\Invites\ChatListInviteMailer;
use Whity\Core\Chat\PrivateChats\PrivateChatWords;
use Whity\Core\CustomerArea\CustomerAccountInviteMailer;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Form\Print\FormPrintLabels;
use Whity\Core\i18n\Language;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepositoryInterface;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\Translation;
use Whity\Core\i18n\TranslationRepositoryInterface;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\PlanLimitMailer;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\AgentEmailNotifier;
use Whity\Core\Notification\Jobs\AgentDailySummaryJob;
use Whity\Core\Notification\Push\PushPayload;
use Whity\Core\Proposals\Print\ProposalFacts;
use Whity\Core\Report\ReportAssembler;
use Whity\Core\Report\ReportColumn;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContextInterface;
use Whity\Core\Workspace\Templates\TemplateSetup;
use Whity\Http\Validation\Messages;
use Whity\Sdk\Render\DocumentRenderer;

/**
 * #3481: what the server writes with a count in it, made for real in Arabic and
 * read whole. The going-quiet notice and a proposal's quote are checked with their
 * own fixtures, in `PipelineReportsRealEngineTest` and `ProposalsRealEngineTest`.
 */
final class ServerCountsInArabicTest extends TestCase
{
    /**
     * @param array<int, string> $expected
     * @param \Closure(int): string $write
     */
    private static function reads(array $expected, \Closure $write): void
    {
        foreach ($expected as $n => $words) {
            self::assertSame($words, $write($n), "for {$n}");
        }
    }

    public function testAPushAboutNewMessages(): void
    {
        self::reads([
            1 => 'رسالة جديدة في #المخبز',
            2 => 'رسالتان جديدتان في #المخبز',
            5 => '5 رسائل جديدة في #المخبز',
            11 => '11 رسالة جديدة في #المخبز',
            100 => '100 رسالة جديدة في #المخبز',
        ], static fn (int $n): string => ChatPushNotifier::subject(true, 'المخبز', 'Amal', $n, false)[1]);
        self::assertSame('رسالتان جديدتان من {n}', ChatPushNotifier::subject(false, '', '{n}', 2, false)[1], 'a name is never filled in');
        self::assertSame('5 new messages from Amal', ChatPushNotifier::subject(false, '', 'Amal', 5, false)[0]);
    }

    public function testThePushThatStandsForSeveral(): void
    {
        self::reads([
            1 => 'Example Bakery · أمر آخر بانتظارك',
            2 => 'Example Bakery · أمران آخران بانتظارك',
            5 => 'Example Bakery · 5 أمور أخرى بانتظارك',
            11 => 'Example Bakery · 11 أمرًا آخر بانتظارك',
            100 => 'Example Bakery · 100 أمر آخر بانتظارك',
        ], static fn (int $n): string => PushPayload::digest($n, 'ar', 'Example Bakery', 1)['title']);
        self::assertSame('5 more things are waiting for you', PushPayload::digest(5, 'en', '', 1)['title']);
    }

    public function testPrivateMessagesInSeveralGroups(): void
    {
        $list = ['en' => 'Class', 'ar' => 'الصف'];
        self::reads([
            1 => '3 رسائل جديدة في الصف',
            2 => '3 رسائل جديدة في مجموعتين',
            5 => '3 رسائل جديدة في 5 مجموعات',
            11 => '3 رسائل جديدة في 11 مجموعة',
            100 => '3 رسائل جديدة في 100 مجموعة',
            103 => '3 رسائل جديدة في 103 مجموعات',
        ], static fn (int $n): string => PrivateChatWords::summary(3, array_fill(0, $n, $list))['ar']);
    }

    public function testAPriceThatChangesAfterSomeMonths(): void
    {
        $cost = ['price_minor' => 500, 'provider_quoted' => false, 'currency' => 'USD', 'quantity' => 1, 'unit' => 'month', 'free_quantity' => null, 'free_unit' => '', 'renewal_price_minor' => 900];
        self::reads([
            1 => '$5.00 في الشهر، ثم $9.00 بعد شهر واحد',
            2 => '$5.00 في الشهر، ثم $9.00 بعد شهرين',
            5 => '$5.00 في الشهر، ثم $9.00 بعد 5 أشهر',
            11 => '$5.00 في الشهر، ثم $9.00 بعد 11 شهرًا',
            100 => '$5.00 في الشهر، ثم $9.00 بعد 100 شهر',
        ], static fn (int $n): string => ProposalFacts::runningCost($cost + ['intro_months' => $n])['ar']);
        self::assertSame('$5.00 a month, then $9.00 after 11 months', ProposalFacts::runningCost($cost + ['intro_months' => 11])['en']);
    }

    public function testAPrintedForm(): void
    {
        $ar = new FormPrintLabels('ar');
        $en = new FormPrintLabels('en');
        self::reads([
            0 => 'لا ملفات مرفقة',
            1 => 'مرفق ملف واحد',
            2 => 'مرفق ملفان',
            5 => 'مرفقة 5 ملفات',
            11 => 'مرفق 11 ملفًا',
            100 => 'مرفق 100 ملف',
        ], $ar->files(...));
        self::reads([0 => '0 files attached', 1 => '1 file attached', 2 => '2 files attached'], $en->files(...));
        self::reads([
            1 => '1 من كلمة واحدة',
            2 => '1 من كلمتين',
            5 => '1 من 5 كلمات',
            11 => '1 من 11 كلمة',
            100 => '1 من 100 كلمة',
        ], static fn (int $n): string => $ar->get('wordsOf', ['n' => 1, 'max' => $n]));
        self::reads([
            1 => 'أُجيب عن سؤال واحد بـ«لا ينطبق»: {n}.',
            2 => 'أُجيب عن السؤالين بـ«لا ينطبق»: {n}.',
            5 => 'أُجيب عن الأسئلة الـ5 كلها بـ«لا ينطبق»: {n}.',
            11 => 'أُجيب عن الأسئلة الـ11 كلها بـ«لا ينطبق»: {n}.',
            100 => 'أُجيب عن الأسئلة الـ100 كلها بـ«لا ينطبق»: {n}.',
        ], static fn (int $n): string => $ar->get('allNa', ['n' => $n, 'names' => '{n}']));
    }

    public function testAFieldThatIsTooLongOrTooShort(): void
    {
        self::reads([
            1 => 'هذا طويل جدًا. اجعله حرفًا واحدًا أو أقل.',
            2 => 'هذا طويل جدًا. اجعله حرفين أو أقل.',
            5 => 'هذا طويل جدًا. اجعله 5 أحرف أو أقل.',
            11 => 'هذا طويل جدًا. اجعله 11 حرفًا أو أقل.',
            100 => 'هذا طويل جدًا. اجعله 100 حرف أو أقل.',
        ], static fn (int $n): string => Messages::words(Messages::TOO_LONG, ['max' => $n])[1]);
        self::reads([
            1 => 'هذا قصير جدًا. استخدم حرفًا واحدًا على الأقل.',
            2 => 'هذا قصير جدًا. استخدم حرفين على الأقل.',
            5 => 'هذا قصير جدًا. استخدم 5 أحرف على الأقل.',
            11 => 'هذا قصير جدًا. استخدم 11 حرفًا على الأقل.',
            100 => 'هذا قصير جدًا. استخدم 100 حرف على الأقل.',
        ], static fn (int $n): string => Messages::words(Messages::TOO_SHORT, ['min' => $n])[1]);
        self::assertSame('This is too long. Keep it to 100 characters or fewer.', Messages::words(Messages::TOO_LONG, ['max' => 100])[0]);
        self::assertSame(['Up to 5.', 'حتى 5.'], Messages::words(Messages::TOO_LONG, ['max' => 5], ['Up to {max}.', 'حتى {max}.']), 'a field with words of its own');
    }

    public function testTheTrialATemplateOffers(): void
    {
        $offer = ['plugin' => 'counter', 'pluginName' => ['en' => 'Counter', 'ar' => 'الكاونتر'], 'free' => [], 'paid' => []];
        $label = static function (int $n, string $language) use ($offer): string {
            $setup = TemplateSetup::onboarding(['key' => 'bakery', 'name' => ['en' => 'Bakery', 'ar' => 'مخبز'], 'setup' => ['steps' => []]], $offer + ['trialDays' => $n], 'settings:write');
            foreach ($setup['steps'] ?? [] as $step) {
                foreach ($step['blocks'] as $block) {
                    if ($block['type'] === 'actionButton' && str_ends_with((string) $block['action']['endpoint'], '/offer/trial')) {
                        return (string) $block['label'][$language];
                    }
                }
            }

            return '';
        };
        self::reads([
            1 => 'ابدأ تجربة مجانية لمدة يوم واحد',
            2 => 'ابدأ تجربة مجانية لمدة يومين',
            5 => 'ابدأ تجربة مجانية لمدة 5 أيام',
            11 => 'ابدأ تجربة مجانية لمدة 11 يومًا',
            100 => 'ابدأ تجربة مجانية لمدة 100 يوم',
        ], static fn (int $n): string => $label($n, 'ar'));
        self::assertSame('Start your 11-day free trial', $label(11, 'en'));
    }

    public function testAReportThatWasCutShort(): void
    {
        $summary = static fn (ReportAssembler $report, int $n): string => $report
            ->build('R', [ReportColumn::text('a', 'A')], [], $n, 'ar', true)->toPayload()['content'][1]['text'];
        $seeded = new ReportAssembler($this->createStub(DocumentRenderer::class), new ServerLabels($this->languages()));
        self::reads([
            1 => 'عرض 0 من أصل سجل مطابق واحد. هذا التقرير محدود ولا يمثّل المجموعة الكاملة.',
            2 => 'عرض 0 من أصل سجلين مطابقين. هذا التقرير محدود ولا يمثّل المجموعة الكاملة.',
            5 => 'عرض 0 من أصل 5 سجلات مطابقة. هذا التقرير محدود ولا يمثّل المجموعة الكاملة.',
            11 => 'عرض 0 من أصل 11 سجلًا مطابقًا. هذا التقرير محدود ولا يمثّل المجموعة الكاملة.',
            100 => 'عرض 0 من أصل 100 سجل مطابق. هذا التقرير محدود ولا يمثّل المجموعة الكاملة.',
            1011 => 'عرض 0 من أصل 1,011 سجلًا مطابقًا. هذا التقرير محدود ولا يمثّل المجموعة الكاملة.',
        ], static fn (int $n): string => $summary($seeded, $n));

        // A workspace's own words, written before there were forms, are filled as they are.
        $own = new ReportAssembler($this->createStub(DocumentRenderer::class), new ServerLabels($this->languages('{shown} من {total} سجل')));
        self::assertSame('0 من 11 سجل', $summary($own, 11));
    }

    public function testEmailsThatInvite(): void
    {
        [$sender, $mailer] = $this->mail(SchemaFromMigrations::make(true));
        $days = [1 => 'يومًا واحدًا', 2 => 'يومين', 5 => '5 أيام', 11 => '11 يومًا', 100 => '100 يوم'];
        foreach ($days as $n => $words) {
            $sentence = "يعمل الرابط {$words} ولمرة واحدة. إن لم تكن تتوقع هذه الرسالة فتجاهلها، فلن يُنشأ شيء.";
            (new CustomerAccountInviteMailer($sender, 'https://app.example.test/accept'))->send(1, 'amal@example.test', 'Amal', 'token', $n, 'Example Bakery');
            self::assertContains($sentence, self::lines($mailer));
            (new ChatListInviteMailer($sender, 'https://app.example.test/accept'))->send(1, 'amal@example.test', 'Amal', 'token', $n, ['en' => 'Class', 'ar' => 'الصف'], null);
            self::assertContains($sentence, self::lines($mailer));
        }
    }

    public function testTheEmailAboutAPlansLimit(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        [$sender, $mailer, $settings] = $this->mail($pdo);
        $who = $this->createStub(WorkspaceRecipients::class);
        $who->method('holding')->willReturn(['amal@example.test']);
        $limits = new PlanLimitMailer($sender, $who, $settings, 'https://app.example.test/billing', static fn (int $id): string => 'Example Bakery');
        $expected = [
            EntitlementRegistry::DOCUMENTS_RENDER_PER_MONTH => [1 => 'مستند واحد', 2 => 'مستندين', 5 => '5 مستندات', 11 => '11 مستندًا', 100 => '100 مستند'],
            EntitlementRegistry::CUSTOMERS_PER_MONTH => [1 => 'زبون واحد', 2 => 'زبونين', 5 => '5 زبائن', 11 => '11 زبونًا', 100 => '100 زبون'],
            EntitlementRegistry::MESSAGES_OUTBOUND_PER_MONTH => [1 => 'رسالة واحدة', 2 => 'رسالتين', 5 => '5 رسائل', 11 => '11 رسالة', 100 => '100 رسالة'],
            EntitlementRegistry::AGENTS_RUNS_PER_MONTH => [1 => 'تشغيل واحد للمساعدين', 2 => 'تشغيلين للمساعدين', 5 => '5 تشغيلات للمساعدين', 11 => '11 تشغيلًا للمساعدين', 100 => '100 تشغيل للمساعدين'],
        ];
        foreach ($expected as $key => $things) {
            foreach ($things as $n => $words) {
                $limits->crossed(5, $key, 1, $n, 'near', '2026-12-01T00:00:00+00:00');
                self::assertContains("1 من {$words} هذا الشهر", self::lines($mailer));
            }
        }
    }

    public function testEmailsAboutAnAssistant(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        [$sender, $mailer, $settings] = $this->mail($pdo);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES (70, 'Amal', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (70, 'amal@example.test', true, true, CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (900, 'baker', '', 1, CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, is_primary, status, created_at) VALUES (70, 1, 900, true, 'active', CURRENT_TIMESTAMP)");
        $sender->useGate(new EmailGate($settings, $pdo));
        $agent = (new AgentRepository($pdo))->create(1, ['slug' => 'billing', 'name' => 'Billing', 'name_ar' => 'مساعد الفواتير', 'role' => 'x', 'tone' => 'plain', 'language' => 'auto'], 70);
        $principal = AgentAssignmentRepository::principalId((new AgentAssignmentRepository($pdo))->assign($agent, 70, 1, []));
        $proposals = new AgentProposalRepository($pdo);
        $ask = static fn (): int => $proposals->create(1, $principal, 70, 'invoices.remind', [], [], [], 'Send reminders');
        $clear = static fn () => $pdo->exec('DELETE FROM agent_proposals');

        $more = [1 => 'وشيء واحد آخر', 2 => 'وشيئان آخران', 5 => 'و5 أشياء أخرى', 11 => 'و11 شيئًا آخر', 100 => 'و100 شيء آخر'];
        foreach ([0 => null] + $more as $n => $words) {
            $clear();
            $pdo->exec('DELETE FROM shared_store');
            for ($i = 0; $i < $n; $i++) {
                $ask();
            }
            $notifier = new AgentEmailNotifier($pdo, $proposals, new ProfileEmailRepository($pdo), new DatabaseSharedStore($pdo), $sender, 'https://app.example.test/admin/approvals');
            self::assertTrue($notifier->proposalCreated(['tenant_id' => 1, 'proposal_id' => $ask(), 'on_behalf_of_profile_id' => 70, 'tool' => 'invoices.remind']));
            self::assertContains('تقرّر بعد تسجيل الدخول، والتفاصيل أمامك.' . ($words === null ? '' : " {$words} بانتظارك."), self::lines($mailer));
        }

        $summary = [
            // done, waiting => subject, sentence, line
            [0, 1, 'لم يُنجز شيء، وشيء واحد بانتظارك', 'لم ينجز مساعدوك شيئًا اليوم. وشيء واحد يحتاجك.', null],
            [1, 0, 'أُنجز شيء واحد، ولا شيء بانتظارك', 'أنجز مساعدوك شيئًا واحدًا اليوم. ولا شيء يحتاجك.', 'شيئًا واحدًا'],
            [2, 2, 'أُنجز شيئان، وشيئان بانتظارك', 'أنجز مساعدوك شيئين اليوم. وشيئان يحتاجانك.', 'شيئين'],
            [5, 5, 'أُنجزت 5 أشياء، و5 أشياء بانتظارك', 'أنجز مساعدوك 5 أشياء اليوم. و5 أشياء تحتاجك.', '5 أشياء'],
            [11, 11, 'أُنجز 11 شيئًا، و11 شيئًا بانتظارك', 'أنجز مساعدوك 11 شيئًا اليوم. و11 شيئًا يحتاجك.', '11 شيئًا'],
            [100, 100, 'أُنجز 100 شيء، و100 شيء بانتظارك', 'أنجز مساعدوك 100 شيء اليوم. و100 شيء يحتاجك.', '100 شيء'],
        ];
        foreach ($summary as $day => [$done, $waiting, $subject, $sentence, $did]) {
            $clear();
            $pdo->exec('DELETE FROM agent_actions');
            for ($i = 0; $i < $waiting; $i++) {
                $ask();
            }
            $at = new \DateTimeImmutable('2026-11-' . (10 + $day) . ' 18:00:00', new \DateTimeZone('UTC'));
            for ($i = 0; $i < $done; $i++) {
                self::action($pdo, $principal, $at->format('Y-m-d 12:00:00'));
            }
            $job = new AgentDailySummaryJob($pdo, $settings, new AgentStatsRepository($pdo), new ProfileEmailRepository($pdo), new DatabaseSharedStore($pdo), $sender, 'https://app.example.test', static fn (): \DateTimeImmutable => $at);
            self::assertSame(['sent' => 1], $job->handle([]));
            self::assertStringEndsWith(': ' . $subject, self::last($mailer)[1]);
            self::assertContains($sentence, self::lines($mailer));
            if ($did !== null) {
                self::assertStringContainsString('أنجز مساعد الفواتير ' . $did . "\n", self::last($mailer)[2]);
            }
        }
    }

    private static function action(\PDO $pdo, string $principal, string $at): void
    {
        $pdo->prepare('INSERT INTO agent_actions (tenant_id, agent_principal_id, on_behalf_of_profile_id, tool, created_at) VALUES (1, :principal, 70, :tool, :at)')
            ->execute([':principal' => $principal, ':tool' => 'invoices.remind', ':at' => $at]);
    }

    /** @return array{0: BrandedEmailSender, 1: CapturingMailer, 2: SettingsService} */
    private function mail(\PDO $pdo): array
    {
        $settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $settings->setGlobal(SettingsRegistry::LOCALE, 'ar');
        $mailer = new CapturingMailer();

        return [new BrandedEmailSender($mailer, new EmailLayout(), $settings), $mailer, $settings];
    }

    /** @return array{0: string, 1: string, 2: string, 3: ?string} */
    private static function last(CapturingMailer $mailer): array
    {
        $all = $mailer->sent;
        $last = end($all);
        self::assertNotFalse($last, 'an email was sent');

        return $last;
    }

    /** @return list<string> the lines of the last email's text */
    private static function lines(CapturingMailer $mailer): array
    {
        return array_map('trim', explode("\n", self::last($mailer)[2]));
    }

    /** The catalogue as it ships, in Arabic, with the words a workspace changed itself if given. */
    private function languages(?string $own = null): LanguageRegistry
    {
        $keys = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/database/i18n/ar/admin.json'), true)['keys'];
        $text = static fn (string $words): Translation => new Translation(1, 1, 'admin', 'x', $words, null, '', '');
        $languages = $this->createStub(LanguageRepositoryInterface::class);
        $languages->method('findAll')->willReturn(['ar' => new Language(1, 'ar', 'العربية', true, '', '', 'rtl')]);
        $translations = $this->createStub(TranslationRepositoryInterface::class);
        $translations->method('findAllSystemDefaults')->willReturn(['admin' => array_map($text, $keys)]);
        $translations->method('findAllTenantOverrides')->willReturn($own === null ? [] : ['admin' => ['report.summaryTruncated' => $text($own)]]);
        $tenant = $this->createStub(TenantContextInterface::class);
        $tenant->method('getTenantId')->willReturn(1);
        $registry = new LanguageRegistry($languages, $translations, $tenant);
        $registry->setCurrentLanguage('ar');

        return $registry;
    }
}
