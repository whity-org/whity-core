<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use Throwable;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\RBAC\CorePermissions;

/**
 * Tells the workspace's administrators that something waits at a step nobody can
 * do (WHIT-1373), when no person is there to read it on a screen:
 *
 *  - a form was sent and nobody could do its first step ({@see self::EVENT}),
 *    once a day for each form, however many are sent;
 *  - everybody a step waits for has left ({@see Jobs\WaitingForNobodyJob});
 *  - an approved form's certificate is still to be signed, and whoever approved it has left.
 *
 * "Administrators" are the owners and whoever may manage forms, for a form, or
 * route documents, for anything else. Best-effort: never fails what it reports.
 */
final class NobodyAtStepNotice
{
    public const TYPE = 'document.routing.nobody_at_step';
    public const EVENT = 'document.route.nobody_at_step';

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $notifications,
        private readonly WorkspaceRecipients $recipients,
    ) {
    }

    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(self::EVENT, function (array $data, array $context = []): array {
            try {
                $this->tell(
                    (int) $data['tenant_id'],
                    (string) $data['subject_type'],
                    (int) $data['subject_id'],
                    (string) $data['title'],
                    (string) $data['step'],
                    (bool) $data['started'],
                );
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[routing] telling administrators that nobody can do a step failed', $e);
            }

            return $data;
        });
    }

    /** @return int how many people were told */
    public function tell(int $tenantId, string $subjectType, int $subjectId, string $title, string $step, bool $started, bool $namesPeople = false, bool $sentBack = false, bool $formDocument = false): int
    {
        $form = $subjectType === FormSubmissionRouteSubject::TYPE;
        // A form that has not started has no route to show: it is in the form's Responses.
        $formId = $form && !$started ? $this->formOf($tenantId, $subjectId) : 0;
        if ($formId > 0 && $this->alreadyToldToday($tenantId, $formId, $subjectId)) {
            return 0;
        }

        $title = trim($title) !== '' ? trim($title) : ($form ? 'A form' : 'An item');
        $who = $step === '' ? 'Nobody can do its next step now.' : "Nobody can do “{$step}” now.";
        $whoAr = $step === '' ? 'لا أحد يستطيع تنفيذ خطوته التالية الآن.' : "لا أحد يستطيع تنفيذ «{$step}» الآن.";
        [$then, $thenAr] = $started
            ? ($namesPeople
                ? ['Open it and choose “Move it to somebody”.', 'افتحه واختر «انقله إلى شخص آخر».']
                : ['Give somebody this role and it goes to them within the hour, or open it and choose “Move it to somebody”.', 'امنح شخصًا هذا الدور فيصل إليه خلال ساعة، أو افتحه واختر «انقله إلى شخص آخر».'])
            : ['Give somebody this role, then choose “Move to another route” in the form’s Responses.', 'امنح شخصًا هذا الدور، ثم اختر «النقل إلى مسار آخر» من ردود النموذج.'];

        if ($sentBack) {
            $who = 'It was sent back for changes, and whoever sent it has no access any more.';
            $whoAr = 'أُعيد لتعديله، ومن أرسله لم يعد لديه حق الدخول.';
            // Only a form can be changed and sent again by somebody else, and the document a form made is only withdrawn.
            [$then, $thenAr] = match (true) {
                $formDocument => ['Withdraw its document if it is no longer needed.', 'اسحب مستنده إن لم تعد هناك حاجة إليه.'],
                $form => ['Open it and give it to somebody else, or end it.', 'افتحه وأعطه لشخص آخر، أو أنهِه.'],
                default => ['Open it and end it. The document stays, and can be sent again.', 'افتحه وأنهِه. يبقى المستند، ويمكن إرساله من جديد.'],
            };
        }

        $url = $formId > 0 ? '/admin/x/forms-builder/' . $formId : '/admin/routes/' . rawurlencode($subjectType) . '/' . $subjectId;

        $people = $this->administrators($tenantId, $form);
        foreach ($people as $profileId) {
            $this->notifications->dispatch($tenantId, $profileId, self::TYPE, [
                'channels' => ['in_app', 'email'],
                'subject' => $title . ' is waiting for somebody',
                'body' => $who . ' ' . $then,
                'data' => [
                    'subjectAr' => 'بانتظار شخص: ' . $title,
                    'bodyAr' => $whoAr . ' ' . $thenAr,
                    'url' => $url,
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'step' => $step,
                ],
            ]);
        }

        return count($people);
    }

    /**
     * The certificate of an approved form is still to be signed, and whoever approved it has
     * left (WHIT-2103). Whoever manages forms may finish it, on the page this opens.
     *
     * @return int how many people were told
     */
    public function certificate(int $tenantId, int $submissionId, string $title): int
    {
        $title = trim($title) !== '' ? trim($title) : 'A form';
        $people = $this->administrators($tenantId, true);
        foreach ($people as $profileId) {
            $this->notifications->dispatch($tenantId, $profileId, self::TYPE, [
                'channels' => ['in_app', 'email'],
                'subject' => $title . ': the certificate is still to be signed',
                'body' => 'It was approved, and the person who approved it is no longer here. Print the certificate and have it signed, then tell the applicant where to collect it.',
                'data' => [
                    'subjectAr' => 'شهادة لم تُوقَّع بعد: ' . $title,
                    'bodyAr' => 'تمت الموافقة، لكن من وافق لم يعد هنا. اطبع الشهادة واطلب توقيعها، ثم أخبر مقدّم الطلب من أين يستلمها.',
                    'url' => '/admin/routes/' . FormSubmissionRouteSubject::TYPE . '/' . $submissionId . '?at=paper',
                    'subject_type' => FormSubmissionRouteSubject::TYPE,
                    'subject_id' => $submissionId,
                ],
            ]);
        }

        return count($people);
    }

    /** @return list<int> the owners, and whoever may act on it */
    private function administrators(int $tenantId, bool $form): array
    {
        $people = $this->recipients->profilesHolding($tenantId, $form ? CorePermissions::FORMS_MANAGE : CorePermissions::SETTINGS_WRITE);
        $owners = $this->db->prepare(
            "SELECT o.profile_id FROM workspace_owners o
              WHERE o.tenant_id = :tenant_id
                AND EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = o.tenant_id AND m.profile_id = o.profile_id AND m.status = 'active')
              ORDER BY o.profile_id LIMIT 50"
        );
        $owners->execute([':tenant_id' => $tenantId]);

        return array_values(array_unique([...$people, ...array_map(intval(...), $owners->fetchAll(PDO::FETCH_COLUMN))]));
    }

    private function formOf(int $tenantId, int $submissionId): int
    {
        $stmt = $this->db->prepare('SELECT form_id FROM form_submissions WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $submissionId]);

        return (int) $stmt->fetchColumn();
    }

    /** An earlier one of this form began to wait today and still waits: whoever reads that notice sees this one too. */
    private function alreadyToldToday(int $tenantId, int $formId, int $submissionId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM form_submissions
              WHERE tenant_id = :tenant_id AND form_id = :form_id AND id < :id
                AND route_waits_since >= CURRENT_DATE AND withdrawn_at IS NULL LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId, ':id' => $submissionId]);

        return $stmt->fetchColumn() !== false;
    }
}
