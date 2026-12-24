<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\i18n\LocalizedText;
use PDO;
use Whity\Core\Calendar\EmailBookingMessenger;
use Whity\Core\Document\DocumentArtifactRepository;
use Whity\Core\Document\DocumentArtifactStore;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\RouteCertificateRepository;
use Whity\Core\Document\Routing\RouteFinalisationRepository;
use Whity\Core\Document\Routing\RouteFinaliser;
use Whity\Core\Document\Routing\RouteStepKind;
use Whity\Core\Document\Routing\RouteStepValueRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Mail\MailAttachment;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Sdk\Hooks\Events;

/**
 * The decision on a form (design 3.4 `EmailForms`, `handoff/emails/form-decision`):
 * when a signed-in person's form submission finishes its route, the workspace
 * tells them what was decided, with the reference, any conditions, and, for an
 * approval with a final document, the printout PDF (P1) attached.
 *
 * Once per route:
 * - a route that makes a final document sends on `document.finalised`, with
 *   the PDF attached (when it fits in an email, 1 MiB; otherwise the button
 *   is how they get it);
 * - every other finished route (not approved, or approved with no final
 *   document) sends on `route.completed`, with no file;
 * - a final document that fails for good (WHIT-1625: retries ran out, the
 *   render was refused, PDFs are off) sends the decision on
 *   `route.finalise_failed`, with no file, saying the letter will follow; a
 *   later retry that makes it sends "your document is ready" once, under its
 *   own key. A form that keeps its final document from applicants gets the
 *   plain decision and no follow-up.
 *
 * Whichever process makes the final document sends it: the request that
 * reached the finalise step, or the queue worker's retry when the render
 * service was down then (WHIT-1072; the worker subscribes this on its own hook
 * manager). **Exactly once**: before sending, it takes a key per route and
 * decision in the shared store (`form-decision:{tenant}:{route}:{decision}`);
 * a second event for the same route and decision finds the key and sends
 * nothing. A send that fails gives the key back, so a later attempt can send.
 *
 * An approval whose certificate somebody signs by hand is not told here at all:
 * {@see CertificateReadyEmail} tells it when it is ready (WHIT-1866).
 *
 * Public submissions have no submitter and get nothing (see
 * {@see FormReceivedEmail}). Like `form-received`, the person can turn it off;
 * the workspace's email switch applies. Best-effort: never fails the route.
 */
final class FormDecisionEmail
{
    public const TYPE = 'form.decision';
    private const DECISION = 'decision';
    private const PENDING = 'pending';
    private const READY = 'ready';
    private const MAX_ATTACHMENT = 1_048_576;
    /** How long a sent decision is remembered: far longer than any retry runs. */
    private const SENT_TTL = 400 * 86400;

    /** @var DocumentArtifactStore|(\Closure(): ?DocumentArtifactStore)|null */
    private DocumentArtifactStore|\Closure|null $artifacts;

    /**
     * @param DocumentArtifactStore|(\Closure(): ?DocumentArtifactStore)|null $artifacts
     *        Where final documents are stored; a closure builds it on first use
     *        (the worker builds storage only when it needs it).
     */
    public function __construct(
        private readonly PDO $db,
        private readonly ProfileEmailRepository $emails,
        private readonly BrandedEmailSender $sender,
        private readonly SettingsService $settings,
        /** The app's base URL ("https://app.example.com"). */
        private readonly string $appUrl,
        DocumentArtifactStore|\Closure|null $artifacts = null,
        private readonly ?SharedStoreInterface $sent = null,
        /** WHIT-1866: on a route read on the easy pages a refusal carries its reason, as whoever refused it read it. */
        private readonly ?GuidedReviewEmail $guided = null,
    ) {
        $this->artifacts = $artifacts;
    }

    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(Events::ROUTE_COMPLETED, function (array $data, array $context = []): array {
            $this->guard(fn () => $this->onCompleted($data));

            return $data;
        });
        $hooks->listen(Events::DOCUMENT_FINALISED, function (array $data, array $context = []): array {
            $this->guard(fn () => $this->onFinalised($data));

            return $data;
        });
        $hooks->listen(RouteFinaliser::FINALISE_FAILED, function (array $data, array $context = []): array {
            $this->guard(fn () => $this->onFinaliseFailed($data));

            return $data;
        });
    }

    /**
     * WHIT-1625: the final document failed for good, so the decision goes now,
     * with no file, under the same exactly-once key. When the form gives
     * applicants its final document, the email says it will follow and a later
     * successful retry sends it ({@see onFinalised()}).
     *
     * @param array<string, mixed> $payload `route.finalise_failed`
     */
    public function onFinaliseFailed(array $payload): bool
    {
        if (($payload['subject_type'] ?? null) !== FormSubmissionRouteSubject::TYPE
            || in_array($payload['reason'] ?? null, [RouteFinaliser::REASON_WITHDRAWN, RouteFinaliser::REASON_NO_SUBJECT], true)) {
            return false;
        }
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $routeId = (int) ($payload['route_id'] ?? 0);

        return $this->send($tenantId, (int) ($payload['subject_id'] ?? 0), $routeId, true, null, self::PENDING);
    }

    /** @param array<string, mixed> $payload `route.completed` */
    public function onCompleted(array $payload): bool
    {
        if (($payload['subject_type'] ?? null) !== FormSubmissionRouteSubject::TYPE) {
            return false;
        }
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $routeId = (int) ($payload['route_id'] ?? 0);
        $approved = ($payload['outcome'] ?? null) === RouteVerdict::APPROVED;
        if ($approved && (new RouteFinalisationRepository($this->db))->findForRoute($tenantId, $routeId) !== null) {
            return false; // The final document's own event sends it, with the PDF.
        }

        return $this->send($tenantId, (int) ($payload['subject_id'] ?? 0), $routeId, $approved, null);
    }

    /** @param array<string, mixed> $payload `document.finalised` */
    public function onFinalised(array $payload): bool
    {
        if (($payload['subject_type'] ?? null) !== FormSubmissionRouteSubject::TYPE) {
            return false;
        }
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $routeId = (int) ($payload['route_id'] ?? 0);
        $pdf = $this->pdf($tenantId, (int) ($payload['document_id'] ?? 0), (int) ($payload['artifact_id'] ?? 0));
        // The decision already went without it (WHIT-1625): this is the follow-up.
        $kind = $this->sent !== null && $this->sent->count(self::key($tenantId, $routeId, 0, true) . ':pending') > 0
            ? self::READY
            : self::DECISION;

        return $this->send($tenantId, (int) ($payload['subject_id'] ?? 0), $routeId, true, $pdf, $kind);
    }

    /** Exactly-once key per route and decision. */
    private static function key(int $tenantId, int $routeId, int $submissionId, bool $approved): string
    {
        return 'form-decision:' . $tenantId . ':' . ($routeId > 0 ? 'route-' . $routeId : 'submission-' . $submissionId)
            . ':' . ($approved ? RouteVerdict::APPROVED : RouteVerdict::REJECTED);
    }

    /**
     * @param self::DECISION|self::PENDING|self::READY $kind the decision; the
     *        decision while its document is owed; the document that was owed
     */
    private function send(int $tenantId, int $submissionId, int $routeId, bool $approved, ?string $pdf, string $kind = self::DECISION): bool
    {
        if ($tenantId <= 0 || $submissionId <= 0
            || ($approved && (new RouteCertificateRepository($this->db))->find($tenantId, $routeId) !== null)) {
            return false;
        }
        $letter = $this->letter($tenantId, $submissionId, $routeId, $approved, $pdf, $kind);
        if ($letter === null || $letter['to'] === null) {
            return false;
        }

        // Exactly once per route and decision, whichever process gets here;
        // the owed document has a key of its own.
        $decisionKey = self::key($tenantId, $routeId, $submissionId, $approved);
        $key = $kind === self::READY ? $decisionKey . ':document' : $decisionKey;
        if ($this->sent !== null && $this->sent->increment($key, self::SENT_TTL) > 1) {
            return false;
        }
        $delivered = $this->sender->send(
            $tenantId,
            $letter['to'],
            $letter['subject'],
            $letter['content'],
            new EmailOptions(
                attachments: $letter['pdf'] !== null ? [new MailAttachment('approval.pdf', 'application/pdf', $letter['pdf'])] : [],
                replyTo: $letter['reply_to'],
            ),
        );
        if (!$delivered) {
            $this->sent?->delete($key); // Not sent: a later attempt may.
        } elseif ($letter['owed']) {
            $this->sent?->increment($decisionKey . ':pending', self::SENT_TTL); // A later document follows it.
        }

        return $delivered;
    }

    /**
     * What the applicant would be told, for whoever is about to decide (WHIT-1866).
     * Null when nobody is known to have sent it.
     *
     * @return array{emailed: bool, email: array{language: string, subject: string, heading: string, lines: list<string>, rows: list<array{label: string, value: string}>, button: string, footnote: string|null}}|null
     */
    public function preview(int $tenantId, int $submissionId, int $routeId, bool $approved): ?array
    {
        // The PDF doesn't exist yet: '' is that there will be one.
        $letter = $this->letter($tenantId, $submissionId, $routeId, $approved, $approved && $this->endsWithDocument($tenantId, $routeId) ? '' : null, self::DECISION, true);
        if ($letter === null) {
            return null;
        }
        $content = $letter['content'];

        return [
            'emailed' => $this->sender->canDeliver() && $letter['to'] !== null,
            'email' => [
                'language' => $content->language,
                'subject' => $letter['subject'],
                'heading' => $content->heading,
                'lines' => $content->paragraphs,
                'rows' => array_map(static fn (array $row): array => ['label' => (string) $row[0], 'value' => (string) $row[1]], $content->rows),
                'button' => (string) $content->ctaLabel,
                'footnote' => $content->footnote,
            ],
        ];
    }

    /**
     * @param self::DECISION|self::PENDING|self::READY $kind
     * @param bool $shown for somebody else to read, rather than to be sent
     * @return array{to: ?string, subject: string, content: EmailContent, pdf: ?string, reply_to: ?string, owed: bool}|null
     */
    private function letter(int $tenantId, int $submissionId, int $routeId, bool $approved, ?string $pdf, string $kind, bool $shown = false): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.submitted_by_profile_id, s.reference, f.name AS form_name,
                    f.final_document_to_applicant, f.approved_email, p.display_name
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
        // #2682: never email a confidential final PDF when the form keeps it from applicants.
        $toApplicant = \Whity\Core\Db\DbBool::of($row['final_document_to_applicant'] ?? true);
        if (!$toApplicant) {
            $pdf = null;
            if ($kind === self::READY) {
                return null; // Nothing of theirs was owed.
            }
        }
        $email = $this->sender->gate()->allows($tenantId, $profileId, self::TYPE)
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
        $decision = $approved ? ($ar ? 'تمت الموافقة' : 'Approved') : ($ar ? 'لم تتم الموافقة' : 'Not approved');
        $conditions = $approved ? $this->conditions($tenantId, $routeId) : null;
        $when = $this->now($tenantId, $ar);
        ['address' => $address, 'replyTo' => $replyTo] = $this->sender->workspaceContact($tenantId, $lang);

        // WHIT-1713: the workspace's own words for an approval, in the email's language.
        $own = $approved ? LocalizedText::decode($row['approved_email'] ?? null, languages: LocalizedText::BILINGUAL) : [];
        $own = ($own[$lang] ?? '') !== '' ? $own[$lang] : LocalizedText::resolve($own);
        $paragraphs = $own !== ''
            ? array_values(array_filter(array_merge(
                [$name !== '' ? ($ar ? 'مرحباً ' . $name . '،' : 'Hello ' . $name . ',') : ''],
                array_map(trim(...), preg_split('/\R\s*\R/u', $own) ?: [$own]),
            ), static fn (string $paragraph): bool => $paragraph !== ''))
            : [$ar
                ? ($name !== '' ? 'مرحباً ' . $name . '، ' : '') . 'أصدرت ' . $workspace . ' قرارها بشأن ' . $form . ' في ' . $when . '.'
                : ($name !== '' ? 'Hello ' . $name . ', ' : '') . $workspace . ' decided on your ' . $form . ' on ' . $when . '.'];

        $rows = [[$ar ? 'القرار' : 'Decision', $decision]];
        if ($reference !== '') {
            $rows[] = [$ar ? 'المرجع' : 'Reference', $reference];
        }
        if ($approved) {
            $rows[] = [$ar ? 'الشروط' : 'Conditions', $conditions ?? ($ar ? 'لا يوجد' : 'None')];
        }
        $easy = $this->guided?->route($tenantId, $routeId) !== null;
        $mine = rtrim($this->appUrl, '/') . '/admin/x/my-form-submissions' . ($easy ? '?id=' . $submissionId : '');

        $owed = $kind === self::PENDING && $toApplicant;

        $greeting = $ar ? ($name !== '' ? 'مرحباً ' . $name . '، ' : '') : ($name !== '' ? 'Hello ' . $name . ', ' : '');
        // The decision keeps the workspace's own words (WHIT-1713); the owed document has its own line.
        if ($kind === self::READY) {
            $paragraphs = [$ar
                ? $greeting . 'وثيقة الموافقة على ' . $form . ' جاهزة الآن.'
                : $greeting . 'the approval letter for your ' . $form . ' is ready now.'];
        }
        if ($owed) {
            $paragraphs[] = $ar ? 'ستصلك وثيقة الموافقة لاحقاً؛ وقد أُبلغ الموظفون.' : 'Your approval letter will follow; staff have been told.';
        }
        // On the easy pages the applicant reads why, under what was decided.
        $reason = !$approved && !$shown && $easy ? $this->reason($tenantId, $routeId) : null;
        $lead = $reason !== null ? array_shift($paragraphs) : null;
        $heading = $kind === self::READY ? ($ar ? 'وثيقتك جاهزة' : 'Your document is ready') : $decision;

        return [
            'to' => $email !== '' ? $email : null,
            'pdf' => $pdf,
            'reply_to' => $replyTo,
            'owed' => $owed,
            'subject' => trim($heading . ': ' . $form . ($reference !== '' ? ' ' . $reference : '')),
            'content' => new EmailContent(
                heading: $heading,
                paragraphs: $paragraphs,
                ctaLabel: $approved && $pdf !== null ? ($ar ? 'نزّل الموافقة' : 'Download the approval') : ($ar ? 'اعرض ما أرسلته' : 'See what you sent'),
                ctaUrl: $mine,
                footnote: $pdf !== null
                    ? ($ar ? 'الملف مرفق أيضاً. يمكن لأي شخص التحقق من أصالته بمسح رمز QR.' : 'The PDF is attached too. Anyone can check it is genuine by scanning its QR code.')
                    : null,
                preheader: $pdf !== null ? ($ar ? 'الموافقة مرفقة كملف PDF مع رمز QR.' : 'The approval is attached as a PDF with its QR code.') : null,
                rows: $rows,
                notice: implode(' · ', array_filter([$workspace, $address])),
                language: $lang,
                rowStyles: [0 => 'strong'],
                leadLine: $lead !== null ? ['before' => $lead, 'strong' => '', 'after' => ''] : null,
                quote: $reason,
            ),
        ];
    }

    private function endsWithDocument(int $tenantId, int $routeId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM document_route_steps WHERE tenant_id = :tid AND route_id = :rid AND kind = :kind');
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId, ':kind' => RouteStepKind::FINALISE]);

        return $stmt->fetchColumn() !== false;
    }

    /** Why it was refused, as written for the applicant. */
    private function reason(int $tenantId, int $routeId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT note FROM document_route_events
              WHERE tenant_id = :tid AND route_id = :rid AND verdict = :verdict AND to_author = TRUE ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId, ':verdict' => RouteVerdict::REJECTED]);
        $reason = trim((string) $stmt->fetchColumn());

        return $reason !== '' ? $reason : null;
    }

    /** The final document's PDF when it fits in an email, else null. */
    private function pdf(int $tenantId, int $documentId, int $artifactId): ?string
    {
        if ($this->artifacts instanceof \Closure) {
            try {
                $this->artifacts = ($this->artifacts)();
            } catch (\Throwable) {
                $this->artifacts = null; // No storage here: the email goes without the file.
            }
        }
        if ($this->artifacts === null || $documentId <= 0 || $artifactId <= 0) {
            return null;
        }
        $artifact = (new DocumentArtifactRepository($this->db))->findById($artifactId, $documentId, $tenantId);
        if ($artifact === null || (int) ($artifact['byte_size'] ?? 0) > self::MAX_ATTACHMENT) {
            return null;
        }
        try {
            $bytes = $this->artifacts->get((string) $artifact['storage_key']);
        } catch (\Throwable) {
            return null;
        }

        return strlen($bytes) <= self::MAX_ATTACHMENT ? $bytes : null;
    }

    private function conditions(int $tenantId, int $routeId): ?string
    {
        if ($routeId <= 0) {
            return null;
        }
        $values = (new RouteStepValueRepository($this->db))->valuesForRoute($tenantId, $routeId);
        foreach (['conditions', 'approval_conditions'] as $key) {
            if (isset($values[$key]) && trim($values[$key]) !== '') {
                return trim($values[$key]);
            }
        }

        return null;
    }

    private function now(int $tenantId, bool $ar): string
    {
        try {
            $zone = new \DateTimeZone((string) ($this->settings->effective($tenantId)[SettingsRegistry::TIMEZONE] ?? 'UTC'));
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }

        return EmailBookingMessenger::when(new \DateTimeImmutable('now', $zone), $ar, (new WorkspaceCountry($this->settings))->arabicMonths($tenantId));
    }

    /** @param \Closure(): mixed $work */
    private function guard(\Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            error_log('[forms] form-decision email failed: ' . $e->getMessage());
        }
    }
}
