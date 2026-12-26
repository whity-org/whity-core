<?php

declare(strict_types=1);

namespace Whity\Core\Scheduler;

use DateTimeImmutable;
use Whity\Core\Queue\QueueService;
use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * Core's jobs that run once a day or once a month (WHIT-2135).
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
    private const CLOCK_WAS_WRONG_DAYS = 2;

    /** Job => [idempotency key before the date, time, day of the month or null for every day]. */
    private const JOBS = [
        // Plugins' lists for private chats (WHIT-1741).
        \Whity\Core\Chat\Lists\ChatListsCheckJob::NAME => ['chat-lists-check-', '02:40', null],
        // Earlier words of private chats older than 30 days (WHIT-1744).
        \Whity\Core\Chat\PrivateChats\PrivateChatKeptWordsJob::NAME => ['private-chat-kept-words-', '02:50', null],
        // What vendors pay their platforms, asked again (WHIT-1519).
        \Whity\Core\Platform\VendorPaymentsJob::NAME => ['platform-vendor-payments-', '03:00', null],
        // Private chats whose year is over (WHIT-1747).
        \Whity\Core\Chat\PrivateChats\PrivateChatKeepingJob::NAME => ['private-chat-keeping-', '03:10', null],
        // External-calendar failures older than a week (WHIT-1440, AP.17).
        \Whity\Core\Calendar\BusyCheckPruneJob::NAME => ['calendar-busy-check-prune-', '03:20', null],
        // What webhooks were sent more than 30 days ago (WHIT-1505).
        \Whity\Core\Webhooks\WebhooksPruneJob::NAME => ['webhooks-prune-', '03:30', null],
        // The apps' event feed older than a week (WHIT-1600).
        \Whity\Core\Events\DeviceEventsPruneJob::NAME => ['device-events-prune-', '03:35', null],
        // The sync log of connected products older than 30 days (WHIT-1583).
        \Whity\Core\Connectors\ConnectorsPruneJob::NAME => ['connectors-prune-', '03:40', null],
        // Errors past error_tracking.retention_days (WHIT-1761).
        \Whity\Core\Observability\Jobs\PruneErrorsJob::NAME => ['errors-prune-', '03:45', null],
        // People's rows in a comparison of looks that ended 30 days ago (WHIT-1819).
        \Whity\Core\Look\LookPutAwayJob::NAME => ['looks-put-away-', '03:50', null],
        // Batches expiring and expired; each batch is told once (WHIT-1235).
        \Whity\Core\Inventory\LotExpiryJob::NAME => ['inventory-lot-expiry-', '05:00', null],
        // Deals gone quiet, told to their owners (WHIT-1459).
        \Whity\Core\Crm\DealsQuietJob::NAME => ['crm-deals-quiet-', '06:00', null],
        // The hourly rate and the usual hours of proposals (WHIT-1484).
        \Whity\Core\Proposals\ProposalsMonthlyJob::NAME => ['proposals-monthly-', '05:00', 5],
    ];

    /** Both on one connection: what was queued and the job are written together. */
    public function __construct(
        private readonly GlobalSettingsRepository $globals,
        private readonly QueueService $queue,
    ) {
    }

    /**
     * Queue what is due and hasn't been queued for its day or month.
     *
     * @param \Closure(string, \Throwable): void $failed one that can't be queued doesn't hold up the others; it is tried again next round
     * @return list<string> the jobs queued
     */
    public function queueDue(DateTimeImmutable $now, \Closure $failed): array
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $queued = [];
        foreach (self::JOBS as $job => [$prefix, $time, $day]) {
            try {
                $due = self::latest($now, $time, $day);
                $value = $due->format('YmdHi');
                $last = $this->globals->get(self::KEY . $job);
                $ahead = $now->modify('+' . self::CLOCK_WAS_WRONG_DAYS . ' days')->format('YmdHi');
                if ($last !== null && $last >= $value && $last <= $ahead) {
                    continue;
                }
                // The first round of an installation queues nothing of the past, nor does a clock that was put right.
                $wanted = $last === null || $last > $ahead
                    ? $now->format('YmdHi') === $value
                    : $day === null || $due >= $now->modify('-' . self::MONTHLY_LATE_DAYS . ' days');
                $this->globals->atomically(function () use ($job, $prefix, $day, $due, $value, $last, $wanted, &$queued): void {
                    $mine = $last === null
                        ? $this->globals->setIfAbsent(self::KEY . $job, $value)
                        : $this->globals->compareAndSet(self::KEY . $job, $last, $value);
                    if ($mine && $wanted && $this->queue->dispatch($job, [], [
                        'tenant_id' => 0,
                        'idempotency_key' => $prefix . $due->format($day === null ? 'Ymd' : 'Ym'),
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

    /** The last time it was due, up to now. */
    private static function latest(DateTimeImmutable $now, string $time, ?int $day): DateTimeImmutable
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $time));
        if ($day === null) {
            $due = $now->setTime($hour, $minute);

            return $due <= $now ? $due : $due->modify('-1 day');
        }
        $due = $now->setDate((int) $now->format('Y'), (int) $now->format('n'), $day)->setTime($hour, $minute);

        return $due <= $now ? $due : $due->modify('-1 month');
    }
}
