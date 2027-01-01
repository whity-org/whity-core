<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Invites;

use Whity\Core\i18n\NumberForms;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Settings\SettingsRegistry;

/**
 * The email that invites somebody on a plugin's list to open their account
 * (WHIT-1749, EM.1): the workspace's brand and language, one button.
 */
final class ChatListInviteMailer
{
    /** @param string $acceptUrlBase the accept page, e.g. https://app.whity.dev/accept-invitation; '' when the installation has no address */
    public function __construct(private readonly BrandedEmailSender $sender, private readonly string $acceptUrlBase)
    {
    }

    /** Whether an email would leave this server now. Otherwise nothing is counted as sent. */
    public function canSend(): bool
    {
        return $this->acceptUrlBase !== '' && $this->sender->canDeliver() && $this->sender->gate()->instanceEvent(SettingsRegistry::MAIL_EVENT_INVITATION);
    }

    /** @param array{en: string, ar: string|null} $list */
    public function send(int $tenantId, string $email, string $name, string $rawToken, int $days, array $list, ?string $inviter): bool
    {
        $ar = $this->sender->language($tenantId) === 'ar';
        // The workspace's name in the email's language, above the email too.
        $branding = $this->sender->branding($tenantId, $ar ? 'ar' : 'en');
        $workspace = $branding->siteName;
        $list = $ar ? ($list['ar'] ?? $list['en']) : $list['en'];
        $base = rtrim($this->acceptUrlBase, '?&');
        $name = trim($name);

        return $this->sender->send($tenantId, $email, $ar ? 'دعوة إلى ' . $list . ' لدى ' . $workspace : 'You\'re invited to ' . $list . ' at ' . $workspace, new EmailContent(
            heading: $ar ? 'أهلًا ' . $name . '، ندعوك إلى ' . $list : 'Hello ' . $name . ', you\'re invited to ' . $list,
            paragraphs: [
                $ar
                    ? ($inviter === null ? 'اسمك في هذه القائمة لدى ' . $workspace . '.' : 'الدعوة من ' . $inviter . ' لدى ' . $workspace . '.')
                    : ($inviter === null ? 'Your name is on this list at ' . $workspace . '.' : $inviter . ' at ' . $workspace . ' invited you.'),
                $ar
                    ? 'افتح حسابك لتقرأ الإعلانات وتصلك الرسائل. الدعوة لهذا العنوان وحده: ' . $email
                    : 'Open your account to read announcements and get messages. The invitation is only for this address: ' . $email,
            ],
            ctaLabel: $ar ? 'اقبل الدعوة' : 'Accept the invitation',
            ctaUrl: $base . (str_contains($base, '?') ? '&' : '?') . 'token=' . urlencode($rawToken) . '&lang=' . ($ar ? 'ar' : 'en'),
            footnote: $ar
                ? NumberForms::fill('يعمل الرابط {days: one يومًا واحدًا | two يومين | few # أيام | many # يومًا | other # يوم} ولمرة واحدة. إن لم تكن تتوقع هذه الرسالة فتجاهلها، فلن يُنشأ شيء.', ['days' => $days], 'ar')
                : 'The link works for ' . $days . ' days and only once. If you weren\'t expecting this, ignore it: nothing is created until you accept.',
            preheader: $ar ? 'اقبل الدعوة لتفتح حسابك.' : 'Accept to open your account.',
            notice: $ar ? 'أرسلتها ' . $workspace . ' إلى هذا العنوان.' : 'Sent by ' . $workspace . ' to this address.',
            language: $ar ? 'ar' : 'en',
        ), new EmailOptions(branding: $branding));
    }
}
