<?php

declare(strict_types=1);

namespace Whity\Core\Delegation;

use PDO;
use Throwable;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * What a stand-in, and the people who count on one, are told (WHIT-2134):
 *
 *  - {@see self::NAMED}: somebody chose you, from when until when and for what;
 *  - {@see self::GONE}: the person you chose can't act here any more. The person
 *    away hears it, and so do the owners and whoever looks after delegations
 *    ({@see Jobs\StandInGoneJob});
 *  - {@see self::OVER}: you don't stand in any more.
 *
 * A period is what {@see AwayService::current()} answers.
 *
 * @phpstan-type Period array<string, mixed>
 */
final class StandInNotice
{
    public const NAMED = 'away.stand_in';
    public const GONE = 'away.stand_in_gone';
    public const OVER = 'away.stand_in_over';

    private const COVERS = [
        AwayService::FLOWS => ['approvals in flows', 'الموافقات في المسارات'],
        AwayService::PROPOSALS => ['what their agents suggest', 'اقتراحات مساعديهم'],
        AwayService::DOCUMENTS => ['documents to sign', 'مستندات للتوقيع'],
        AwayService::PLUGINS => ['approvals in plugins', 'الموافقات في الإضافات'],
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $notifications,
        private readonly WorkspaceRecipients $recipients,
    ) {
    }

    /**
     * Tells whoever was chosen, and whoever was chosen before them. Saving the same
     * again tells nobody.
     *
     * @param Period $period
     * @param Period|null $before the open period it replaced
     */
    public function named(int $tenantId, array $period, ?array $before): bool
    {
        $told = static fn (array $one): array => [$one['delegate']['id'], $one['startsOn'], $one['backOn'], $one['covers']];
        if ($before !== null && $told($before) === $told($period)) {
            return false;
        }
        if ($before !== null && $before['delegate']['id'] !== $period['delegate']['id']) {
            try {
                $this->over($tenantId, $before);
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[away] telling a stand-in that somebody else was chosen failed', $e);
            }
        }
        $away = (int) $period['profile']['id'];
        [$name, $nameAr] = $this->names($tenantId, [$away])[$away];
        [$from, $fromAr] = $this->day($tenantId, (string) $period['startsOn']);
        [$back, $backAr] = $this->day($tenantId, (string) $period['backOn']);
        $covers = array_values(array_intersect_key(self::COVERS, array_flip($period['covers'])));

        $this->tell(
            $tenantId,
            (int) $period['delegate']['id'],
            self::NAMED,
            [
                "You stand in for {$name}",
                "From {$from} until they are back on {$back}, you decide for them: " . implode(', ', array_column($covers, 0))
                    . '. What you decide is recorded under your name, on their behalf.',
            ],
            [
                "أنت تنوب عن {$nameAr}",
                "من {$fromAr} إلى يوم العودة في {$backAr}، القرار لك في: " . implode('، ', array_column($covers, 1))
                    . '. وتُسجَّل قراراتك باسمك نيابةً عن ' . $nameAr . '.',
            ],
            '/admin/inbox',
            (int) $period['id'],
        );

        return true;
    }

    /**
     * Tells whoever stood in that they don't any more: the person is back early, or
     * chose somebody else. Somebody who has left the workspace hears nothing.
     *
     * @param Period $period
     */
    public function over(int $tenantId, array $period): bool
    {
        $standIn = (int) $period['delegate']['id'];
        if (!(new AwayService($this->db))->isActiveStaff($tenantId, $standIn)) {
            return false;
        }
        $away = (int) $period['profile']['id'];
        [$name, $nameAr] = $this->names($tenantId, [$away])[$away];
        $this->tell(
            $tenantId,
            $standIn,
            self::OVER,
            ["You don't stand in for {$name} any more", 'They are back, or they chose somebody else. You have nothing more to decide for them.'],
            ["لم تعد تنوب عن {$nameAr}", 'انتهى الغياب، أو اختير شخص آخر. لم يعد عليك أي قرار بالنيابة.'],
            '/admin/inbox',
            (int) $period['id'],
        );

        return true;
    }

    /**
     * One person who can't be told doesn't hold up the others.
     *
     * @param bool $started whether the period is in force, or its first day is still to come
     * @return int how many people were told
     */
    public function gone(int $tenantId, int $periodId, int $awayId, int $standInId, string $startsOn, string $backOn, bool $started): int
    {
        $names = $this->names($tenantId, [$awayId, $standInId]);
        [[$away, $awayAr], [$standIn, $standInAr]] = [$names[$awayId], $names[$standInId]];
        [$from, $fromAr] = $this->day($tenantId, $startsOn);
        [$back, $backAr] = $this->day($tenantId, $backOn);

        [$own, $ownAr, $others, $othersAr] = $started ? [
            [
                "{$standIn} can't stand in for you any more",
                "{$standIn} can't use this workspace now, so what comes to you waits until you are back on {$back}. Choose “I'm back”, then somebody else.",
            ],
            [
                "لم يعد بإمكان {$standInAr} أن ينوب عنك",
                "لا يستطيع {$standInAr} استخدام مساحة العمل الآن، فيبقى ما يصلك بانتظارك حتى عودتك في {$backAr}. اختر «لقد عدت»، ثم اختر شخصًا آخر.",
            ],
            [
                "Nobody stands in for {$away} now",
                "{$away} is away until {$back}, and {$standIn}, who decided for them, can't use this workspace now. What comes to {$away} waits. Ask them to choose somebody else.",
            ],
            [
                "لا أحد ينوب عن {$awayAr} الآن",
                "يستمر غياب {$awayAr} حتى {$backAr}، ولا يستطيع {$standInAr} الذي ينوب عنه استخدام مساحة العمل الآن. ما يصل إلى {$awayAr} يبقى بالانتظار. اطلب منه اختيار شخص آخر.",
            ],
        ] : [
            [
                "{$standIn} can't stand in for you from {$from}",
                "{$standIn} can't use this workspace now. While you are away, from {$from} until {$back}, nobody would decide for you. Choose “I'm back”, then somebody else.",
            ],
            [
                "لن يتمكن {$standInAr} من النيابة عنك من {$fromAr}",
                "لا يستطيع {$standInAr} استخدام مساحة العمل الآن. أثناء غيابك، من {$fromAr} حتى {$backAr}، لن يقرر أحد نيابةً عنك. اختر «لقد عدت»، ثم اختر شخصًا آخر.",
            ],
            [
                "Nobody will stand in for {$away} from {$from}",
                "{$away} will be away from {$from} until {$back}, and {$standIn}, who was to decide for them, can't use this workspace now. Ask {$away} to choose somebody else before then.",
            ],
            [
                "لن ينوب أحد عن {$awayAr} من {$fromAr}",
                "سيغيب {$awayAr} من {$fromAr} حتى {$backAr}، ولا يستطيع {$standInAr} الذي اختير لينوب عنه استخدام مساحة العمل الآن. اطلب من {$awayAr} اختيار شخص آخر قبل ذلك.",
            ],
        ];

        $told = 0;
        $administrators = array_diff($this->recipients->ownersAndHolding($tenantId, CorePermissions::DELEGATION_MANAGE), [$awayId, $standInId]);
        foreach ([$awayId, ...$administrators] as $profileId) {
            try {
                $mine = $profileId === $awayId;
                $this->tell($tenantId, $profileId, self::GONE, $mine ? $own : $others, $mine ? $ownAr : $othersAr, '/admin/delegations', $periodId);
                $told++;
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[away] telling somebody that a stand-in can not act any more failed', $e);
            }
        }

        return $told;
    }

    /**
     * @param array{0: string, 1: string} $words subject and body
     * @param array{0: string, 1: string} $arabic
     */
    private function tell(int $tenantId, int $profileId, string $type, array $words, array $arabic, string $url, int $periodId): void
    {
        $this->notifications->dispatch($tenantId, $profileId, $type, [
            'channels' => ['in_app', 'email'],
            'subject' => mb_substr($words[0], 0, 250),
            'body' => $words[1],
            'data' => [
                'subjectAr' => mb_substr($arabic[0], 0, 250),
                'bodyAr' => $arabic[1],
                'url' => $url,
                'period_id' => $periodId,
            ],
        ]);
    }

    /**
     * @param non-empty-list<int> $ids
     * @return array<int, array{0: string, 1: string}> each name, as English and as Arabic text say it
     */
    private function names(int $tenantId, array $ids): array
    {
        // Somebody removed from the workspace is still named: they were chosen by name.
        // Profiles are no workspace's own; the ids come from its away period.
        $stmt = $this->db->prepare('SELECT display_name FROM profiles WHERE id = :id');
        $names = [];
        foreach ($ids as $id) {
            $stmt->execute([':id' => $id]);
            $names[$id] = trim((string) $stmt->fetchColumn());
        }

        return array_map(
            static fn (string $name): array => $name !== '' ? [$name, $name] : ['A colleague', 'أحد زملائك'],
            PrivatePeople::names($this->db, $names, $tenantId),
        );
    }

    /** @return array{0: string, 1: string} the day in English and in Arabic, with the workspace's month names */
    private function day(int $tenantId, string $day): array
    {
        $date = new \DateTimeImmutable($day);
        $months = (new WorkspaceCountry(new SettingsService(
            new GlobalSettingsRepository($this->db),
            new TenantSettingsRepository($this->db),
        )))->arabicMonths($tenantId);

        return [$date->format('j F Y'), $months->date($date)];
    }
}
