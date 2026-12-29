<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use PDO;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteSatisfaction;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\SubmissionHeadline;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\RecordedEmail;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Sdk\Hooks\Events;

/**
 * "An application waits for your decision" (WHIT-1859): the email to whoever
 * gets an application when it is passed on with a summary, on a route read on
 * the easy review pages.
 *
 * The sender reads it before sending. {@see preview()} and the email are made by
 * the same {@see words()}, so what they read is what is sent; the summary is
 * quoted as it was typed.
 *
 * It is the one email about it: {@see \Whity\Core\Document\Routing\RoutingNotifications}
 * leaves `email` out of its general notice where {@see sends()} says so. The
 * workspace's email switch and each person's own choice apply. Best-effort: a
 * failure never undoes the act.
 */
final class GuidedReviewEmail
{
    /** The general notice's kind, so somebody who turned those emails off gets none of these. */
    public const TYPE = RoutingNotifications::TYPE_AWAITING;

    /** People named on the page before it says how many more there are. */
    private const MOST_NAMED = 20;

    public function __construct(
        private readonly PDO $db,
        private readonly GuidedReview $guided,
        private readonly RouteRepository $routes,
        private readonly RouteStepRepository $steps,
        private readonly RouteEdgeRepository $edges,
        private readonly FormFieldRepository $fields,
        private readonly ProfileEmailRepository $emails,
        private readonly BrandedEmailSender $sender,
        /** The app's base URL ("https://app.example.com"). */
        private readonly string $appUrl,
        /** Where it is kept whether each email went (WHIT-2173). */
        private readonly ?NotificationRepository $deliveries = null,
    ) {
    }

    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(Events::DOCUMENT_ROUTE_ACTED, function (array $data, array $context = []): array {
            try {
                $this->onActed($data);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[reviews] email failed', $e);
            }

            return $data;
        });
    }

    /**
     * Whether the email about this act is one the sender read first: this one,
     * or the applicant's when it is sent back (WHIT-1865, {@see \Whity\Core\Form\FormSentBackEmail}).
     *
     * @param array<string, mixed> $payload `document.route.acted`
     */
    public function sends(array $payload): bool
    {
        return $this->passedOn($payload) !== null
            || (($payload['action'] ?? null) === RouteAction::SENT_BACK
                && $this->route((int) ($payload['tenant_id'] ?? 0), (int) ($payload['route_id'] ?? 0)) !== null);
    }

    /**
     * @param array<string, mixed> $payload `document.route.acted`
     * @return int how many were emailed
     */
    public function onActed(array $payload): int
    {
        $route = $this->passedOn($payload);
        if ($route === null) {
            return 0;
        }
        $tenantId = (int) $payload['tenant_id'];
        $note = $this->note($tenantId, (int) $route['id'], (int) ($payload['event_id'] ?? 0));
        $sent = 0;
        foreach (is_array($payload['recipients'] ?? null) ? $payload['recipients'] : [] as $recipient) {
            if (!is_array($recipient) || RouteSatisfaction::isDelivery($recipient['satisfied_by'] ?? null)) {
                continue;
            }
            $profileId = (int) ($recipient['profile_id'] ?? 0);
            $address = $this->address($tenantId, $profileId);
            $step = $this->steps->findById((int) ($recipient['step_id'] ?? 0), $tenantId);
            if ($address === null || $step === null) {
                continue;
            }
            $words = $this->words($tenantId, $route, ($step['decision'] ?? false) === true, (int) ($payload['actor_profile_id'] ?? 0));
            if ($words === null) {
                continue;
            }
            $content = $this->content($tenantId, $route, $words, $note);
            $went = $this->deliveries === null
                ? $this->sender->send($tenantId, $address, $words['subject'], $content)
                : (new RecordedEmail($this->sender, $this->deliveries))->send($tenantId, $profileId, self::TYPE, $address, $words['subject'], $content);
            if ($went) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * What passing it on would send, for the page that asks before sending.
     * Null when this person has nothing here to pass on on the easy pages.
     *
     * @return array{people: list<array{profile_id: int, name: string, emailed: bool}>, total: int, decides: bool, problem: string|null, email: array<string, string>|null}|null
     */
    public function preview(DocumentRouter $router, int $tenantId, int $callerId, int $routeId): ?array
    {
        $route = $this->route($tenantId, $routeId);
        if ($route === null) {
            return null;
        }
        $plan = $router->previewForward($tenantId, $callerId, $route);
        if ($plan === null) {
            return null;
        }
        $step = null;
        $members = [];
        foreach ($plan['stops'] as $stop) {
            if (!RouteSatisfaction::isDelivery($stop['step']['satisfied_by'] ?? null)) {
                $step = $stop['step'];
                $members = $stop['members'];
            }
        }
        $decides = ($step['decision'] ?? false) === true;
        $people = [];
        foreach (array_slice($members, 0, self::MOST_NAMED) as $member) {
            $people[] = [
                'profile_id' => $member->profileId,
                'name' => $this->nameOf($tenantId, $member->profileId, true),
                'emailed' => $this->sender->canDeliver() && $this->address($tenantId, $member->profileId) !== null,
            ];
        }

        return [
            'people' => $people,
            'total' => count($members),
            'decides' => $decides,
            'problem' => $plan['problem'],
            'email' => $this->words($tenantId, $route, $decides, $callerId, true),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null the route, when it was passed on along the easy pages
     */
    private function passedOn(array $payload): ?array
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        if (($payload['action'] ?? null) !== RouteAction::FORWARDED || $tenantId <= 0) {
            return null;
        }

        return $this->route($tenantId, (int) ($payload['route_id'] ?? 0));
    }

    /** @return array<string, mixed>|null the route, when it is read on the easy pages */
    public function route(int $tenantId, int $routeId): ?array
    {
        $route = $tenantId > 0 ? $this->routes->findById($routeId, $tenantId) : null;

        return $route !== null && $this->applies($tenantId, $route) ? $route : null;
    }

    /** @param array<string, mixed> $route */
    private function applies(int $tenantId, array $route): bool
    {
        $routeId = (int) $route['id'];

        return $this->guided->appliesTo($tenantId, $route, $this->steps->listForRoute($routeId, $tenantId), $this->edges->listForRoute($routeId, $tenantId));
    }

    /** Where to email them, or null when the workspace or the person has it off. */
    private function address(int $tenantId, int $profileId): ?string
    {
        if ($profileId <= 0 || !$this->sender->gate()->allows($tenantId, $profileId, self::TYPE)) {
            return null;
        }
        $address = trim((string) ($this->emails->findPrimaryForProfile($profileId)['email'] ?? ''));

        return $address !== '' ? $address : null;
    }

    /**
     * Every word of the email but the summary, in the workspace's language.
     *
     * @param array<string, mixed> $route
     * @param bool $shown for the caller to read, rather than to be sent
     * @return array{language: string, subject: string, heading: string, before: string, title: string, after: string, button: string}|null
     */
    private function words(int $tenantId, array $route, bool $decides, int $senderId, bool $shown = false): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.form_id, s.data, s.submitted_by_profile_id, f.name AS form_name
               FROM form_submissions s JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tid AND s.id = :id'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => (int) $route['subject_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $language = $this->sender->language($tenantId);
        $ar = $language === 'ar';
        $form = LocalizedText::decode((string) $row['form_name'], languages: LocalizedText::BILINGUAL);
        $title = SubmissionHeadline::of($this->fields->listForForm($tenantId, (int) $row['form_id']), json_decode((string) $row['data'], true))
            ?? (($form[$language] ?? '') !== '' ? $form[$language] : LocalizedText::resolve($form));
        $applicant = $row['submitted_by_profile_id'] !== null ? $this->nameOf($tenantId, (int) $row['submitted_by_profile_id'], $shown) : '';
        $sender = $this->nameOf($tenantId, $senderId, $shown);
        $heading = match (true) {
            $decides => $ar ? 'طلب ينتظر قرارك' : 'An application waits for your decision',
            default => $ar ? 'طلب ينتظرك' : 'An application waits for you',
        };

        return [
            'language' => $language,
            // A mail server may refuse a very long line.
            'subject' => mb_substr($heading . ($ar ? '، ' : ': ') . $title, 0, 200),
            'heading' => $heading,
            'before' => $sender === '' ? ($ar ? 'وصلك هذا الطلب: ' : 'You got this application: ') : ($ar ? "وصلك من {$sender} هذا الطلب: " : "{$sender} sent you this application: "),
            'title' => $title,
            'after' => $applicant === '' ? '.' : ($ar ? "، مقدَّم من {$applicant}." : ", from {$applicant}."),
            'button' => $ar ? 'اقرأ الطلب' : 'Read the application',
        ];
    }

    /**
     * @param array<string, mixed> $route
     * @param array{language: string, subject: string, heading: string, before: string, title: string, after: string, button: string} $words
     */
    private function content(int $tenantId, array $route, array $words, ?string $note): EmailContent
    {
        return new EmailContent(
            heading: $words['heading'],
            ctaLabel: $words['button'],
            ctaUrl: rtrim($this->appUrl, '/') . '/admin/routes/form_submission/' . (int) $route['subject_id'],
            notice: $this->sender->branding($tenantId)->siteName,
            language: $words['language'],
            leadLine: ['before' => $words['before'], 'strong' => $words['title'], 'after' => $words['after']],
            quote: $note,
        );
    }

    /** The summary, as the act wrote it to the trail. */
    private function note(int $tenantId, int $routeId, int $eventId): ?string
    {
        $stmt = $this->db->prepare('SELECT note FROM document_route_events WHERE tenant_id = :tid AND route_id = :rid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId, ':id' => $eventId]);
        $note = trim((string) $stmt->fetchColumn());

        return $note !== '' ? $note : null;
    }

    /** What the application is about, when its form asks for a title. */
    public function titleOf(int $tenantId, int $submissionId): ?string
    {
        $stmt = $this->db->prepare('SELECT form_id, data FROM form_submissions WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $submissionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? SubmissionHeadline::of($this->fields->listForForm($tenantId, (int) $row['form_id']), json_decode((string) $row['data'], true)) : null;
    }

    /**
     * A member's name. In an email it is their own: it goes to somebody who may
     * read the application. Shown to the caller, a private person's is kept back
     * from connected AI apps.
     */
    public function nameOf(int $tenantId, int $profileId, bool $shown = false): string
    {
        $stmt = $this->db->prepare(
            'SELECT p.display_name FROM profiles p
              WHERE p.id = :id AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = :tid)'
        );
        $stmt->execute([':id' => $profileId, ':tid' => $tenantId]);

        $name = trim((string) $stmt->fetchColumn());

        return $shown && $name !== '' ? PrivatePeople::names($this->db, [$profileId => $name], $tenantId)[$profileId] : $name;
    }
}
