<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Sdk\JobInterface;

/**
 * Each open goal's snapshot for the day, and the one quiet check-in reminder
 * (WHIT-1512, design section 48 §3, §7, GK.7). Queued once an hour by
 * `schedule:run`, because each workspace's day starts at its own hour; both
 * halves do nothing a second time on the same day, so an hour missed or run
 * twice changes nothing.
 *
 * The reminder goes to the goal's owner (or the person of a personal goal) in
 * Whity only, never by email, and only once until they check in.
 */
final class GoalsDailyJob implements JobInterface
{
    public const NAME = 'core.goals.daily';

    /**
     * @param \Closure(): Goals $goals
     * @param \Closure(int, int, string, array{subject: string, body: string, subjectAr: string, bodyAr: string, url: string}): void $notify
     *     `(tenant, profile, type, message)`
     */
    public function __construct(private readonly \Closure $goals, private readonly \Closure $notify)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $goals = ($this->goals)();
        $snapshots = 0;
        $reminders = 0;
        foreach ($goals->tenantsWithOpenGoals() as $tenantId) {
            try {
                $snapshots += $goals->snapshot($tenantId);
                foreach ($goals->dueReminders($tenantId) as $due) {
                    ($this->notify)($tenantId, $due['profile_id'], 'goals.check_in_due', [
                        'subject' => 'Time for a check-in: ' . $due['title'],
                        'body' => 'Write a sentence or two on what moved and what is in the way.',
                        'subjectAr' => 'حان وقت التحديث: ' . $due['title'],
                        'bodyAr' => 'اكتب جملة أو اثنتين عمّا تقدّم وما يعترض الطريق.',
                        'url' => '/goals/' . $due['goal_id'],
                    ]);
                    $reminders++;
                }
            } catch (\Throwable $e) {
                \Whity\Core\Log\ScrubbedErrorLog::failure('[GoalsDailyJob] workspace ' . $tenantId . ' failed', $e);
            }
        }

        return ['snapshots' => $snapshots, 'reminders' => $reminders];
    }
}
