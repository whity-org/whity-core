<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Auth\EmailSignInCodes;
use Whity\Core\Document\Print\WorkspaceName;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailBranding;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Mail\ReaderLanguage;
use Whity\Core\Security\PublicToken;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\i18n\WorkspaceTimeZone;

/**
 * Sends the tenant-invitation email (WHIT-417).
 *
 * Direct-call sender, like {@see PasswordResetMailer} rather than the
 * hook-subscriber {@see \Whity\Core\Mail\EmailNotifications}: the raw token
 * exists for exactly one statement inside the handler and is never persisted,
 * so putting it on a hook payload would broadcast a live credential to every
 * listener a plugin cares to register. The existing `user.created` hook still
 * sends its "you've been added" note for the admin-creates-a-user path; this
 * is the tokened cousin for the invite path.
 *
 * Gated on the SAME `mail.events.invitation_enabled`
 * ({@see SettingsRegistry::MAIL_EVENT_INVITATION}) that already governs that
 * note, so an operator who has turned invitation mail off stays off — a second
 * switch for the same category is a switch somebody will miss.
 *
 * ONE THING THE COPY MUST NOT SAY: whether the address already has an account.
 * The words are the same either way. Only the language can differ: somebody
 * who chose one here is written to in it, anybody else in the workspace's
 * (WHIT-1786). The invitee learns which flow they are in
 * from the accept page, after presenting the token — the recipient of the mail
 * has proven mailbox control, but the mail itself may be forwarded, quoted in a
 * ticket, or sent to an address chosen by an administrator who was guessing.
 *
 * Best-effort throughout: the caller swallows delivery failures so a broken
 * SMTP relay can never change an API response shape.
 */
final class InvitationMailer
{
    /** The mail server took it. Not proof that it reached the inbox. */
    public const SENT = 'sent';
    /** This instance sends no invitation email: no transport, or switched off. */
    public const OFF = 'off';
    /** Email is on, but the mail server could not be reached or refused it. */
    public const FAILED = 'failed';

    public function __construct(
        private readonly BrandedEmailSender $sender,
        private readonly string $acceptUrlBase,
        private readonly PDO $db,
        private readonly ?SettingsService $settings = null,
    ) {}

    /**
     * Send the invitation link, and note on the invitation what became of it.
     *
     * Who invites, as what, for what and until when are read from the invitation
     * itself (WHIT-2025), so whoever sends it says the same.
     *
     * @param int    $tenantId   The inviting workspace. One with no name falls
     *        back to the instance name, so there is a sentence and not a gap.
     * @param string $rawToken   Resolved from {@see InvitationService::invite()}
     *        and embedded in the link; nothing else about it is transmitted.
     * @param int    $ttlDays    How long the link stays usable, for the preview
     *        line and for an invitation that can't be read.
     *
     * @return self::SENT|self::OFF
     * @throws \Throwable when the mail server refuses it; the caller reports {@see FAILED}
     */
    public function sendInvitation(string $email, int $tenantId, string $rawToken, int $ttlDays): string
    {
        if (!$this->canSend()) {
            $this->note($tenantId, $rawToken, self::OFF);

            return self::OFF;
        }
        try {
            $this->send($email, $tenantId, $rawToken, $ttlDays);
        } catch (\Throwable $e) {
            $this->note($tenantId, $rawToken, self::FAILED);

            throw $e;
        }
        $this->note($tenantId, $rawToken, self::SENT);

        return self::SENT;
    }

    private function send(string $email, int $tenantId, string $rawToken, int $ttlDays): void
    {
        $language = $this->languageOf($email) ?? $this->sender->language($tenantId);
        $ar = $language === 'ar';
        $branding = $this->sender->branding(0);
        $workspace = (new WorkspaceName($this->db))->in($tenantId, $language) ?? $branding->siteName;
        $link = $this->buildLink($rawToken);
        $days = match (true) {
            !$ar => $ttlDays === 1 ? '1 day' : $ttlDays . ' days',
            $ttlDays === 1 => 'يومًا واحدًا',
            $ttlDays === 2 => 'يومين',
            $ttlDays <= 10 => $ttlDays . ' أيام',
            default => $ttlDays . ' يومًا',
        };

        $invitation = InvitationService::forEmail($this->db, $tenantId, $rawToken);
        $inviter = $invitation['inviter'] ?? null;
        $role = $this->roleInWords($invitation['role'] ?? null, $ar);
        $note = $invitation['note'] ?? null;
        $rows = [];
        if ($role !== null) {
            $rows[] = [$ar ? 'دورك' : 'Your role', $role];
        }
        if ($invitation !== null) {
            $rows[] = [$ar ? 'يعمل الرابط حتى' : 'The link works until', $this->until($invitation['expires_at'], $tenantId, $ar)];
        }

        // "دعوة من", not "دعاك": the email doesn't know whether a man or a woman invites.
        $title = match (true) {
            $inviter === null => $ar ? 'دعوة إلى ' . $workspace : 'You are invited to ' . $workspace,
            default => $ar ? 'دعوة من ' . $inviter . ' إلى ' . $workspace : $inviter . ' invited you to ' . $workspace,
        };
        // The same words whether or not they have an account (see above).
        $how = $this->settings === null || PasswordSignIn::allowed($this->settings)
            ? ($ar
                ? 'إن لم يكن لديك حساب هنا، فستكتب اسمك وتختار كلمة مرور جديدة في الصفحة التي تفتح. لا نطلب كلمة مرور بريدك أبدًا.'
                : "If you don't have an account here yet, you give your name and choose a new password on the page that opens. We never ask for your email's password.")
            : ($ar
                ? 'في الصفحة التي تفتح تقبل الدعوة بتسجيل الدخول، ولا تحتاج إلى كلمة مرور جديدة.'
                : 'On the page that opens you accept by signing in. You need no new password.');

        $paragraphs = [$how];
        if ($this->needsCodeApp($tenantId, $rawToken)) {
            // Before they sit down to it: the app asks for this right after they accept.
            $paragraphs[] = $ar
                ? 'لتسجيل الدخول هنا تحتاج أيضًا إلى تطبيق مصادقة على هاتفك، مثل Google Authenticator أو Microsoft Authenticator. ثبّته قبل أن تبدأ، وبعد قبول الدعوة نوضّح لك كيف تربطه.'
                : 'To sign in here you also need a code app on your phone, such as Google Authenticator or Microsoft Authenticator. Install it before you start; after you accept, we show you how to connect it.';
        }

        // EM.1 `invitation`: sent by the workspace, so its name heads the email.
        $this->sender->deliver(
            0,
            $email,
            $title,
            new EmailContent(
                heading: $title,
                paragraphs: $paragraphs,
                ctaLabel: $ar ? 'افتح الدعوة' : 'Open the invitation',
                ctaUrl: $link . '&lang=' . $language,
                footnote: $ar
                    ? 'يعمل الرابط مرة واحدة. إن لم تكن تتوقع هذه الدعوة فتجاهلها، فلن يُنشأ شيء قبل قبولها.'
                    : "The link works once. If you weren't expecting this, you can ignore it: nothing is created until you accept.",
                preheader: $ar ? 'يعمل الرابط ' . $days . '.' : 'The link works for ' . $days . '.',
                rows: $rows,
                notice: match (true) {
                    $inviter === null => $ar ? 'أرسلتها ' . $workspace . ' لأن أحدًا دعا ' . $email . '.' : 'Sent by ' . $workspace . ' because someone invited ' . $email . '.',
                    default => $ar ? 'أرسلتها ' . $workspace . ' إلى ' . $email . ' بطلب من ' . $inviter . '.' : 'Sent by ' . $workspace . ' because ' . $inviter . ' invited ' . $email . '.',
                },
                language: $language,
                rowsFirst: true,
                // Nobody may have said which language they read, so the other one is always one press away.
                linkLine: $ar
                    ? ['before' => 'Prefer English? ', 'label' => 'Open it in English', 'url' => $link . '&lang=en', 'after' => '']
                    : ['before' => 'تفضّل العربية؟ ', 'label' => 'افتح الدعوة بالعربية', 'url' => $link . '&lang=ar', 'after' => ''],
                leadLine: $note === null ? null : ['before' => $ar ? 'المطلوب منك:' : 'What you are asked to do:', 'strong' => '', 'after' => ''],
                quote: $note,
            ),
            new EmailOptions(branding: new EmailBranding($workspace, $branding->brandColor, $branding->supportEmail, $branding->footerText, $branding->whiteLabel)),
        );
    }

    /**
     * Whether everybody in this workspace signs in with a code app. A rule for one
     * unit or one person is left out: the email would tell others something untrue.
     *
     * It holds whichever way they sign in: the rule is asked of somebody who comes through
     * the workspace's own provider too. Only a customer is passed over, where customers sign
     * in with emailed codes ({@see \Whity\Auth\AuthHandler}, WHIT-1617). And while password
     * sign-in is off nobody can set an app up, so the email doesn't say it will be shown.
     */
    private function needsCodeApp(int $tenantId, string $rawToken): bool
    {
        if (!PasswordSignIn::allowed($this->settings)) {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT i.kind FROM two_factor_policies t
               JOIN invitations i ON i.tenant_id = t.tenant_id AND i.token_hash = :hash
              WHERE t.tenant_id = :tenant_id AND t.scope_type = 'tenant' LIMIT 1"
        );
        $stmt->execute([':hash' => PublicToken::hash($rawToken), ':tenant_id' => $tenantId]);
        $kind = $stmt->fetchColumn();

        return $kind !== false && !($kind === InvitationService::KIND_CUSTOMER && EmailSignInCodes::allowed($this->settings));
    }

    /** The two roles every workspace starts with have code names; any other is the workspace's own word. */
    private function roleInWords(?string $role, bool $ar): ?string
    {
        return match ($role) {
            'user' => $ar ? 'عضو' : 'Member',
            'admin' => $ar ? 'مسؤول' : 'Administrator',
            default => $role,
        };
    }

    /** "31 December 2026, 10:24": the end of the link in the workspace's own time. */
    private function until(string $utc, int $tenantId, bool $ar): string
    {
        $zone = (new WorkspaceTimeZone($this->settings))->name($tenantId);
        $end = (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($zone));

        return ($ar ? $this->sender->arabicMonths($tenantId)->date($end) . '، ' : $end->format('j F Y') . ', ') . $end->format('H:i')
            . ($zone === WorkspaceTimeZone::FALLBACK ? ' UTC' : '');
    }

    /** For the inviter's list. The email has gone or not either way, so this never fails it. */
    private function note(int $tenantId, string $rawToken, string $result): void
    {
        try {
            InvitationService::markEmail($this->db, $tenantId, $rawToken, $result);
        } catch (\PDOException $e) {
            ScrubbedErrorLog::failure('[invitations] what became of the email was not noted', $e);
        }
    }

    /** What the person behind this address chose, when it is somebody's confirmed address here. */
    private function languageOf(string $email): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT p.language_code FROM profile_emails e JOIN profiles p ON p.id = e.profile_id
             WHERE e.verified = TRUE AND ' . EmailAddress::MATCH . ' LIMIT 1'
        );
        $stmt->execute([EmailAddress::normalise($email)]);

        return ReaderLanguage::from($stmt->fetchColumn());
    }

    /** Whether an invitation would be emailed at all, before its link is replaced by a new one. */
    public function canSend(): bool
    {
        return $this->eventEnabled() && $this->sender->canDeliver();
    }

    private function eventEnabled(): bool
    {
        return $this->sender->gate()->instanceEvent(SettingsRegistry::MAIL_EVENT_INVITATION);
    }

    /**
     * The accept link itself. For the inviting administrator only when
     * {@see sendInvitation()} answered {@see OFF}: see InvitationsApiHandler.
     */
    public function buildLink(string $token): string
    {
        $base = rtrim($this->acceptUrlBase, '?&');
        $separator = str_contains($base, '?') ? '&' : '?';

        return $base . $separator . 'token=' . urlencode($token);
    }
}
