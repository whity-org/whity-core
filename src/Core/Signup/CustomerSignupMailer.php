<?php

declare(strict_types=1);

namespace Whity\Core\Signup;

use PDO;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailBranding;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Mail\ReaderLanguage;

/**
 * Sends the "confirm your email to join" link for a customer sign-up (WHIT-915).
 *
 * Direct-call, like {@see \Whity\Core\Identity\InvitationMailer}: the raw token
 * exists only in this call and is never put on a hook payload.
 *
 * The copy is the same whether or not the address already has an account, and
 * whether or not it already belongs to the workspace. The page behind the link
 * says which case it is, to the person who proved they hold the mailbox. The
 * language follows the page or the workspace, never an account with that address:
 * that would tell a stranger there is one.
 *
 * Not gated on a mail-event toggle: without this mail nobody can finish signing
 * up, and a workspace that wants no sign-ups turns sign-up off.
 */
final class CustomerSignupMailer
{
    public function __construct(
        private readonly BrandedEmailSender $sender,
        private readonly string $confirmUrlBase,
        private readonly PDO $db,
    ) {
    }

    /**
     * @param int|null $formId The form they came from, for the page to lead back to (WHIT-1616).
     * @param mixed $language The page's language, straight from the request (WHIT-1984). One that is
     *        not offered counts as none: the email is then in the workspace's language.
     */
    public function send(string $email, int $tenantId, string $workspaceName, string $rawToken, ?int $formId = null, mixed $language = null): void
    {
        $language = ReaderLanguage::offered($this->db, $language) ?? $this->sender->language($tenantId);
        $ar = $language === 'ar';
        $branding = $this->sender->branding(0);
        $workspace = trim($workspaceName) !== '' ? trim($workspaceName) : $branding->siteName;

        $base = rtrim($this->confirmUrlBase, '?&');
        $link = $base . (str_contains($base, '?') ? '&' : '?') . 'token=' . urlencode($rawToken)
            . ($formId !== null ? '&form_id=' . $formId : '') . '&lang=' . $language;
        $title = $ar ? 'أكّد بريدك للانضمام إلى ' . $workspace : 'Confirm your email to join ' . $workspace;

        $this->sender->deliver(
            0,
            $email,
            $title,
            new EmailContent(
                heading: $title,
                paragraphs: $ar ? [
                    'طلب أحدهم الانضمام إلى ' . $workspace . ' على ' . $branding->siteName . ' بهذا البريد.',
                    'استخدم الرابط أدناه لتأكيد أنك صاحب الطلب. يعمل لمدة 24 ساعة ومرة واحدة فقط.',
                ] : [
                    'Someone asked to join ' . $workspace . ' on ' . $branding->siteName . ' with this email address.',
                    'Use the link below to confirm it is you. It expires in 24 hours and can only be used once.',
                ],
                ctaLabel: $ar ? 'أكّد وانضم' : 'Confirm and join',
                ctaUrl: $link,
                footnote: $ar
                    ? 'إن لم تطلب ذلك فتجاهل هذه الرسالة. لا يحدث شيء ما لم يُستخدم الرابط.'
                    : 'If this wasn\'t you, ignore this message. Nothing happens until the link is used.',
                preheader: $ar ? 'يعمل الرابط لمدة 24 ساعة.' : 'The link works for 24 hours.',
                notice: $ar
                    ? 'أُرسلت لأن أحدهم طلب الانضمام إلى ' . $workspace . ' بهذا العنوان.'
                    : 'Sent because someone asked to join ' . $workspace . ' with this address.',
                language: $language,
            ),
            new EmailOptions(branding: new EmailBranding($workspace, $branding->brandColor, $branding->supportEmail, $branding->footerText, $branding->whiteLabel)),
        );
    }
}
