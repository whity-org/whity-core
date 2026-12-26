<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing\Jobs;

use DateTimeImmutable;
use PDO;
use Throwable;
use Whity\Core\Calendar\CalendarSettings;
use Whity\Core\Document\Routing\AnswerTime;
use Whity\Core\Document\Routing\HandedOverNotice;
use Whity\Core\Document\Routing\RouteAdministrators;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Sdk\JobInterface;

/**
 * Tells people once that an answer is late (WHIT-2133).
 *
 * Queued hourly; it speaks from 9:00 to 18:00 where the workspace is, never on its
 * weekend. Each person with something that became late gets one notice, however
 * many there are, or their stand-in does while they are away. The administrators
 * get one that says how many, at most once a day. An item is told of once and
 * never again; given to somebody else it is a new item, and its time starts anew.
 *
 * Only what became late in the last days is told of. Whatever is older, because the
 * workspace turned this on or shortened a step's days, is shown as late on the page
 * and marked as told, so nobody gets a flood.
 *
 * A page of items costs the same few queries whether it holds one or five hundred.
 */
final class LateAnswersJob implements JobInterface
{
    public const NAME = 'core.documents.late_answers';
    public const TYPE = 'document.routing.late';
    public const TYPE_ADMINISTRATORS = 'document.routing.late_summary';

    private const DAY = 86400;
    private const FROM_HOUR = 9;
    private const TO_HOUR = 18;
    /** Working days late after which nobody is told any more. */
    private const NEWS = 2;

    /** @param (\Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
        private readonly NotificationDispatcher $notifications,
        private readonly WorkspaceRecipients $recipients,
        private readonly SharedStoreInterface $store,
        private readonly int $page = 500,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function handle(array $payload): array
    {
        $told = 0;
        foreach ($this->tenants() as $tenantId) {
            try {
                $told += $this->workspace($tenantId);
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[routing] telling people that an answer is late failed', $e);
            }
        }

        return ['told' => $told];
    }

    private function workspace(int $tenantId): int
    {
        $calendar = CalendarSettings::fromSettings($this->settings->effective($tenantId));
        $local = ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now'))->setTimezone($calendar->zone);
        $hour = (int) $local->format('G');
        if ($hour < self::FROM_HOUR || $hour >= self::TO_HOUR || in_array((int) $local->format('N'), $calendar->weekendDays, true)) {
            return 0;
        }

        [$people, $forms, $documents] = $this->becameLate($tenantId);
        $channels = RoutingNotifications::channelsFor($this->settings, $tenantId);
        if ($channels === []) {
            return 0;
        }
        foreach ($people as $profileId => $items) {
            $this->tellHolder($tenantId, $profileId, array_values($items), $channels);
        }
        $this->tellAdministrators($tenantId, $forms, $documents, $channels, $local->format('Y-m-d'));

        return count($people);
    }

    /**
     * What became late, marked as told before anybody hears, so that two runs at
     * once never tell anybody twice.
     *
     * @return array{0: array<int, array<int, array{type: string, id: int, title: string}>>, 1: int, 2: int}
     *         the items by who hears of them, then how many forms and how many documents
     */
    private function becameLate(int $tenantId): array
    {
        $time = new AnswerTime($this->db, $this->settings, $this->clock);
        if ($time->days($tenantId) === 0 && !$this->anyOwnDays($tenantId)) {
            return [[], 0, 0];
        }
        $page = $this->db->prepare(
            "SELECT r.id, r.route_id, r.step_id, r.profile_id, r.created_at, st.answer_days, dr.subject_type, dr.subject_id, dr.title
               FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = r.tenant_id
               JOIN document_route_steps st ON st.id = r.step_id AND st.tenant_id = r.tenant_id
               LEFT JOIN documents d ON d.id = r.document_id AND d.tenant_id = r.tenant_id
               LEFT JOIN form_submissions fs ON dr.subject_type = 'form_submission' AND fs.id = dr.subject_id AND fs.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.id > :after AND r.role = 'step' AND r.closed_by_event_id IS NULL AND r.late_told_at IS NULL
                AND dr.superseded_by_route_id IS NULL AND d.withdrawn_at IS NULL AND fs.withdrawn_at IS NULL
                -- Nobody can answer for somebody without access: administrators hear of that another way (WHIT-1373).
                AND EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = r.tenant_id AND m.profile_id = r.profile_id AND m.status = 'active')
              ORDER BY r.id ASC LIMIT :page"
        );
        $repository = new RouteRecipientRepository($this->db);
        $standIns = [];
        $people = [];
        $forms = [];
        $documents = [];
        $after = 0;
        do {
            $page->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
            $page->bindValue(':after', $after, PDO::PARAM_INT);
            $page->bindValue(':page', $this->page, PDO::PARAM_INT);
            $page->execute();
            $rows = array_values($page->fetchAll(PDO::FETCH_ASSOC));
            $late = $time->late($tenantId, array_map(self::item(...), $rows));
            $claimed = $this->claim($tenantId, array_keys($late));
            $instead = $repository->heardByStandIn($tenantId, array_values(array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'route_id' => (int) $row['route_id'], 'step_id' => (int) $row['step_id'], 'profile_id' => (int) $row['profile_id']],
                array_filter($rows, static fn (array $row): bool => isset($claimed[(int) $row['id']]) && $late[(int) $row['id']] <= self::NEWS),
            )), $standIns);
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                if (!isset($claimed[$after]) || $late[$after] > self::NEWS) {
                    continue;
                }
                $hears = $instead[$after] ?? (int) $row['profile_id'];
                $key = (int) $row['route_id'];
                $people[$hears][$key] = ['type' => (string) $row['subject_type'], 'id' => (int) $row['subject_id'], 'title' => trim((string) $row['title'])];
                RouteAdministrators::isForm((string) $row['subject_type']) ? $forms[$key] = true : $documents[$key] = true;
            }
        } while (count($rows) === $this->page);

        return [$people, count($forms), count($documents)];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, route_id: int, step_id: int, created_at: string, answer_days: ?int}
     */
    private static function item(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'route_id' => (int) $row['route_id'],
            'step_id' => (int) $row['step_id'],
            'created_at' => (string) $row['created_at'],
            'answer_days' => $row['answer_days'] === null ? null : (int) $row['answer_days'],
        ];
    }

    /**
     * @param list<int> $ids
     * @return array<int, true> those this run marked, and no other did
     */
    private function claim(int $tenantId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "UPDATE document_route_recipients SET late_told_at = NOW()
              WHERE tenant_id = ? AND id IN ({$marks}) AND late_told_at IS NULL AND closed_by_event_id IS NULL RETURNING id"
        );
        $stmt->execute([$tenantId, ...$ids]);

        return array_fill_keys(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * @param list<array{type: string, id: int, title: string}> $items
     * @param list<string> $channels
     */
    private function tellHolder(int $tenantId, int $profileId, array $items, array $channels): void
    {
        $count = count($items);
        $one = $items[0];
        if ($count === 1) {
            $form = RouteAdministrators::isForm($one['type']);
            $title = $one['title'] !== '' ? $one['title'] : ($form ? 'A form' : 'A document');
            $titleAr = $one['title'] !== '' ? $one['title'] : ($form ? 'نموذج' : 'مستند');
            $words = [
                "Late: {$title}",
                'It still waits for your answer. This is the only notice about it.',
                "متأخر: {$titleAr}",
                'ما زال بانتظار ردّك. هذا هو الإشعار الوحيد عنه.',
            ];
        } else {
            $words = [
                "{$count} answers are late",
                'They still wait for you. This is the only notice about them.',
                'ردود متأخرة: ' . $count,
                'ما زالت بانتظارك. هذا هو الإشعار الوحيد عنها.',
            ];
        }
        $this->send($tenantId, $profileId, self::TYPE, $channels, $words, $count === 1
            ? ['subject_type' => $one['type'], 'subject_id' => $one['id'], 'url' => '/admin/routes/' . $one['type'] . '/' . $one['id']]
            : ['url' => '/admin/inbox']);
    }

    /** @param list<string> $channels */
    private function tellAdministrators(int $tenantId, int $forms, int $documents, array $channels, string $day): void
    {
        // Each hears only of what they look after; an owner looks after both.
        $counts = [];
        foreach ([[true, $forms], [false, $documents]] as [$form, $count]) {
            foreach ($count === 0 ? [] : RouteAdministrators::people($this->db, $this->recipients, $tenantId, $form) as $profileId) {
                $counts[$profileId] = ($counts[$profileId] ?? 0) + $count;
            }
        }
        if ($counts === [] || $this->store->increment("late-answers:{$tenantId}:{$day}", self::DAY) > 1) {
            return;
        }
        foreach ($counts as $profileId => $count) {
            $this->send($tenantId, $profileId, self::TYPE_ADMINISTRATORS, $channels, [
                $count === 1 ? '1 approval became late today' : "{$count} approvals became late today",
                'See who has ' . ($count === 1 ? 'it' : 'them') . ', remind them, or hand over to somebody else.',
                'موافقات تأخرت اليوم: ' . $count,
                'اعرف لدى من هي، وذكّرهم، أو انقلها إلى شخص آخر.',
            ], ['url' => HandedOverNotice::PAGE . '?show=late']);
        }
    }

    /**
     * @param list<string> $channels
     * @param array{0: string, 1: string, 2: string, 3: string} $words subject and body, English then Arabic
     * @param array<string, mixed> $data
     */
    private function send(int $tenantId, int $profileId, string $type, array $channels, array $words, array $data): void
    {
        try {
            $this->notifications->dispatch($tenantId, $profileId, $type, [
                'channels' => $channels,
                'subject' => mb_substr($words[0], 0, 250),
                'body' => $words[1],
                'data' => $data + ['subjectAr' => mb_substr($words[2], 0, 250), 'bodyAr' => $words[3]],
            ]);
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[routing] telling somebody that an answer is late failed', $e);
        }
    }

    private function anyOwnDays(int $tenantId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM document_route_steps WHERE tenant_id = :tenant_id AND answer_days IS NOT NULL LIMIT 1');
        $stmt->execute([':tenant_id' => $tenantId]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    /** @return list<int> */
    private function tenants(): array
    {
        // @tenant-guard-ignore: lists the workspaces this visits; every later query is scoped to one
        $stmt = $this->db->query('SELECT DISTINCT tenant_id FROM document_route_recipients WHERE closed_by_event_id IS NULL AND late_told_at IS NULL ORDER BY tenant_id');

        return $stmt === false ? [] : array_map(intval(...), array_values($stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
