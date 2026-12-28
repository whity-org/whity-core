<?php

declare(strict_types=1);

namespace Whity\Core\Document\Opinion;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Tells people about opinions (WHIT-1712): a reviewer that they were asked,
 * reminded or no longer needed; the person who asked that an opinion came in or
 * is late.
 *
 * Sent on the workspace's routing channels
 * (`documents.routing_notification_channels`), as everything a route sends is.
 * The in-app notice carries English and Arabic; the email is the workspace's
 * card in its language, with one button that opens the submission. An opinion's
 * own words are in neither: they stay behind the sign-in.
 *
 * Where easy review is on (WHIT-1871), a reviewer gets three emails at most, whatever
 * the routing channels say: when they are asked, when one day is left, and once
 * the day has passed. Whoever holds the application is emailed then too.
 * They name who asks, the form and the day, in the reader's language.
 * Never another reviewer, nothing from the answers (the application's own title
 * is one), and not what the asker wrote, which waits on the page.
 */
final class OpinionNotifier
{
    public const REQUESTED = 'document.opinion.requested';
    public const REMINDER = 'document.opinion.reminder';
    public const CANCELLED = 'document.opinion.cancelled';
    public const ANSWERED = 'document.opinion.answered';
    public const LATE = 'document.opinion.late';

    public function __construct(
        private readonly NotificationDispatcher $notifications,
        private readonly SettingsService $settings,
        private readonly ?BrandedEmailSender $sender = null,
        private readonly ?ProfileEmailRepository $emails = null,
        /** The app's base URL ("https://app.example.com"). */
        private readonly string $appUrl = '',
    ) {
    }

    /**
     * @param array{opinion_id: int, route_id: int, subject_type: string, subject_id: int, title: string, title_ar?: string, due_at: string, reviewer: string, requested_by: string, message: ?string} $about
     * @param bool $email false where the easy review emails take this one's place
     * @param bool $always email it even where the workspace's channels leave email out
     */
    public function notify(string $type, int $tenantId, int $profileId, array $about, bool $email = true, bool $always = false): void
    {
        $channels = RoutingNotifications::channelsFor($this->settings, $tenantId);
        if ($channels === [] && !$always) {
            return;
        }
        $path = self::path($about);
        [$subject, $body] = $this->words($type, 'en', $tenantId, $about);
        [$subjectAr, $bodyAr] = $this->words($type, 'ar', $tenantId, $about);

        $email = $always || ($email && in_array('email', $channels, true));
        $others = array_values(array_diff($channels, ['email']));
        if ($others !== []) {
            $this->notifications->dispatch($tenantId, $profileId, $type, [
                'channels' => $others,
                // The column holds 255 characters, and a form's name can be long.
                'subject' => mb_substr($subject, 0, 250),
                'body' => $body,
                'data' => [
                    'subjectAr' => $subjectAr,
                    'bodyAr' => $bodyAr,
                    'url' => $path,
                    'opinion_id' => $about['opinion_id'],
                    'route_id' => $about['route_id'],
                    'subject_type' => $about['subject_type'],
                    'subject_id' => $about['subject_id'],
                ],
            ]);
        }
        if ($email) {
            $this->email($type, $tenantId, $profileId, $path, $about);
        }
    }

    /**
     * Tell a reviewer on the easy review pages that the day has passed: in the
     * app as the other notices are, and by the one reminder they are emailed.
     *
     * @param array{opinion_id: int, route_id: int, subject_type: string, subject_id: int, form: array<string, string>, due_at: string, requested_by: string} $about
     */
    public function overdue(int $tenantId, int $profileId, array $about, ?string $language): void
    {
        $others = array_values(array_diff(RoutingNotifications::channelsFor($this->settings, $tenantId), ['email']));
        if ($others !== []) {
            $english = $this->easyWords(self::LATE, 'en', $tenantId, $about);
            $arabic = $this->easyWords(self::LATE, 'ar', $tenantId, $about);
            $this->notifications->dispatch($tenantId, $profileId, self::REMINDER, [
                'channels' => $others,
                'subject' => mb_substr($english['subject'], 0, 250),
                'body' => $english['body'],
                'data' => [
                    'subjectAr' => $arabic['subject'],
                    'bodyAr' => $arabic['body'],
                    'url' => self::path($about),
                    'opinion_id' => $about['opinion_id'],
                    'route_id' => $about['route_id'],
                    'subject_type' => $about['subject_type'],
                    'subject_id' => $about['subject_id'],
                ],
            ]);
        }
        $this->emailReviewer($tenantId, $profileId, self::LATE, $about, $language);
    }

    /**
     * The easy review email to a reviewer. Best-effort: a mail server that says
     * no never undoes the request, and never sends the coordinator's notice twice.
     *
     * @param array{subject_type: string, subject_id: int, form: array<string, string>, due_at: string, requested_by: string, ...} $about
     * @param string|null $language the reader's own; null for the workspace's
     */
    public function emailReviewer(int $tenantId, int $profileId, string $type, array $about, ?string $language): void
    {
        $address = $this->address($type === self::REQUESTED ? self::REQUESTED : self::REMINDER, $tenantId, $profileId);
        if ($this->sender === null || $address === null) {
            return;
        }
        $words = $this->easyWords($type, $language ?? $this->sender->language($tenantId), $tenantId, $about);
        try {
            $this->sender->send($tenantId, $address, $words['subject'], new EmailContent(
                heading: $words['subject'],
                paragraphs: [$words['body']],
                ctaLabel: $words['button'],
                ctaUrl: rtrim($this->appUrl, '/') . self::path($about),
                notice: self::notice($words['language'] === 'ar'),
                language: $words['language'],
            ));
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[opinions] a reviewer could not be emailed', $e);
        }
    }

    /**
     * The email a request made now would send on the easy review pages, for
     * whoever is about to make it (WHIT-1863). Made by what sends it.
     *
     * @param array{form: array<string, string>, due_at: string, requested_by: string} $about
     * @return array{language: string, subject: string, body: string, button: string}|null null when no email leaves here
     */
    public function requestEmail(int $tenantId, array $about, ?string $language): ?array
    {
        return $this->sender === null || !$this->sender->canDeliver()
            ? null
            : $this->easyWords(self::REQUESTED, $language ?? $this->sender->language($tenantId), $tenantId, $about);
    }

    /**
     * @param array{form: array<string, string>, due_at: string, requested_by: string, ...} $about
     * @return array{language: string, subject: string, body: string, button: string}
     */
    private function easyWords(string $type, string $language, int $tenantId, array $about): array
    {
        $ar = $language === 'ar';
        $form = trim(($about['form'][$language] ?? '') !== '' ? $about['form'][$language] : LocalizedText::resolve($about['form']));
        $form = $form !== '' ? $form : ($ar ? 'طلب' : 'An application');
        $asker = $about['requested_by'] !== '' ? $about['requested_by'] : ($ar ? 'منسّق الطلب' : 'The coordinator');
        $due = $this->date($tenantId, $about['due_at'], $language);
        [$subject, $body] = match (true) {
            $type === self::REMINDER && $ar => ["تذكير، رأيك مطلوب: {$form}", "ينتظر {$asker} رأيك في طلب من نموذج «{$form}». آخر يوم للرد {$due}."],
            $type === self::REMINDER => ["Reminder, your opinion is needed: {$form}", "{$asker} is waiting for your opinion on an application: “{$form}”. The last day is {$due}."],
            $type === self::LATE && $ar => ["ما زال رأيك مطلوبًا: {$form}", "ينتظر {$asker} رأيك في طلب من نموذج «{$form}». كان آخر يوم للرد {$due}، وما زال بإمكانك إرساله."],
            $type === self::LATE => ["Your opinion is still needed: {$form}", "{$asker} is still waiting for your opinion on an application: “{$form}”. The last day was {$due}. You can still send it."],
            $ar => ["مطلوب رأيك: {$form}", "طلب منك {$asker} رأيك في طلب من نموذج «{$form}». آخر يوم للرد {$due}. لا يقرأ رأيك إلا من يتولى الطلب، ولا يصل إلى مقدّمه."],
            default => ["Your opinion is asked for: {$form}", "{$asker} asks for your opinion on an application: “{$form}”. The last day is {$due}. Only the people handling it read your opinion, never the person who applied."],
        };

        // A mail server may refuse a very long line.
        return ['language' => $ar ? 'ar' : 'en', 'subject' => mb_substr($subject, 0, 200), 'body' => $body, 'button' => self::button($ar)];
    }

    /** @param array{subject_type: string, subject_id: int, ...} $about */
    private static function path(array $about): string
    {
        return '/admin/routes/' . rawurlencode($about['subject_type']) . '/' . $about['subject_id'];
    }

    private static function notice(bool $ar): string
    {
        return $ar ? 'غيّر الرسائل التي تصلك من التفضيلات › الإشعارات.' : 'Change which emails you get in Preferences › Notifications.';
    }

    /** Whether a request emails this person, or only waits for them in the app. */
    public function emailsReviewer(int $tenantId, int $profileId): bool
    {
        return $this->address(self::REQUESTED, $tenantId, $profileId) !== null;
    }

    private static function button(bool $ar): string
    {
        return $ar ? 'اقرأ وأرسل رأيك' : 'Read it and send your opinion';
    }

    /** Where to email them, or null when the workspace or the person has it off, or they are not in it now (WHIT-2113). */
    private function address(string $type, int $tenantId, int $profileId): ?string
    {
        if ($this->sender === null || $this->emails === null || !$this->sender->gate()->isMember($tenantId, $profileId, $type)
            || !$this->sender->gate()->allows($tenantId, $profileId, $type)) {
            return null;
        }
        $address = trim((string) ($this->emails->findPrimaryForProfile($profileId)['email'] ?? ''));

        return $address !== '' ? $address : null;
    }

    /** @param array{opinion_id: int, route_id: int, subject_type: string, subject_id: int, title: string, title_ar?: string, due_at: string, reviewer: string, requested_by: string, message: ?string} $about */
    private function email(string $type, int $tenantId, int $profileId, string $path, array $about): void
    {
        $address = $this->address($type, $tenantId, $profileId);
        if ($this->sender === null || $address === null) {
            return;
        }
        $language = $this->sender->language($tenantId);
        $ar = $language === 'ar';
        [$subject, $body] = $this->words($type, $language, $tenantId, $about);
        // What the person who asked wrote is for the reviewer, so it goes with the request.
        $paragraphs = $type === self::REQUESTED && $about['message'] !== null ? [$body, $about['message']] : [$body];

        $this->sender->send($tenantId, $address, $subject, new EmailContent(
            heading: $subject,
            paragraphs: $paragraphs,
            // Nothing is left to open once a request was taken back.
            ctaLabel: match ($type) {
                self::CANCELLED => null,
                self::REQUESTED, self::REMINDER => self::button($ar),
                default => $ar ? 'افتح الطلب' : 'Open the application',
            },
            ctaUrl: $type === self::CANCELLED ? null : rtrim($this->appUrl, '/') . $path,
            notice: self::notice($ar),
            language: $language,
        ));
    }

    /**
     * @param array{title: string, title_ar?: string, due_at: string, reviewer: string, requested_by: string, ...} $about
     * @return array{0: string, 1: string} The subject and the body.
     */
    private function words(string $type, string $language, int $tenantId, array $about): array
    {
        $title = trim($language === 'ar' ? ($about['title_ar'] ?? $about['title']) : $about['title']);
        $due = $this->date($tenantId, $about['due_at'], $language);
        if ($language === 'ar') {
            $title = $title !== '' ? $title : 'طلب';
            $reviewer = $about['reviewer'] !== '' ? $about['reviewer'] : 'أحد المراجعين';
            $asker = $about['requested_by'] !== '' ? $about['requested_by'] : 'المنسّق';

            return match ($type) {
                self::REQUESTED => ["مطلوب رأيك: {$title}", "طلب {$asker} رأيك في «{$title}» قبل {$due}. لا يقرأ رأيك إلا من يتولى الطلب، ولا يصل إلى مقدّمه."],
                self::REMINDER => ["تذكير: رأيك في {$title}", "ما زال رأيك مطلوبًا في «{$title}» قبل {$due}."],
                self::CANCELLED => ["لم يعد رأيك مطلوبًا: {$title}", "أُلغي طلب رأيك في «{$title}». لا يلزمك شيء."],
                self::ANSWERED => ["وصل رأي: {$title}", "أرسل {$reviewer} رأيه في «{$title}»."],
                default => ["رأي متأخر: {$title}", "لم يرسل {$reviewer} رأيه في «{$title}»، وكان موعده {$due}. يمكنك الانتظار أو سؤال شخص آخر أو المتابعة بدونه."],
            };
        }
        $title = $title !== '' ? $title : 'An application';
        $reviewer = $about['reviewer'] !== '' ? $about['reviewer'] : 'A reviewer';
        $asker = $about['requested_by'] !== '' ? $about['requested_by'] : 'The coordinator';

        return match ($type) {
            self::REQUESTED => ["Your opinion is asked for: {$title}", "{$asker} asks for your opinion on “{$title}” by {$due}. Only the people handling it read your opinion, never the person who applied."],
            self::REMINDER => ["Reminder: your opinion on {$title}", "Your opinion on “{$title}” is still needed by {$due}."],
            self::CANCELLED => ["Your opinion is no longer needed: {$title}", "The request for your opinion on “{$title}” was taken back. There is nothing you need to do."],
            self::ANSWERED => ["An opinion came in: {$title}", "{$reviewer} sent an opinion on “{$title}”."],
            default => ["An opinion is late: {$title}", "{$reviewer} has not sent an opinion on “{$title}”. It was due by {$due}. You can wait, ask somebody else or go on without it."],
        };
    }

    /** The due day in the workspace's time zone. */
    private function date(int $tenantId, string $utc, string $language): string
    {
        $at = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        try {
            $at = $at->setTimezone(new DateTimeZone((string) ($this->settings->effective($tenantId)[SettingsRegistry::TIMEZONE] ?? 'UTC')));
        } catch (Throwable) {
            // A zone nothing can read: the day in UTC is still the right week.
        }

        return $language === 'ar'
            ? (new WorkspaceCountry($this->settings))->arabicMonths($tenantId)->date($at)
            : $at->format('j F Y');
    }
}
