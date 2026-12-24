<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Core\Document\Print\WorkspaceName;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailBranding;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Mail\ReaderLanguage;
use Whity\Core\Settings\SettingsRegistry;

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
    ) {}

    /**
     * Send the invitation link.
     *
     * @param int    $tenantId   The inviting workspace. One with no name falls
     *        back to the instance name, so there is a sentence and not a gap.
     * @param string $rawToken   Resolved from {@see InvitationService::invite()}
     *        and embedded in the link; nothing else about it is transmitted.
     * @param int    $ttlDays    How long the link stays usable — stated in the
     *        mail so "it stopped working" is an expectation, not a support ticket.
     *
     * @return self::SENT|self::OFF
     * @throws \Throwable when the mail server refuses it; the caller reports {@see FAILED}
     */
    public function sendInvitation(string $email, int $tenantId, string $rawToken, int $ttlDays): string
    {
        if (!$this->canSend()) {
            return self::OFF;
        }

        $language = $this->languageOf($email) ?? $this->sender->language($tenantId);
        $ar = $language === 'ar';
        $branding = $this->sender->branding(0);
        $workspace = (new WorkspaceName($this->db))->in($tenantId, $language) ?? $branding->siteName;
        $link = $this->buildLink($rawToken) . '&lang=' . $language;
        $expiry = match (true) {
            !$ar => $ttlDays === 1 ? '1 day' : $ttlDays . ' days',
            $ttlDays === 1 => 'يومًا واحدًا',
            $ttlDays === 2 => 'يومين',
            $ttlDays <= 10 => $ttlDays . ' أيام',
            default => $ttlDays . ' يومًا',
        };

        // EM.1 `invitation`: sent by the workspace, so its name heads the email.
        $this->sender->deliver(
            0,
            $email,
            $ar ? 'دعوة إلى ' . $workspace : 'You have been invited to ' . $workspace,
            new EmailContent(
                heading: $ar ? 'ندعوك إلى ' . $workspace : 'You are invited to ' . $workspace,
                paragraphs: [
                    $ar ? 'اختر كلمة مرورك وستدخل مباشرة؛ يستغرق ذلك دقيقة.' : "Set your password and you're in; it takes a minute.",
                ],
                ctaLabel: $ar ? 'اقبل الدعوة' : 'Accept the invitation',
                ctaUrl: $link,
                footnote: $ar
                    ? 'يعمل الرابط ' . $expiry . ' ولمرة واحدة. إن لم تكن تتوقع هذه الدعوة فتجاهلها، فلن يُنشأ شيء قبل قبولها.'
                    : 'The link works for ' . $expiry . " and only once. If you weren't expecting this, you can ignore it: nothing is created until you accept.",
                preheader: $ar
                    ? 'انضم إلى الفريق في ' . $workspace . '. يعمل الرابط ' . $expiry . '.'
                    : 'Join the team in ' . $workspace . '. The link works for ' . $expiry . '.',
                notice: $ar
                    ? 'أرسلتها ' . $workspace . ' لأن أحدًا دعا هذا العنوان.'
                    : 'Sent by ' . $workspace . ' because someone invited this address.',
                language: $language,
            ),
            new EmailOptions(branding: new EmailBranding($workspace, $branding->brandColor, $branding->supportEmail, $branding->footerText, $branding->whiteLabel)),
        );

        return self::SENT;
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
