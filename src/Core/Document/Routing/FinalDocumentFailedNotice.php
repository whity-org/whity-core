<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use Throwable;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\RBAC\CorePermissions;

/**
 * Tells staff when a route's final document failed for good (WHIT-1625): the
 * person who started the route and everyone who may manage it (who may manage
 * forms for a form submission, who may route documents for a document), the
 * same people who see Try again on the route page
 * ({@see \Whity\Api\RoutesApiHandler::retryFinalDocument()}).
 *
 * The person who sent a form is not told here; {@see \Whity\Core\Form\FormDecisionEmail}
 * tells them the decision. A withdrawn subject, or one that no longer exists,
 * needs nobody's attention.
 *
 * Once per failure: {@see RouteFinaliser} fires {@see RouteFinaliser::FINALISE_FAILED}
 * only from the attempt whose claim marked the step failed. Best-effort: never
 * fails the attempt. Stateless, so safe on a long-lived worker.
 */
final class FinalDocumentFailedNotice
{
    public const TYPE = 'document.routing.final_failed';

    private const SKIPPED = [RouteFinaliser::REASON_WITHDRAWN, RouteFinaliser::REASON_NO_SUBJECT];

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $notifications,
        private readonly WorkspaceRecipients $recipients,
    ) {
    }

    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(RouteFinaliser::FINALISE_FAILED, function (array $data, array $context = []): array {
            try {
                $this->onFailed($data);
            } catch (Throwable $e) {
                \Whity\Core\Log\ScrubbedErrorLog::failure('[routing] telling staff about a failed final document failed', $e);
            }

            return $data;
        });
    }

    /**
     * @param array<string, mixed> $payload
     * @return int how many people were told
     */
    public function onFailed(array $payload): int
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $routeId = (int) ($payload['route_id'] ?? 0);
        $subjectType = (string) ($payload['subject_type'] ?? '');
        $subjectId = (int) ($payload['subject_id'] ?? 0);
        $reason = (string) ($payload['reason'] ?? '');
        if ($tenantId <= 0 || $routeId <= 0 || in_array($reason, self::SKIPPED, true)) {
            return 0;
        }
        $route = (new RouteRepository($this->db))->findById($routeId, $tenantId);
        if ($route === null) {
            return 0;
        }

        $form = $subjectType === FormSubmissionRouteSubject::TYPE;
        $people = $this->recipients->profilesHolding($tenantId, $form ? CorePermissions::FORMS_MANAGE : CorePermissions::DOCUMENTS_ROUTE);
        if (($route['created_by'] ?? null) !== null) {
            $people[] = (int) $route['created_by'];
        }
        $applicant = $form ? $this->applicant($tenantId, $subjectId) : null;
        $people = array_values(array_unique(array_filter($people, static fn (int $id): bool => $id > 0 && $id !== $applicant)));

        $title = trim((string) ($route['title'] ?? ''));
        $title = $title !== '' ? $title : ($form ? 'A form' : 'A document');
        [$why, $whyAr] = self::reason($reason);
        $url = '/admin/routes/' . rawurlencode($subjectType) . '/' . $subjectId;

        foreach ($people as $profileId) {
            $this->notifications->dispatch($tenantId, $profileId, self::TYPE, [
                'channels' => ['in_app', 'email'],
                'subject' => 'The final document for ' . $title . ' could not be made',
                'body' => $why . ' The decision has been sent. Open it to try again.',
                'data' => [
                    'subjectAr' => 'تعذّر إنشاء المستند النهائي لـ ' . $title,
                    'bodyAr' => $whyAr . ' أُرسل القرار. افتحه لتحاول مرة أخرى.',
                    'url' => $url,
                    'route_id' => $routeId,
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'document_id' => isset($payload['document_id']) ? (int) $payload['document_id'] : null,
                    'reason' => $reason,
                ],
            ]);
        }

        return count($people);
    }

    /**
     * Why, in plain words, English then Arabic.
     *
     * @return array{0: string, 1: string}
     */
    public static function reason(string $reason): array
    {
        return match ($reason) {
            RouteFinaliser::REASON_GAVE_UP => [
                'The service that makes PDFs could not be reached after ' . RouteFinaliser::MAX_ATTEMPTS . ' tries.',
                'تعذّر الوصول إلى خدمة إنشاء ملفات PDF بعد ' . RouteFinaliser::MAX_ATTEMPTS . ' محاولة.',
            ],
            RouteFinaliser::REASON_PDFS_OFF => ['PDFs are turned off for this workspace.', 'ملفات PDF متوقفة في مساحة العمل هذه.'],
            RouteFinaliser::REASON_LIMIT => ['The workspace reached its limit for documents.', 'بلغت مساحة العمل حدّها من المستندات.'],
            RouteFinaliser::REASON_TEMPLATE_MISSING => ['Its template was deleted.', 'حُذف القالب الخاص به.'],
            RouteFinaliser::REASON_TEMPLATE_UNPUBLISHED => ['Its template has no published version.', 'لا توجد نسخة منشورة من القالب.'],
            RouteFinaliser::REASON_RENDER_REFUSED => [
                'Its content did not fit the template, for example a one-page cover that runs over.',
                'لم يتّسع المحتوى في القالب، مثل غلاف من صفحة واحدة يزيد عنها.',
            ],
            RouteFinaliser::REASON_REFUSED_BY_PLUGIN => ['An app in this workspace refused it.', 'رفضه تطبيق في مساحة العمل هذه.'],
            RouteFinaliser::REASON_DOCUMENT_CONFLICT => ['Another document was already made for this route.', 'أُنشئ مستند آخر لهذا المسار من قبل.'],
            default => ['Something went wrong while making it.', 'حدث خطأ أثناء إنشائه.'],
        };
    }

    private function applicant(int $tenantId, int $submissionId): ?int
    {
        $stmt = $this->db->prepare('SELECT submitted_by_profile_id FROM form_submissions WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $submissionId]);
        $id = $stmt->fetchColumn();

        return $id !== false && $id !== null ? (int) $id : null;
    }
}
