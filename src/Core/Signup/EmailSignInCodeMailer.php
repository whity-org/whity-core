<?php

declare(strict_types=1);

namespace Whity\Core\Signup;

use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailBranding;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;

/** Sends the six-digit code that signs somebody in (WHIT-1617), in English or Arabic. */
final class EmailSignInCodeMailer
{
    public function __construct(private readonly BrandedEmailSender $sender)
    {
    }

    /**
     * @param string|null $workspace The form's workspace, whose name the mail carries; null for the site's.
     * @param string|null $messageId The Message-ID a report about this email will name ({@see \Whity\Auth\ReturnedCodeEmails}).
     */
    public function send(string $email, string $code, ?string $workspace, string $language, ?string $messageId = null): void
    {
        $branding = $this->sender->branding(0);
        $name = $workspace !== null && trim($workspace) !== '' ? trim($workspace) : $branding->siteName;
        $arabic = $language === 'ar';

        $this->sender->deliver(
            0,
            $email,
            $arabic ? 'رمزك في ' . $name . ': ' . $code : $code . ' is your code for ' . $name,
            new EmailContent(
                heading: $arabic ? 'رمزك للمتابعة' : 'Your code to continue',
                paragraphs: [
                    $arabic
                        ? 'اكتب هذا الرمز في الصفحة التي طلبته منها في ' . $name . '. يعمل مرة واحدة لمدة 10 دقائق.'
                        : 'Type this code on the ' . $name . ' page that asked for it. It works once, for 10 minutes.',
                ],
                footnote: $arabic
                    ? 'لا تعطِ الرمز لأحد. إن لم تطلبه فتجاهل هذه الرسالة.'
                    : 'Don\'t share the code with anyone. If you didn\'t ask for it, ignore this message.',
                preheader: $arabic ? 'يعمل الرمز لمدة 10 دقائق.' : 'The code works for 10 minutes.',
                code: $code,
                notice: $arabic ? 'أُرسلت لأن أحدًا كتب هذا العنوان في ' . $name . '.' : 'Sent because someone entered this address on ' . $name . '.',
                language: $arabic ? 'ar' : 'en',
            ),
            new EmailOptions(
                branding: new EmailBranding($name, $branding->brandColor, $branding->supportEmail, $branding->footerText, $branding->whiteLabel),
                messageId: $messageId,
            ),
        );
    }
}
