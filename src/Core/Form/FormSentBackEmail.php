<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Sdk\Hooks\Events;

/**
 * "Please change your form" (WHIT-1713): when a form somebody sent is sent back
 * for changes, they get the note and a link that opens it for changing.
 *
 * For a form that turned it on (`forms.sent_back_email`), and for every form on
 * a route read on the easy review pages (WHIT-1865), where whoever sends it back
 * reads it first: {@see preview()}. Then this is the one email about it: {@see \Whity\Core\Document\Routing\RoutingNotifications}
 * leaves `email` out of the general "is waiting for you" notice for them.
 *
 * The note comes from the trail event the act wrote, and only when that event is
 * marked for the applicant; who wrote it is not named. Like the decision email,
 * the person can turn it off and the workspace's email switch applies.
 * Best-effort: a failure never undoes the send-back.
 */
final class FormSentBackEmail
{
    public const TYPE = 'form.sent_back';

    public function __construct(
        private readonly PDO $db,
        private readonly ProfileEmailRepository $emails,
        private readonly BrandedEmailSender $sender,
        /** The app's base URL ("https://app.example.com"). */
        private readonly string $appUrl,
        /** WHIT-1865: which routes are read on the easy review pages. */
        private readonly ?GuidedReviewEmail $guided = null,
    ) {
    }

    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(Events::DOCUMENT_ROUTE_ACTED, function (array $data, array $context = []): array {
            try {
                $this->onActed($data);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[forms] sent-back email failed', $e);
            }

            return $data;
        });
    }

    /** Whether the form this submission belongs to sends the email itself. */
    public static function isOnFor(PDO $db, int $tenantId, int $submissionId): bool
    {
        $stmt = $db->prepare(
            'SELECT f.sent_back_email FROM form_submissions s
               JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tid AND s.id = :id'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $submissionId]);
        $value = $stmt->fetchColumn();

        return $value !== false && $value !== null && DbBool::of($value);
    }

    /** Whether it goes back to the one who sent the form, rather than to somebody who changes it instead (WHIT-2132). */
    public static function goesToSender(PDO $db, int $tenantId, int $submissionId, int $profileId): bool
    {
        $stmt = $db->prepare('SELECT submitted_by_profile_id FROM form_submissions WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $submissionId]);

        return (int) $stmt->fetchColumn() === $profileId;
    }

    /** @param array<string, mixed> $payload `document.route.acted` */
    public function onActed(array $payload): bool
    {
        if (($payload['action'] ?? null) !== RouteAction::SENT_BACK || ($payload['subject_type'] ?? null) !== FormSubmissionRouteSubject::TYPE) {
            return false;
        }
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $submissionId = (int) ($payload['subject_id'] ?? 0);
        if ($tenantId <= 0 || $submissionId <= 0
            || !(($this->guided?->sends($payload) ?? false) || self::isOnFor($this->db, $tenantId, $submissionId))) {
            return false;
        }
        $to = (int) ($payload['recipients'][0]['profile_id'] ?? 0);
        if ($to > 0 && !self::goesToSender($this->db, $tenantId, $submissionId, $to)) {
            return false;
        }
        $letter = $this->letter($tenantId, $submissionId);
        $note = $this->note($tenantId, (int) ($payload['route_id'] ?? 0), (int) ($payload['event_id'] ?? 0));
        if ($letter === null || $letter['to'] === null || $note === null) {
            return false;
        }

        return $this->sender->send(
            $tenantId,
            $letter['to'],
            $letter['subject'],
            new EmailContent(...['quote' => $note] + $letter['content']),
            new EmailOptions(replyTo: $letter['reply_to']),
        );
    }

    /**
     * Every word of the email but the note, for whoever sends it back to read
     * first. Null when nobody is known to have sent it.
     *
     * @return array{emailed: bool, email: array{language: string, subject: string, heading: string, before: string, title: string, after: string, button: string, footnote: string, reference: string|null}}|null
     */
    public function preview(int $tenantId, int $submissionId): ?array
    {
        $letter = $this->letter($tenantId, $submissionId, true);
        if ($letter === null) {
            return null;
        }
        $content = $letter['content'];

        return [
            'emailed' => $this->sender->canDeliver() && $letter['to'] !== null,
            'email' => [
                'language' => $content['language'],
                'subject' => $letter['subject'],
                'heading' => $content['heading'],
                'before' => $content['leadLine']['before'],
                'title' => $content['leadLine']['strong'],
                'after' => $content['leadLine']['after'],
                'button' => $content['ctaLabel'],
                'footnote' => $content['footnote'],
                'reference' => $content['rows'][0][1] ?? null,
            ],
        ];
    }

    /**
     * @param bool $shown for somebody else to read, rather than to be sent
     * @return array{to: ?string, reply_to: ?string, subject: string, content: array{heading: string, ctaLabel: string, ctaUrl: string, footnote: string, preheader: string, rows: list<array{0: string, 1: string}>, notice: string, language: string, leadLine: array{before: string, strong: string, after: string}}}|null
     */
    private function letter(int $tenantId, int $submissionId, bool $shown = false): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.form_id, s.submitted_by_profile_id, s.reference, f.name AS form_name, p.display_name
               FROM form_submissions s
               JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
               LEFT JOIN profiles p ON p.id = s.submitted_by_profile_id
              WHERE s.tenant_id = :tid AND s.id = :id'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $submissionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $profileId = is_array($row) && $row['submitted_by_profile_id'] !== null ? (int) $row['submitted_by_profile_id'] : null;
        if (!is_array($row) || $profileId === null) {
            return null;
        }
        $to = $this->sender->gate()->allows($tenantId, $profileId, self::TYPE)
            ? trim((string) ($this->emails->findPrimaryForProfile($profileId)['email'] ?? ''))
            : '';

        $lang = $this->sender->language($tenantId);
        $ar = $lang === 'ar';
        $workspace = $this->sender->branding($tenantId)->siteName;
        $label = LocalizedText::decode((string) $row['form_name'], languages: LocalizedText::BILINGUAL);
        $form = ($label[$lang] ?? '') !== '' ? $label[$lang] : LocalizedText::resolve($label);
        $form = $form !== '' ? $form : ($ar ? 'طلبك' : 'form');
        $name = trim((string) ($row['display_name'] ?? ''));
        if ($shown && $name !== '') {
            $name = PrivatePeople::names($this->db, [$profileId => $name], $tenantId)[$profileId];
        }
        $reference = trim((string) ($row['reference'] ?? ''));
        ['address' => $address, 'replyTo' => $replyTo] = $this->sender->workspaceContact($tenantId, $lang);

        return [
            'to' => $to !== '' ? $to : null,
            'reply_to' => $replyTo,
            'subject' => ($ar ? 'مطلوب تعديل: ' : 'Changes needed: ') . $form . ($reference !== '' ? ' ' . $reference : ''),
            'content' => [
                'heading' => $ar ? 'مطلوب تعديل قبل المتابعة' : 'Please change something first',
                'ctaLabel' => $ar ? 'عدّل وأعد الإرسال' : 'Change it and send it again',
                'ctaUrl' => rtrim($this->appUrl, '/') . '/forms/' . (int) $row['form_id'] . '?edit=' . $submissionId,
                'footnote' => $ar
                    ? 'إجاباتك وملفاتك محفوظة. عدّل المطلوب فقط ثم أرسله مرة أخرى.'
                    : 'Your answers and files are still there. Change only what is needed, then send it again.',
                'preheader' => $ar ? 'الملاحظة والرابط في هذه الرسالة.' : 'The note and the link are in this email.',
                'rows' => $reference !== '' ? [[$ar ? 'المرجع' : 'Reference', $reference]] : [],
                'notice' => implode(' · ', array_filter([$workspace, $address])),
                'language' => $lang,
                'leadLine' => $ar
                    ? ['before' => ($name !== '' ? 'مرحباً ' . $name . '، ' : '') . 'اطلعت ' . $workspace . ' على ', 'strong' => $form, 'after' => ' وتطلب ما يلي:']
                    : ['before' => ($name !== '' ? 'Hello ' . $name . ', ' : '') . $workspace . ' read your ', 'strong' => $form, 'after' => ' and asks for this:'],
            ],
        ];
    }

    /** The act's note, when it was written for the applicant. */
    private function note(int $tenantId, int $routeId, int $eventId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT note, to_author FROM document_route_events
              WHERE tenant_id = :tid AND route_id = :rid AND id = :id AND action = :action'
        );
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId, ':id' => $eventId, ':action' => RouteAction::SENT_BACK]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !DbBool::of($row['to_author'] ?? false)) {
            return null;
        }
        $note = trim((string) ($row['note'] ?? ''));

        return $note !== '' ? $note : null;
    }
}
