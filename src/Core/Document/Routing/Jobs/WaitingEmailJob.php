<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;
use Whity\Core\Calendar\CalendarSettings;
use Whity\Core\Calendar\Shared\Closures;
use Whity\Core\Calendar\Shared\WorkingDays;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Document\Routing\DocumentRouteSubject;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Notification\QuietHours;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Sdk\JobInterface;

/**
 * One email a day to each person with something waiting for them on a route
 * (WHIT-1874): how many, how long the oldest has waited, and one button.
 *
 * Off until an admin turns it on (`documents.waiting_email`). Queued hourly; it sends
 * from 9:00 to 18:00 where the workspace is, never on its weekend or on a day its
 * calendar marks as closed (WHIT-2302), and at most once a
 * day to a person, outside their quiet hours. One that could not be sent is tried again
 * the next hour, three times at most. Only what came before today counts:
 * whatever arrives has its own notice. What waits for somebody else's opinion, not yet
 * late, does not count either. A certificate still to be signed by hand waits for whoever
 * approved it (WHIT-2103). While somebody is away, the person who decides for them
 * is told instead.
 *
 * An opinion somebody was asked for waits for them too (WHIT-2302). Nobody can give it for
 * them, so nobody hears of it while they are away. A person hears nothing on a day when all
 * that waits for them has a notice of its own: an opinion due soon, or anything just late.
 *
 * Counts only: no names, titles or answers leave the app. It follows the same switch as
 * "Documents waiting for you" in the person's preferences.
 */
final class WaitingEmailJob implements JobInterface
{
    public const NAME = 'core.documents.waiting_email';

    private const DAY = 86400;
    private const TRIES = 3;
    private const FROM_HOUR = 9;
    private const TO_HOUR = 18;

    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
        private readonly ProfileEmailRepository $emails,
        private readonly SharedStoreInterface $store,
        private readonly BrandedEmailSender $sender,
        /** The app's base URL ("https://app.example.com"). */
        private readonly string $appUrl,
        /** @var (\Closure(): DateTimeImmutable)|null */
        private readonly ?\Closure $clock = null,
        /** Every kind of request the workspace can send, so its author is known. */
        private readonly ?RouteSubjectRegistry $subjects = null,
    ) {
    }

    public function handle(array $payload): array
    {
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now');
        $sent = 0;
        foreach ($this->tenants() as $tenantId) {
            try {
                $sent += $this->workspace($tenantId, $now);
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[routing] the daily email of what waits failed', $e);
            }
        }

        return ['sent' => $sent];
    }

    private function workspace(int $tenantId, DateTimeImmutable $now): int
    {
        $effective = $this->settings->effective($tenantId);
        if (($effective[SettingsRegistry::DOCUMENTS_WAITING_EMAIL] ?? 'false') !== 'true') {
            return 0;
        }
        $calendar = CalendarSettings::fromSettings($effective);
        $local = $now->setTimezone($calendar->zone);
        $hour = (int) $local->format('G');
        if ($hour < self::FROM_HOUR || $hour >= self::TO_HOUR) {
            return 0;
        }
        $workingDays = new WorkingDays(new Closures(new InventoryDb($this->db)), static fn (): array => $calendar->weekendDays);
        if (!$workingDays->isWorkingDay($tenantId, null, $local->format('Y-m-d'))) {
            return 0;
        }

        $sent = 0;
        $quiet = new QuietHours($this->db);
        foreach ($this->waiting($tenantId, $local) as $profileId => $routes) {
            if (!$this->sender->gate()->allows($tenantId, $profileId, RoutingNotifications::TYPE_AWAITING)
                || $quiet->isQuiet($tenantId, $profileId, $now->getTimestamp())) {
                continue;
            }
            $email = trim((string) ($this->emails->findPrimaryForProfile($profileId)['email'] ?? ''));
            if ($email === '') {
                continue;
            }
            // Counted before it is sent, so two runs at once never send it twice.
            $key = "waiting-email:{$tenantId}:{$profileId}:" . $local->format('Y-m-d');
            if ($this->store->increment($key, self::DAY) > 1) {
                continue;
            }
            $went = false;
            try {
                ['subject' => $subject, 'content' => $content] = $this->words($this->language($tenantId, $profileId), $routes, $local);
                $went = $this->sender->send($tenantId, $email, $subject, $content);
                $sent += $went ? 1 : 0;
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[routing] the daily email of what waits failed', $e);
            }
            if (!$went && $this->store->increment($key . ':failed', self::DAY) < self::TRIES) {
                $this->store->delete($key);
            }
        }

        return $sent;
    }

    /**
     * What waits since before today, by the person who should hear of it, oldest first.
     *
     * @return array<int, non-empty-array<int, array{since: DateTimeImmutable, type: string, id: int, certificate: bool}>> profile id => route id => item
     */
    private function waiting(int $tenantId, DateTimeImmutable $local): array
    {
        $utc = new DateTimeZone('UTC');
        $stmt = $this->db->prepare(
            "SELECT r.profile_id, r.route_id, r.step_id, r.created_at, dr.subject_type, dr.subject_id,
                    CASE WHEN r.late_told_at >= :today THEN 1 ELSE 0 END AS told
               FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = r.tenant_id
               LEFT JOIN documents d ON d.id = r.document_id AND d.tenant_id = r.tenant_id
               LEFT JOIN form_submissions fs ON dr.subject_type = :submission AND fs.id = dr.subject_id AND fs.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.role = :role AND r.closed_by_event_id IS NULL
                AND r.created_at < :today AND dr.superseded_by_route_id IS NULL
                AND d.withdrawn_at IS NULL AND fs.withdrawn_at IS NULL
                AND EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = r.tenant_id AND m.profile_id = r.profile_id AND m.status = 'active')
                AND NOT EXISTS (SELECT 1 FROM route_opinions o
                                 WHERE o.tenant_id = r.tenant_id AND o.route_id = r.route_id AND o.step_id = r.step_id
                                   AND o.closed_at IS NULL AND o.due_at > :now)
              ORDER BY r.created_at, r.id"
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':role' => RouteRecipientRepository::ROLE_STEP,
            ':submission' => FormSubmissionRouteSubject::TYPE,
            ':today' => $local->setTime(0, 0)->setTimezone($utc)->format('Y-m-d H:i:s'),
            ':now' => $local->setTimezone($utc)->format('Y-m-d H:i:s'),
        ]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $certificates = $this->certificates($tenantId, $local);
        $opinions = $this->opinions($tenantId, $local);
        if ($certificates !== [] || $opinions !== []) {
            $rows = [...$rows, ...$certificates, ...$opinions];
            usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['created_at'], (string) $b['created_at']));
        }

        $away = new AwayService($this->db);
        $recipients = new RouteRecipientRepository($this->db, $this->subjects);
        $day = $local->format('Y-m-d');
        $tells = [];
        $people = [];
        $news = [];
        foreach ($rows as $row) {
            $holder = (int) $row['profile_id'];
            $tells[$holder] ??= $this->decider($away, $tenantId, $holder, $day);
            if (isset($row['opinion']) && $tells[$holder] !== $holder) {
                continue;
            }
            // What a stand-in may not answer waits for the holder (WHIT-2139).
            $tell = $tells[$holder] !== $holder && $recipients->leavesOut($tenantId, (int) $row['step_id'], $tells[$holder]) ? $holder : $tells[$holder];
            $people[$tell][(int) $row['route_id']] ??= [
                'since' => new DateTimeImmutable(substr((string) $row['created_at'], 0, 19), $utc),
                'type' => (string) $row['subject_type'],
                'id' => (int) $row['subject_id'],
                'certificate' => isset($row['certificate']),
            ];
            if ((int) ($row['told'] ?? 0) === 0) {
                $news[$tell] = true;
            }
        }

        return array_intersect_key($people, $news);
    }

    /**
     * Opinions asked for before today and not given yet. `told` where the reviewer hears of
     * that one today anyway: its reminder, a day before it is due, or that the day has passed.
     *
     * @return list<array<string, mixed>>
     */
    private function opinions(int $tenantId, DateTimeImmutable $local): array
    {
        $utc = new DateTimeZone('UTC');
        $midnight = $local->setTime(0, 0);
        $stmt = $this->db->prepare(
            "SELECT o.reviewer_profile_id AS profile_id, o.route_id, o.step_id, o.requested_at AS created_at, dr.subject_type, dr.subject_id, 1 AS opinion,
                    CASE WHEN o.reminded_at >= :today OR o.late_told_at >= :today
                           OR (o.reminded_at IS NULL AND o.due_at >= :tomorrow AND o.due_at < :day_after)
                           OR (o.late_told_at IS NULL AND o.due_at >= :today AND o.due_at < :tomorrow) THEN 1 ELSE 0 END AS told
               FROM route_opinions o
               JOIN document_routes dr ON dr.id = o.route_id AND dr.tenant_id = o.tenant_id
               LEFT JOIN documents d ON d.id = dr.document_id AND d.tenant_id = o.tenant_id
               LEFT JOIN form_submissions fs ON dr.subject_type = :submission AND fs.id = dr.subject_id AND fs.tenant_id = o.tenant_id
              WHERE o.tenant_id = :tenant_id AND o.closed_at IS NULL AND o.requested_at < :today
                AND dr.superseded_by_route_id IS NULL AND d.withdrawn_at IS NULL AND fs.withdrawn_at IS NULL
                AND EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = o.tenant_id AND m.profile_id = o.reviewer_profile_id AND m.status = 'active')
              ORDER BY o.requested_at, o.id"
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':submission' => FormSubmissionRouteSubject::TYPE,
            ':today' => $midnight->setTimezone($utc)->format('Y-m-d H:i:s'),
            ':tomorrow' => $midnight->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
            ':day_after' => $midnight->modify('+2 days')->setTimezone($utc)->format('Y-m-d H:i:s'),
        ]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Approved before today, and nobody has said the certificate is signed: it waits for
     * whoever approved it, and the applicant hears nothing until then (WHIT-1866).
     *
     * @return list<array<string, mixed>>
     */
    private function certificates(int $tenantId, DateTimeImmutable $local): array
    {
        $stmt = $this->db->prepare(
            "SELECT e.actor_profile_id AS profile_id, c.route_id, e.step_id, e.occurred_at AS created_at, dr.subject_type, dr.subject_id, 1 AS certificate
               FROM route_certificates c
               JOIN document_routes dr ON dr.id = c.route_id AND dr.tenant_id = c.tenant_id
               JOIN document_route_events e ON e.route_id = c.route_id AND e.tenant_id = c.tenant_id
                AND e.id = (SELECT MAX(v.id) FROM document_route_events v WHERE v.route_id = c.route_id AND v.tenant_id = c.tenant_id AND v.verdict IS NOT NULL)
               JOIN form_submissions fs ON fs.id = dr.subject_id AND fs.tenant_id = c.tenant_id
              WHERE c.tenant_id = :tenant_id AND c.told_at IS NULL AND e.verdict = :approved AND e.occurred_at < :today
                AND dr.subject_type = :submission AND dr.superseded_by_route_id IS NULL AND fs.withdrawn_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM document_route_recipients r
                                 WHERE r.route_id = c.route_id AND r.tenant_id = c.tenant_id AND r.closed_by_event_id IS NULL)
                AND EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = c.tenant_id AND m.profile_id = e.actor_profile_id AND m.status = 'active')
              ORDER BY e.occurred_at, c.route_id"
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':approved' => RouteVerdict::APPROVED,
            ':submission' => FormSubmissionRouteSubject::TYPE,
            ':today' => $local->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The holder, or who decides for them while they are away. */
    private function decider(AwayService $away, int $tenantId, int $holder, string $day): int
    {
        $delegate = (int) ($away->inForceOn($tenantId, $holder, $day)['delegate']['id'] ?? 0);

        return $delegate > 0 && $away->decidesFor($tenantId, $delegate, $holder, AwayService::FLOWS, $day) ? $delegate : $holder;
    }

    /**
     * @param non-empty-array<int, array{since: DateTimeImmutable, type: string, id: int, certificate: bool}> $routes oldest first
     * @return array{subject: string, content: EmailContent}
     */
    private function words(string $language, array $routes, DateTimeImmutable $local): array
    {
        $ar = $language === 'ar';
        $count = count($routes);
        $oldest = $routes[array_key_first($routes)];
        $documents = array_filter($routes, static fn (array $one): bool => $one['type'] !== DocumentRouteSubject::TYPE) === [];
        $days = max(1, (int) $oldest['since']->setTimezone($local->getTimezone())->setTime(0, 0)->diff($local->setTime(0, 0))->days);

        if ($ar) {
            $what = $documents
                ? self::arabic($count, 'مستند واحد', 'مستندان', 'مستندات', 'مستندًا', 'مستند')
                : self::arabic($count, 'طلب واحد', 'طلبان', 'طلبات', 'طلبًا', 'طلب');
            $since = self::arabic($days, 'يوم واحد', 'يومين', 'أيام', 'يومًا', 'يوم');
            $subject = 'بانتظارك: ' . $what;
            $line = $count === 1 ? "وصل إليك منذ {$since}." : "أقدمها ينتظر منذ {$since}.";
        } else {
            $what = $count . ' ' . ($documents ? 'document' : 'request') . ($count === 1 ? '' : 's');
            $since = $days . ($days === 1 ? ' day' : ' days');
            $subject = $what . ($count === 1 ? ' waits for you' : ' wait for you');
            $line = $count === 1 ? "It came to you {$since} ago." : "The oldest has waited {$since}.";
        }
        if ($count === 1 && $oldest['certificate']) {
            $subject = $ar ? 'شهادة بانتظار توقيعك' : 'A certificate waits for your signature';
            $line = $ar
                ? "تمت الموافقة منذ {$since}. اطبع الشهادة ووقّعها، ثم أخبر مقدّم الطلب من أين يستلمها."
                : "It was approved {$since} ago. Print it and sign it, then tell the applicant where to collect it.";
        }
        // One opens itself; more open the list.
        $path = $count === 1
            ? '/admin/routes/' . rawurlencode($oldest['type']) . '/' . $oldest['id'] . ($oldest['certificate'] ? '?at=paper' : '')
            : '/admin/inbox';

        return ['subject' => $subject, 'content' => new EmailContent(
            heading: $subject,
            paragraphs: [$line],
            ctaLabel: match (true) {
                $count === 1 => $ar ? 'افتحه' : 'Open it',
                default => $ar ? 'اعرض ما ينتظرك' : 'See what waits',
            },
            ctaUrl: rtrim($this->appUrl, '/') . $path,
            preheader: $line,
            notice: $ar
                ? 'رسالة واحدة في أيام العمل، ما دام هناك ما ينتظرك. أوقفها من التفضيلات › الإشعارات.'
                : 'One email on work days, while something waits. Stop these in Preferences › Notifications.',
            language: $language,
        )];
    }

    /** A number with its noun: one, two, 3 to 10, 11 to 99, and round hundreds. */
    private static function arabic(int $n, string $one, string $two, string $few, string $many, string $hundred): string
    {
        $rest = $n % 100;

        return match (true) {
            $n === 1 => $one,
            $n === 2 => $two,
            $rest >= 3 && $rest <= 10 => "{$n} {$few}",
            $rest >= 11 => "{$n} {$many}",
            default => "{$n} {$hundred}",
        };
    }

    private function language(int $tenantId, int $profileId): string
    {
        // One person's own language, by the id this workspace's item names.
        $stmt = $this->db->prepare('SELECT language_code FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);
        $code = strtolower(substr((string) $stmt->fetchColumn(), 0, 2));

        return in_array($code, ['ar', 'en'], true) ? $code : ($this->sender->language($tenantId) === 'ar' ? 'ar' : 'en');
    }

    /** @return list<int> */
    private function tenants(): array
    {
        // @tenant-guard-ignore: lists the workspaces the daily email visits; every later query is scoped to one
        $stmt = $this->db->query('SELECT tenant_id FROM document_route_recipients WHERE closed_by_event_id IS NULL
            UNION SELECT tenant_id FROM route_certificates WHERE told_at IS NULL ORDER BY tenant_id');

        return $stmt === false ? [] : array_map(intval(...), array_values($stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
