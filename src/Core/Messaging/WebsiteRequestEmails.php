<?php

declare(strict_types=1);

namespace Whity\Core\Messaging;

use Closure;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;

/**
 * The two emails about a request from the website's contact form (WHIT-2115).
 *
 * ALERT. To the address the operator set in `website.contact_email`: at once,
 * for every request. It carries the request, and answering it writes to the
 * person, because "Reply" goes to the address they typed.
 *
 * CONFIRM. To the person, in the language of the page they used, when the
 * operator turned `website.contact_confirm` on. Anyone can type anyone's
 * address into a public form, so it repeats NOTHING that was typed (no name,
 * no message): it can't be used to send somebody words or links. How often is
 * decided before it is queued ({@see \Whity\Api\PublicContactApiHandler}).
 * It names no time, because none was promised.
 *
 * IF IT DOESN'T GO. Tried again seven times over about 16 hours. From the
 * second failure the conversation says so in a note only the team sees, and
 * says when it went after all or when we gave up.
 */
final class WebsiteRequestEmails
{
    public const JOB = 'core.website.request_email';
    public const ALERT = 'alert';
    public const CONFIRM = 'confirm';
    /** Seconds to wait after each failure. */
    public const DELAYS = [60, 300, 900, 3600, 10800, 43200];
    private const NOTE_SOURCE = 'website.email';

    /** @param Closure(string, array<string, mixed>, array<string, mixed>): ?int $enqueue */
    public function __construct(
        private readonly BrandedEmailSender $sender,
        private readonly MessageRepository $messages,
        private readonly GlobalSettingsRepository $settings,
        private readonly Closure $enqueue,
        /** The app's own address, without a slash at the end. */
        private readonly string $appUrl,
    ) {
    }

    /** @return string sent, retry, failed or skipped */
    public function send(int $tenantId, int $messageId, string $kind, int $attempt = 1): string
    {
        $message = $this->messages->find($tenantId, $messageId);
        $request = $message !== null ? WebsiteRequests::of($message) : null;
        if ($message === null || $request === null) {
            return 'skipped';
        }
        $conversationId = (int) $message['conversation_id'];
        $to = $kind === self::ALERT
            ? trim((string) ($this->settings->get(SettingsRegistry::WEBSITE_CONTACT_EMAIL) ?? ''))
            : (WebsiteRequests::isEmail($request['contact']) ? $request['contact'] : '');
        if ($to === '') {
            return 'skipped';
        }

        try {
            // deliver() is quiet when email is off, and quiet is what this must not be.
            if (!$this->sender->canDeliver()) {
                throw new \RuntimeException('email is not set up');
            }
            if ($kind === self::ALERT) {
                $this->alert($tenantId, $conversationId, $to, $request);
            } else {
                $this->confirm($tenantId, $to, $request);
            }
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[website] an email about a request did not go', $e);

            return $this->failed($tenantId, $conversationId, $messageId, $kind, $attempt, $to);
        }
        if ($attempt > 2) {
            $this->note($tenantId, $conversationId, $kind, 'sent', $to);
        }

        return 'sent';
    }

    private function failed(int $tenantId, int $conversationId, int $messageId, string $kind, int $attempt, string $to): string
    {
        $delay = self::DELAYS[$attempt - 1] ?? null;
        if ($delay === null) {
            $this->note($tenantId, $conversationId, $kind, 'gave_up', $to);

            return 'failed';
        }
        // Queued first: a note that fails must not cost the next try.
        ($this->enqueue)(
            self::JOB,
            ['tenant_id' => $tenantId, 'message_id' => $messageId, 'kind' => $kind, 'attempt' => $attempt + 1],
            ['tenant_id' => $tenantId, 'delay' => $delay, 'idempotency_key' => self::key($kind, $messageId, $attempt + 1)],
        );
        if ($attempt === 2) {
            $this->note($tenantId, $conversationId, $kind, 'trying', $to);
        }

        return 'retry';
    }

    public static function key(string $kind, int $messageId, int $attempt): string
    {
        return 'website-request:' . $kind . ':' . $messageId . ':' . $attempt;
    }

    /** @param array{topic: string, name: string, company: string, contact: string, message: string, came_from: string, language: string} $request */
    private function alert(int $tenantId, int $conversationId, string $to, array $request): void
    {
        $lang = $this->sender->language($tenantId);
        $ar = $lang === 'ar';
        $call = $request['topic'] === 'demo';
        $heading = $call
            ? ($ar ? 'طلب مكالمة من الموقع' : 'Somebody asked for a call')
            : ($ar ? 'رسالة من الموقع' : 'Somebody wrote from the website');
        $email = WebsiteRequests::isEmail($request['contact']);

        $rows = [[$ar ? 'الاسم' : 'Name', $request['name']]];
        if ($request['company'] !== '') {
            $rows[] = [$ar ? 'الشركة' : 'Company', $request['company']];
        }
        $rows[] = [$email ? ($ar ? 'البريد' : 'Email') : ($ar ? 'الهاتف' : 'Phone'), $request['contact']];
        $rows[] = [$ar ? 'اللغة' : 'Language', $request['language'] === 'ar' ? ($ar ? 'العربية' : 'Arabic') : ($ar ? 'الإنجليزية' : 'English')];
        if ($request['came_from'] !== '') {
            $rows[] = [$ar ? 'جاء من' : 'Came from', $request['came_from']];
        }

        $this->sender->deliver($tenantId, $to, $heading, new EmailContent(
            heading: $heading,
            paragraphs: [$email
                ? ($ar ? 'ردّ على هذه الرسالة لتكتب إليه مباشرة.' : 'Reply to this email to write to them.')
                : ($ar ? 'ترك رقم هاتف فقط، فاتصل به.' : 'They left only a phone number, so call them.')],
            ctaLabel: $ar ? 'افتحها في المحادثات' : 'Open it in Chat',
            ctaUrl: $this->appUrl . '/chat?c=' . $conversationId . '&k=customer',
            rows: $rows,
            notice: $ar
                ? 'كُتب هذا في نموذج عام، ولم يُتحقق من الاسم ولا من العنوان. يتغيّر العنوان الذي تصل إليه هذه الرسائل من «الإعدادات».'
                : 'This was typed into a public form. The name and address were not checked. Change where these emails go in Settings.',
            language: $lang,
            rowsFirst: true,
            quote: $request['message'],
        ), new EmailOptions(replyTo: $email ? $request['contact'] : null));
    }

    /** @param array{topic: string, name: string, company: string, contact: string, message: string, came_from: string, language: string} $request */
    private function confirm(int $tenantId, string $to, array $request): void
    {
        $ar = $request['language'] === 'ar';
        if ($request['topic'] === 'demo') {
            $heading = $ar ? 'وصلنا طلبك للمكالمة' : 'We got your request for a call';
            $next = $ar
                ? 'سيقرأه أحدنا، ثم نراسلك على هذا البريد لنتفق على موعد.'
                : 'One of us will read it and write to you at this address to agree a time.';
        } else {
            $heading = $ar ? 'وصلتنا رسالتك' : 'We got your message';
            $next = $ar
                ? 'سيقرأها أحدنا، ثم نرد عليك على هذا البريد.'
                : 'One of us will read it and answer you at this address.';
        }
        $this->sender->deliver($tenantId, $to, $heading, new EmailContent(
            heading: $heading,
            paragraphs: [$ar ? 'شكرًا لك.' : 'Thank you.', $next, $ar ? 'لا تحتاج إلى فعل شيء الآن.' : 'You don’t need to do anything now.'],
            preheader: $next,
            notice: $ar
                ? 'وصلتك هذه الرسالة لأن هذا البريد كُتب في نموذج التواصل على موقعنا. إن لم تكن أنت من كتبه، فتجاهلها.'
                : 'You got this because this address was typed into the contact form on our website. If it wasn’t you, ignore this email.',
            language: $ar ? 'ar' : 'en',
        ), new EmailOptions(replyTo: $this->sender->workspaceContact($tenantId, $ar ? 'ar' : 'en')['replyTo']));
    }

    /** @param 'trying'|'sent'|'gave_up' $what */
    private function note(int $tenantId, int $conversationId, string $kind, string $what, string $to): void
    {
        $ar = $this->sender->language($tenantId) === 'ar';
        $email = $kind === self::ALERT
            ? ($ar ? 'التنبيه بهذا الطلب إلى ' . $to : 'The alert about this request to ' . $to)
            : ($ar ? 'رسالة التأكيد إلى ' . $to : 'The confirmation to ' . $to);
        $body = match ($what) {
            'trying' => $ar ? $email . ' لم يُرسل بعد. ما زلنا نحاول.' : $email . ' has not gone out yet. We keep trying.',
            'sent' => $ar ? $email . ' أُرسل الآن.' : $email . ' has gone out now.',
            'gave_up' => $ar
                ? $email . ' لم يُرسل، وتوقفنا عن المحاولة. راجع إعدادات البريد.'
                : $email . ' could not be sent, and we stopped trying. Check the email settings.',
        };
        try {
            $this->messages->insert($tenantId, $conversationId, [
                'kind' => MessageRepository::KIND_NOTE,
                'status' => 'noted',
                'body_text' => $body,
                'source' => self::NOTE_SOURCE,
            ]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[website] the note about an email could not be written', $e);
        }
    }
}
