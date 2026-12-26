<?php

declare(strict_types=1);

namespace Whity\Core\Mail;

use PDO;
use Whity\Core\Identity\AccountFreshStart;
use Whity\Core\Identity\ProfileEmailRepository;

/**
 * The security emails: EM.1's `new-sign-in` and `two-step-off`, and WHIT-1781's
 * two for when administrators reset somebody's two-step or approve their reset.
 *
 * Security emails can't be turned off: no `mail.events.*` toggle and no personal
 * preference gates them. The only way they don't go is an instance with no mail
 * transport (the mailer is a NullMailer). Neither ever carries a password or a
 * code, and the button only opens the app.
 *
 * A sign-in is "new" when its browser has not signed in to this account before
 * (no earlier session with the same User-Agent) and the account has signed in
 * at least once before, so the first sign-in after joining sends nothing.
 */
final class AccountSecurityMailer
{
    private const WORDS = [
        'en' => [
            'signin.subject' => 'New sign-in to %s',
            'signin.preheader' => 'From %s. Was it you?',
            'signin.heading' => 'A new sign-in to your account',
            'when' => 'When',
            'device' => 'Device',
            'network' => 'Network address',
            'signin.you' => 'If it was you, there is nothing to do.',
            'signin.not_you' => "If it wasn't, secure your account now: sign out everywhere and choose a new password.",
            'signin.cta' => "It wasn't me",
            'off.subject' => 'Two-step sign-in was turned off',
            'off.preheader' => 'Your account is now protected by your password only.',
            'off.heading' => 'Two-step sign-in was turned off',
            'off.body' => 'On %s, two-step sign-in was turned off for %s. Your account is now protected by your password only.',
            'off.lead' => 'We recommend turning it back on.',
            'off.note' => 'It takes a minute with your phone.',
            'off.cta' => 'Turn it back on',
            'off.after' => "If you didn't do this, sign out everywhere in Settings › Security and change your password straight away.",
            'reset.subject' => 'Your two-step sign-in was reset',
            'reset.preheader' => 'Two administrators approved it. Was it you who asked?',
            'reset.body' => 'On %s, two administrators approved a reset of two-step sign-in for %s. Your account is protected by your password only until you set it up again.',
            'reset.not_you' => "If you didn't ask for this, choose a new password now with \"Forgot password\" on the sign-in page, and tell your administrator.",
            'approved.subject' => 'Your password reset was approved',
            'approved.preheader' => 'Your new password works now. Was it you who asked?',
            'approved.body' => 'On %s, an administrator approved the password reset for %s. The new password works now, and the old one has stopped working.',
            'approved.not_you' => "If you didn't ask for this, somebody else chose that password. Choose a new one now with \"Forgot password\" on the sign-in page, and tell your administrator.",
            'added.subject' => 'An email address was added to your account',
            'added.preheader' => '%s. Was it you?',
            'added.body' => 'On %s, %s was added to your account. It can be used once it is confirmed.',
            'main.subject' => 'The main address of your account was changed',
            'main.preheader' => 'It is now %s. Was it you?',
            'main.body' => 'On %s, the main address of your account was changed to %s. Messages about your account go there from now on.',
            'address.not_you' => "If it wasn't you, choose a new password now in Settings › Security and remove the address.",
            'address.cta' => "It wasn't me",
            'notice' => "Security emails can't be turned off. Sent to %s.",
        ],
        'ar' => [
            'signin.subject' => 'دخول جديد إلى %s',
            'signin.preheader' => 'من %s. هل كنت أنت؟',
            'signin.heading' => 'دخول جديد إلى حسابك',
            'when' => 'متى',
            'device' => 'الجهاز',
            'network' => 'عنوان الشبكة',
            'signin.you' => 'إن كنت أنت، فلا شيء عليك فعله.',
            'signin.not_you' => 'إن لم تكن أنت، أمّن حسابك الآن: سجّل الخروج من كل الأجهزة واختر كلمة مرور جديدة.',
            'signin.cta' => 'لم أكن أنا',
            'off.subject' => 'أُوقف الدخول بخطوتين',
            'off.preheader' => 'حسابك الآن محمي بكلمة المرور فقط.',
            'off.heading' => 'أُوقف الدخول بخطوتين',
            'off.body' => 'في %s أُوقف الدخول بخطوتين لـ %s. حسابك الآن محمي بكلمة المرور فقط.',
            'off.lead' => 'ننصح بإعادة تشغيله.',
            'off.note' => 'يستغرق دقيقة باستخدام هاتفك.',
            'off.cta' => 'أعد تشغيله',
            'off.after' => 'إن لم تفعل ذلك أنت، سجّل الخروج من كل الأجهزة من الإعدادات › الأمان وغيّر كلمة المرور فوراً.',
            'reset.subject' => 'أُعيد ضبط الدخول بخطوتين لحسابك',
            'reset.preheader' => 'وافق عليه مسؤولان. هل أنت من طلبه؟',
            'reset.body' => 'في %s وافق مسؤولان على إعادة ضبط الدخول بخطوتين لـ %s. حسابك محمي بكلمة المرور فقط إلى أن تشغّله من جديد.',
            'reset.not_you' => 'إن لم تطلب ذلك، اختر كلمة مرور جديدة الآن من «نسيت كلمة المرور» في صفحة تسجيل الدخول، وأخبر المسؤول.',
            'approved.subject' => 'تمت الموافقة على إعادة تعيين كلمة مرورك',
            'approved.preheader' => 'كلمة المرور الجديدة تعمل الآن. هل أنت من طلبها؟',
            'approved.body' => 'في %s وافق أحد المسؤولين على إعادة تعيين كلمة المرور لـ %s. كلمة المرور الجديدة تعمل الآن، والقديمة لم تعد تعمل.',
            'approved.not_you' => 'إن لم تطلب ذلك، فقد اختار شخص آخر كلمة المرور هذه. اختر كلمة مرور جديدة الآن من «نسيت كلمة المرور» في صفحة تسجيل الدخول، وأخبر المسؤول.',
            'added.subject' => 'أُضيف عنوان بريد إلى حسابك',
            'added.preheader' => '%s. هل كنت أنت؟',
            'added.body' => 'في %s أُضيف %s إلى حسابك. يمكن استخدامه بعد تأكيده.',
            'main.subject' => 'تغيّر العنوان الرئيسي لحسابك',
            'main.preheader' => 'أصبح %s. هل كنت أنت؟',
            'main.body' => 'في %s تغيّر العنوان الرئيسي لحسابك إلى %s. من الآن تصل الرسائل عن حسابك إليه.',
            'address.not_you' => 'إن لم تكن أنت، اختر كلمة مرور جديدة الآن من الإعدادات › الأمان واحذف العنوان.',
            'address.cta' => 'لم أكن أنا',
            'notice' => 'لا يمكن إيقاف رسائل الأمان. أُرسلت إلى %s.',
        ],
    ];

    public function __construct(
        private readonly BrandedEmailSender $sender,
        private readonly ProfileEmailRepository $emails,
        private readonly PDO $db,
        /** Where the buttons go: the account's security settings in the app. */
        private readonly string $securityUrl,
    ) {
    }

    /**
     * Called right after a sign-in recorded its session. Sends only for a
     * browser this account hasn't signed in with before.
     */
    public function signedIn(int $profileId, int $tenantId, ?string $userAgent, ?string $ip, ?\DateTimeImmutable $at = null): bool
    {
        try {
            if (!$this->isNewDevice($profileId, $userAgent)) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }
        $email = $this->primaryEmail($profileId);
        if ($email === null) {
            return false;
        }

        $lang = $this->sender->language($tenantId);
        $w = self::WORDS[$lang];
        $device = DeviceLabel::from($userAgent, $lang);
        $name = $this->sender->branding($tenantId)->siteName;
        $rows = [[$w['when'], $this->when($at, $tenantId, $lang)], [$w['device'], $device]];
        if ($ip !== null && $ip !== '') {
            $rows[] = [$w['network'], $ip];
        }

        return $this->sender->send($tenantId, $email, sprintf($w['signin.subject'], $name), new EmailContent(
            heading: $w['signin.heading'],
            paragraphs: [$w['signin.you'], $w['signin.not_you']],
            ctaLabel: $w['signin.cta'],
            ctaUrl: $this->securityUrl,
            preheader: sprintf($w['signin.preheader'], $device),
            rows: $rows,
            ctaTone: 'danger',
            notice: sprintf($w['notice'], $email),
            language: $lang,
            rowsFirst: true,
        ), new EmailOptions(whileClosing: true));
    }

    /** Two-step sign-in was turned off for this account. */
    public function twoStepTurnedOff(int $profileId, int $tenantId, ?\DateTimeImmutable $at = null): bool
    {
        $email = $this->primaryEmail($profileId);
        if ($email === null) {
            return false;
        }

        $lang = $this->sender->language($tenantId);
        $w = self::WORDS[$lang];

        return $this->sender->send($tenantId, $email, $w['off.subject'], new EmailContent(
            heading: $w['off.heading'],
            paragraphs: [sprintf($w['off.body'], $this->when($at, $tenantId, $lang), $email)],
            ctaLabel: $w['off.cta'],
            ctaUrl: $this->securityUrl,
            callout: $w['off.note'],
            footnote: $w['off.after'],
            preheader: $w['off.preheader'],
            calloutLead: $w['off.lead'],
            notice: sprintf($w['notice'], $email),
            language: $lang,
        ), new EmailOptions(whileClosing: true));
    }

    /** Two administrators reset this person's two-step sign-in (WHIT-1781). */
    public function twoStepResetByAdmins(int $profileId, int $tenantId, ?\DateTimeImmutable $at = null): bool
    {
        return $this->byAdministrators('reset', $profileId, $tenantId, $at);
    }

    /** An administrator approved this person's waiting password reset (WHIT-1781). */
    public function passwordResetApproved(int $profileId, int $tenantId, ?\DateTimeImmutable $at = null): bool
    {
        return $this->byAdministrators('approved', $profileId, $tenantId, $at);
    }

    /**
     * What happened, when, and what to do if the person didn't ask for it. No
     * button: they may be signed out, or somebody else may hold the password.
     *
     * @param 'reset'|'approved' $what
     */
    private function byAdministrators(string $what, int $profileId, int $tenantId, ?\DateTimeImmutable $at): bool
    {
        $email = $this->primaryEmail($profileId);
        if ($email === null) {
            return false;
        }

        $lang = ReaderLanguage::of($this->db, $profileId) ?? $this->sender->language($tenantId);
        $w = self::WORDS[$lang];

        return $this->sender->send($tenantId, $email, $w[$what . '.subject'], new EmailContent(
            heading: $w[$what . '.subject'],
            paragraphs: [sprintf($w[$what . '.body'], $this->when($at, $tenantId, $lang), $email), $w[$what . '.not_you']],
            preheader: $w[$what . '.preheader'],
            notice: sprintf($w['notice'], $email),
            language: $lang,
        ), new EmailOptions(whileClosing: true));
    }

    /** An address was added to this account: told to the main one. */
    public function addressAdded(int $profileId, int $tenantId, string $address, ?\DateTimeImmutable $at = null): bool
    {
        $email = $this->primaryEmail($profileId);

        return $email !== null && $this->aboutAnAddress('added', $email, $profileId, $tenantId, $address, $at);
    }

    /** The main address changed: told to the one it was before. */
    public function mainAddressChanged(int $profileId, int $tenantId, string $before, string $now, ?\DateTimeImmutable $at = null): bool
    {
        return $this->aboutAnAddress('main', $before, $profileId, $tenantId, $now, $at);
    }

    /** @param 'added'|'main' $what */
    private function aboutAnAddress(string $what, string $to, int $profileId, int $tenantId, string $address, ?\DateTimeImmutable $at): bool
    {
        $lang = ReaderLanguage::of($this->db, $profileId) ?? $this->sender->language($tenantId);
        $w = self::WORDS[$lang];

        return $this->sender->send($tenantId, $to, $w[$what . '.subject'], new EmailContent(
            heading: $w[$what . '.subject'],
            paragraphs: [sprintf($w[$what . '.body'], $this->when($at, $tenantId, $lang), $address), $w['address.not_you']],
            ctaLabel: $w['address.cta'],
            ctaUrl: $this->securityUrl,
            preheader: sprintf($w[$what . '.preheader'], $address),
            ctaTone: 'danger',
            notice: sprintf($w['notice'], $to),
            language: $lang,
        ), new EmailOptions(whileClosing: true));
    }

    /**
     * The person showed they hold their address, and what others may have set up
     * on the account ended (WHIT-1910). No button: they may be signed out.
     *
     * @param int|null $addedEmailId the address they added and showed, which is told; null: the main one is
     */
    public function startedFresh(int $profileId, int $tenantId, bool $sinceChange, ?int $addedEmailId = null): bool
    {
        $added = $addedEmailId === null ? null : $this->emails->findById($addedEmailId);
        $email = $addedEmailId === null ? $this->primaryEmail($profileId)
            : (($added['profile_id'] ?? null) === $profileId ? (string) $added['email'] : null);
        if ($email === null) {
            return false;
        }
        $lang = ReaderLanguage::of($this->db, $profileId) ?? $this->sender->language($tenantId);
        [$subject, $body] = AccountFreshStart::words($lang === 'ar', $sinceChange, $addedEmailId !== null);

        return $this->sender->send($tenantId, $email, $subject, new EmailContent(
            heading: $subject,
            paragraphs: [$body],
            notice: sprintf(self::WORDS[$lang]['notice'], $email),
            language: $lang,
        ));
    }

    private function isNewDevice(int $profileId, ?string $userAgent): bool
    {
        $ua = $userAgent !== null ? substr($userAgent, 0, 512) : null;
        // One person's sessions in every workspace: a browser is new to the
        // account, not to one workspace, so these reads span tenants on purpose.
        // @tenant-guard-ignore: a browser is new to the person's account, which spans workspaces
        $total = $this->db->prepare('SELECT COUNT(*) FROM sessions WHERE profile_id = :p');
        $total->execute([':p' => $profileId]);
        if ((int) $total->fetchColumn() <= 1) {
            return false; // The first sign-in ever: nothing to compare with.
        }

        if ($ua === null) {
            // @tenant-guard-ignore: a browser is new to the person's account, which spans workspaces
            $same = $this->db->prepare('SELECT COUNT(*) FROM sessions WHERE profile_id = :p AND user_agent IS NULL');
            $same->execute([':p' => $profileId]);
        } else {
            // @tenant-guard-ignore: a browser is new to the person's account, which spans workspaces
            $same = $this->db->prepare('SELECT COUNT(*) FROM sessions WHERE profile_id = :p AND user_agent = :ua');
            $same->execute([':p' => $profileId, ':ua' => $ua]);
        }

        // The session just recorded is the only one from this browser.
        return (int) $same->fetchColumn() <= 1;
    }

    private function primaryEmail(int $profileId): ?string
    {
        try {
            $row = $this->emails->findPrimaryForProfile($profileId);
        } catch (\Throwable) {
            return null;
        }
        $email = trim((string) ($row['email'] ?? ''));

        return $email !== '' ? $email : null;
    }

    /** Western digits, UTC, plain: "12 Nov 2026, 18:02 UTC", with the workspace's month names in Arabic. */
    private function when(?\DateTimeImmutable $at, int $tenantId, string $lang): string
    {
        $utc = ($at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));

        return ($lang === 'ar'
            ? $this->sender->arabicMonths($tenantId)->date($utc) . '، ' . $utc->format('H:i')
            : $utc->format('j M Y, H:i')) . ' UTC';
    }
}
