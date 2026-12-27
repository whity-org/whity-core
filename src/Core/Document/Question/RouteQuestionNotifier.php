<?php

declare(strict_types=1);

namespace Whity\Core\Document\Question;

use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Settings\SettingsService;

/**
 * Tells the applicant that somebody asks about one of their answers, and the
 * person who asked that an answer came in (WHIT-2156).
 *
 * In the app, on the workspace's other routing channels, and by email. The
 * applicant's email quotes the question, because reading it is why they come
 * back, and names the workspace, never the person who handles their
 * application. The other one carries none of the applicant's words. The
 * workspace's email switch and each person's own choice apply.
 */
final class RouteQuestionNotifier
{
    public const ASKED = 'document.question.asked';
    public const ANSWERED = 'document.question.answered';

    public function __construct(
        private readonly NotificationDispatcher $notifications,
        private readonly SettingsService $settings,
        private readonly GuidedReviewEmail $guided,
        private readonly ProfileEmailRepository $emails,
        private readonly BrandedEmailSender $sender,
        /** The app's base URL ("https://app.example.com"). */
        private readonly string $appUrl,
    ) {
    }

    /** Whether a question emails this person, or only waits for them in the app. */
    public function emails(int $tenantId, int $profileId): bool
    {
        return $this->sender->canDeliver() && $this->address(self::ASKED, $tenantId, $profileId) !== null;
    }

    /** @param array{route_id: int, submission_id: int, title: array<string, string>|null, text: string} $about */
    public function asked(int $tenantId, int $applicantId, array $about): void
    {
        $this->tell(self::ASKED, $tenantId, $applicantId, '/admin/x/my-form-submissions?id=' . $about['submission_id'], $about, $about['text']);
    }

    /** @param array{route_id: int, submission_id: int, title: array<string, string>|null, text: string} $about */
    public function answered(int $tenantId, int $askerId, array $about): void
    {
        $this->tell(self::ANSWERED, $tenantId, $askerId, '/admin/routes/' . FormSubmissionRouteSubject::TYPE . '/' . $about['submission_id'], $about, null);
    }

    /** @param array{route_id: int, submission_id: int, title: array<string, string>|null, text: string} $about */
    private function tell(string $type, int $tenantId, int $profileId, string $path, array $about, ?string $quote): void
    {
        [$subject, $body] = $this->words($type, 'en', $tenantId, $about);
        [$subjectAr, $bodyAr] = $this->words($type, 'ar', $tenantId, $about);
        $others = array_values(array_diff(RoutingNotifications::channelsFor($this->settings, $tenantId), ['email']));
        if ($others !== []) {
            $this->notifications->dispatch($tenantId, $profileId, $type, [
                'channels' => $others,
                'subject' => mb_substr($subject, 0, 250),
                'body' => $body,
                'data' => [
                    'subjectAr' => mb_substr($subjectAr, 0, 250),
                    'bodyAr' => $bodyAr,
                    'url' => $path,
                    'route_id' => $about['route_id'],
                    'subject_type' => FormSubmissionRouteSubject::TYPE,
                    'subject_id' => $about['submission_id'],
                ],
            ]);
        }
        $address = $this->address($type, $tenantId, $profileId);
        if ($address === null) {
            return;
        }
        $language = $this->sender->language($tenantId);
        $ar = $language === 'ar';
        $this->sender->send($tenantId, $address, mb_substr($ar ? $subjectAr : $subject, 0, 200), new EmailContent(
            heading: match (true) {
                $type === self::ASKED => $ar ? 'سؤال عن طلبك' : 'A question about your application',
                default => $ar ? 'وصلت إجابة من مقدم الطلب' : 'The applicant answered',
            },
            paragraphs: [$ar ? $bodyAr : $body],
            ctaLabel: match (true) {
                $type === self::ASKED => $ar ? 'أجب عن السؤال' : 'Answer the question',
                default => $ar ? 'اقرأ الإجابة' : 'Read the answer',
            },
            ctaUrl: rtrim($this->appUrl, '/') . $path,
            notice: $this->sender->branding($tenantId)->siteName,
            language: $language,
            quote: $quote,
        ));
    }

    /**
     * @param array{submission_id: int, title: array<string, string>|null, ...} $about
     * @return array{0: string, 1: string} The subject and the body.
     */
    private function words(string $type, string $language, int $tenantId, array $about): array
    {
        $ar = $language === 'ar';
        $title = $this->guided->titleOf($tenantId, $about['submission_id']) ?? ($ar ? 'طلبك' : 'your application');
        $question = trim(($about['title'][$language] ?? '') !== '' ? (string) ($about['title'][$language] ?? '') : LocalizedText::resolve($about['title'] ?? []));
        $workspace = $this->sender->branding($tenantId, $language)->siteName;
        if ($type === self::ASKED) {
            return $ar
                ? ["سؤال عن طلبك: {$title}", "تسأل {$workspace} عن إجابتك في «{$question}». يكفي رد قصير. لا يتغير شيء في طلبك."]
                : ["A question about your application: {$title}", "{$workspace} asks about your answer to “{$question}”. A short reply is enough. Nothing in your application changes."];
        }

        return $ar
            ? ["وصلت إجابة: {$title}", "أجاب مقدم الطلب عن سؤالك حول «{$question}»."]
            : ["An answer came in: {$title}", "The applicant answered your question about “{$question}”."];
    }

    private function address(string $type, int $tenantId, int $profileId): ?string
    {
        if ($profileId <= 0 || !$this->sender->gate()->isMember($tenantId, $profileId, $type) || !$this->sender->gate()->allows($tenantId, $profileId, $type)) {
            return null;
        }
        $address = trim((string) ($this->emails->findPrimaryForProfile($profileId)['email'] ?? ''));

        return $address !== '' ? $address : null;
    }
}
