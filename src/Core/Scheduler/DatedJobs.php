<?php

declare(strict_types=1);

namespace Whity\Core\Scheduler;

use DateTimeImmutable;
use Whity\Core\Queue\QueueService;
use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * Core's jobs that run once an hour, once a day or once a month (WHIT-2135).
 *
 * Each is queued at the first round at or after its time, so a scheduler that
 * was away in that very minute queues it when it is back: once, and only the
 * latest time, however long it was away. All times are UTC.
 *
 * What was queued last is kept in `app_settings`, under internal keys like
 * {@see SchedulerHeartbeat}'s. It is written in one transaction with the job, so
 * a cut leaves both or neither, and of two schedulers only one gets to write it.
 */
final class DatedJobs
{
    public const KEY = 'scheduler.queued.';

    /** A monthly job that missed its time by more than this waits for the next month. */
    private const MONTHLY_LATE_DAYS = 3;

    /**
     * A kept time this far ahead comes from a clock that was wrong. Anything
     * nearer has been queued already, by a clock that was set back since or by
     * another scheduler whose clock is a little ahead.
     */
    private const CLOCK_WAS_WRONG = ['hour' => '+2 hours', 'day' => '+2 days', 'month' => '+2 days'];

    /**
     * Job => [idempotency key, the date behind it, minute, hour or null for every hour, day of the month or null for every day].
     *
     * @var array<string, array{string, string, int, int|null, int|null}>
     */
    private const JOBS = [
        // Cash payments about to end; each payment's reminder goes out once (WHIT-1153).
        \Whity\Core\Billing\Cash\CashRemindersJob::NAME => ['billing-cash-reminders-', 'YmdHi', 0, null, null],
        // Loyalty stamps and points past their last day: a day ends at another hour in another time zone (WHIT-1522).
        \Whity\Core\Loyalty\LoyaltyExpiryJob::NAME => ['loyalty-expiry-', 'YmdHi', 0, null, null],
        // The agents' daily summary: only where it is 18:00, at most once a day per person (EM.1).
        \Whity\Core\Notification\Jobs\AgentDailySummaryJob::NAME => ['agents-daily-summary-', 'YmdHi', 0, null, null],
        // Reminders about unfinished forms, only in the workspace's daytime (WHIT-1762).
        \Whity\Core\Form\FormDraftRemindersJob::NAME => ['forms-unfinished-', 'YmdHi', 0, null, null],
        // What waits for each person: in the workspace's daytime, on its work days, at most once a day (WHIT-1874).
        \Whity\Core\Document\Routing\Jobs\WaitingEmailJob::NAME => ['documents-waiting-email-', 'YmdHi', 0, null, null],
        // What waits at a step whose people have all left; told at most once a week for each (WHIT-1373).
        \Whity\Core\Document\Routing\Jobs\WaitingForNobodyJob::NAME => ['documents-waiting-for-nobody-', 'YmdHi', 0, null, null],
        // What became late: in the workspace's daytime, on its work days, once about each item (WHIT-2133).
        \Whity\Core\Document\Routing\Jobs\LateAnswersJob::NAME => ['documents-late-answers-', 'YmdHi', 0, null, null],
        // People away whose stand-in can't act any more; told once (WHIT-2134).
        \Whity\Core\Delegation\Jobs\StandInGoneJob::NAME => ['delegation-stand-in-gone-', 'YmdHi', 0, null, null],
        // End-of-day marking; each workspace that turned it on marks only its own ended days (WHIT-1427, AP.4).
        \Whity\Core\Calendar\AttendanceAutoMarkJob::NAME => ['calendar-attendance-auto-', 'YmdHi', 0, null, null],
        // KPIs; each workspace is counted once after its own day ends (WHIT-1511).
        \Whity\Core\Goals\KpiCountJob::NAME => ['goals-count-kpis-', 'YmdHi', 0, null, null],
        // Goals' daily snapshots and check-in reminders; each workspace's day is taken once (WHIT-1512).
        \Whity\Core\Goals\GoalsDailyJob::NAME => ['goals-daily-', 'YmdHi', 5, null, null],
        // Private chats' summary and emails: only where it is 18:00, once a day (WHIT-1746).
        \Whity\Core\Chat\PrivateChats\PrivateChatDailyJob::NAME => ['private-chat-daily-', 'YmdHi', 0, null, null],
        // MCP idempotency keys older than a day (WHIT-931).
        \Whity\Mcp\Tools\McpCallKeysPruneJob::NAME => ['mcp-call-keys-prune-', 'YmdHi', 0, null, null],
        // Secret fields of decided AI app requests (WHIT-2092).
        \Whity\Core\Agent\DecidedSecretsJob::NAME => ['agent-decided-secrets-', 'YmdHi', 0, null, null],
        // Copies of workspaces past their week (WHIT-1367).
        \Whity\Core\Tenant\Export\WorkspaceExportsSweepJob::NAME => ['workspace-exports-sweep-', 'YmdHi', 0, null, null],
        // Workspaces whose 14 days are over, and those half done (WHIT-1368).
        \Whity\Core\Tenant\Deletion\WorkspacePurgeJob::NAME => ['workspace-purge-', 'YmdHi', 0, null, null],
        // The usage ledger's snapshot meters: every hour tries, the day's key keeps it to one run (section 33 §5).
        \Whity\Core\Usage\UsageSnapshotJob::NAME => ['usage-snapshot-', 'Ymd', 0, null, null],
        // Sent quotes past their valid-until date (WHIT-1321).
        \Whity\Core\Sales\QuoteExpiryJob::NAME => ['sales-quote-expiry-', 'YmdHi', 0, null, null],
        // Accepted proposals and their tasks in Taskaat (WHIT-1486).
        \Whity\Core\Proposals\ProposalProjectsJob::NAME => ['proposals-projects-', 'YmdHi', 0, null, null],
        // The files of documents and forms deleted 30 days ago (WHIT-2041).
        \Whity\Core\Storage\UnusedFilesJob::NAME => ['unused-files-', 'Ymd', 0, 0, null],
        // Problem reports past their time, and pictures whose report is gone (WHIT-2180).
        \Whity\Core\ProblemReports\ProblemReportsCleanupJob::NAME => ['problem-reports-clean-up-', 'YmdHi', 20, null, null],
        // Files attached to forms that were never sent: deleted only where somebody turned that on (WHIT-1913).
        \Whity\Core\Form\FormUploadsSweepJob::NAME => ['forms-uploads-sweep-', 'YmdHi', 10, null, null],
        // The same files: counted, not deleted (WHIT-1913).
        \Whity\Core\Form\UnsentUploadsCountJob::NAME => ['forms-unsent-uploads-', 'Ymd', 30, 2, null],
        // Plugins' lists for private chats (WHIT-1741).
        \Whity\Core\Chat\Lists\ChatListsCheckJob::NAME => ['chat-lists-check-', 'Ymd', 40, 2, null],
        // Earlier words of private chats older than 30 days (WHIT-1744).
        \Whity\Core\Chat\PrivateChats\PrivateChatKeptWordsJob::NAME => ['private-chat-kept-words-', 'Ymd', 50, 2, null],
        // What vendors pay their platforms, asked again (WHIT-1519).
        \Whity\Core\Platform\VendorPaymentsJob::NAME => ['platform-vendor-payments-', 'Ymd', 0, 3, null],
        // Private chats whose year is over (WHIT-1747).
        \Whity\Core\Chat\PrivateChats\PrivateChatKeepingJob::NAME => ['private-chat-keeping-', 'Ymd', 10, 3, null],
        // External-calendar failures older than a week (WHIT-1440, AP.17).
        \Whity\Core\Calendar\BusyCheckPruneJob::NAME => ['calendar-busy-check-prune-', 'Ymd', 20, 3, null],
        // What webhooks were sent more than 30 days ago (WHIT-1505).
        \Whity\Core\Webhooks\WebhooksPruneJob::NAME => ['webhooks-prune-', 'Ymd', 30, 3, null],
        // The apps' event feed older than a week (WHIT-1600).
        \Whity\Core\Events\DeviceEventsPruneJob::NAME => ['device-events-prune-', 'Ymd', 35, 3, null],
        // The sync log of connected products older than 30 days (WHIT-1583).
        \Whity\Core\Connectors\ConnectorsPruneJob::NAME => ['connectors-prune-', 'Ymd', 40, 3, null],
        // Errors past error_tracking.retention_days (WHIT-1761).
        \Whity\Core\Observability\Jobs\PruneErrorsJob::NAME => ['errors-prune-', 'Ymd', 45, 3, null],
        // People's rows in a comparison of looks that ended 30 days ago (WHIT-1819).
        \Whity\Core\Look\LookPutAwayJob::NAME => ['looks-put-away-', 'Ymd', 50, 3, null],
        // Batches expiring and expired; each batch is told once (WHIT-1235).
        \Whity\Core\Inventory\LotExpiryJob::NAME => ['inventory-lot-expiry-', 'Ymd', 0, 5, null],
        // Deals gone quiet, told to their owners (WHIT-1459).
        \Whity\Core\Crm\DealsQuietJob::NAME => ['crm-deals-quiet-', 'Ymd', 0, 6, null],
        // The hourly rate and the usual hours of proposals (WHIT-1484).
        \Whity\Core\Proposals\ProposalsMonthlyJob::NAME => ['proposals-monthly-', 'Ym', 0, 5, 5],
    ];

    /** Both on one connection: what was queued and the job are written together. */
    public function __construct(
        private readonly GlobalSettingsRepository $globals,
        private readonly QueueService $queue,
    ) {
    }

    /**
     * Queue what is due and hasn't been queued for its hour, day or month.
     *
     * @param \Closure(string, \Throwable): void $failed one that can't be queued doesn't hold up the others; it is tried again next round
     * @return list<string> the jobs queued
     */
    public function queueDue(DateTimeImmutable $now, \Closure $failed): array
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $queued = [];
        foreach (self::JOBS as $job => [$prefix, $format, $minute, $hour, $day]) {
            $every = self::every($hour, $day);
            try {
                $due = self::latest($now, $minute, $hour, $day);
                $value = $due->format('YmdHi');
                $last = $this->globals->get(self::KEY . $job);
                $ahead = $now->modify(self::CLOCK_WAS_WRONG[$every])->format('YmdHi');
                if ($last !== null && $last >= $value && $last <= $ahead) {
                    continue;
                }
                // The first round of an installation queues nothing of the past, nor does a clock that was put right.
                $wanted = $last === null || $last > $ahead
                    ? $now->format('YmdHi') === $value
                    : $every !== 'month' || $due >= $now->modify('-' . self::MONTHLY_LATE_DAYS . ' days');
                $this->globals->atomically(function () use ($job, $prefix, $format, $due, $value, $last, $wanted, &$queued): void {
                    $mine = $last === null
                        ? $this->globals->setIfAbsent(self::KEY . $job, $value)
                        : $this->globals->compareAndSet(self::KEY . $job, $last, $value);
                    if ($mine && $wanted && $this->queue->dispatch($job, [], [
                        'tenant_id' => 0,
                        'idempotency_key' => $prefix . $due->format($format),
                    ]) !== null) {
                        $queued[] = $job;
                    }
                });
            } catch (\Throwable $e) {
                $queued = array_values(array_diff($queued, [$job]));
                $failed($job, $e);
            }
        }

        return $queued;
    }

    /** @return 'hour'|'day'|'month' */
    private static function every(?int $hour, ?int $day): string
    {
        return $day !== null ? 'month' : ($hour !== null ? 'day' : 'hour');
    }

    /** The last time it was due, up to now. */
    private static function latest(DateTimeImmutable $now, int $minute, ?int $hour, ?int $day): DateTimeImmutable
    {
        $due = $now->setTime($hour ?? (int) $now->format('G'), $minute);
        if ($day !== null) {
            $due = $due->setDate((int) $now->format('Y'), (int) $now->format('n'), $day);
        }
        if ($due <= $now) {
            return $due;
        }

        return $due->modify('-1 ' . self::every($hour, $day));
    }
}
