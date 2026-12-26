<?php

declare(strict_types=1);

namespace Whity\Core\Delegation;

use PDO;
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
 *    ({@see Jobs\StandInGoneJob}).
 *
 * A period is what {@see AwayService::current()} answers.
 *
 * @phpstan-type Period array<string, mixed>
 */
final class StandInNotice
{
    public const NAMED = 'away.stand_in';
    public const GONE = 'away.stand_in_gone';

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
     * Tells whoever was chosen. Saving the same again tells nobody.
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
        $away = (int) $period['profile']['id'];
        $name = $this->names($tenantId, [$away])[$away];
        [$from, $fromAr] = $this->day($tenantId, (string) $period['startsOn']);
        [$back, $backAr] = $this->day($tenantId, (string) $period['backOn']);
        $covers = array_values(array_intersect_key(self::COVERS, array_flip($period['covers'])));

        $this->notifications->dispatch($tenantId, (int) $period['delegate']['id'], self::NAMED, [
            'channels' => ['in_app', 'email'],
            'subject' => mb_substr("You stand in for {$name}", 0, 250),
            'body' => "From {$from} until they are back on {$back}, you decide for them: " . implode(', ', array_column($covers, 0))
                . '. What you decide is recorded under your name, on their behalf.',
            'data' => [
                'subjectAr' => mb_substr("أنت تنوب عن {$name}", 0, 250),
                'bodyAr' => "من {$fromAr} إلى يوم العودة في {$backAr}، القرار لك في: " . implode('، ', array_column($covers, 1))
                    . '. وتُسجَّل قراراتك باسمك نيابةً عن ' . $name . '.',
                'url' => '/admin/inbox',
                'period_id' => (int) $period['id'],
            ],
        ]);

        return true;
    }

    /** @return int how many people were told */
    public function gone(int $tenantId, int $periodId, int $awayId, int $standInId, string $backOn): int
    {
        $names = $this->names($tenantId, [$awayId, $standInId]);
        [$away, $standIn] = [$names[$awayId], $names[$standInId]];
        [$back, $backAr] = $this->day($tenantId, $backOn);
        $data = ['url' => '/admin/delegations', 'period_id' => $periodId];

        $this->notifications->dispatch($tenantId, $awayId, self::GONE, [
            'channels' => ['in_app', 'email'],
            'subject' => mb_substr("{$standIn} can't stand in for you any more", 0, 250),
            'body' => "{$standIn} can't use this workspace now, so what comes to you waits until you are back on {$back}. Choose “I'm back”, then somebody else.",
            'data' => [
                'subjectAr' => mb_substr("لم يعد بإمكان {$standIn} أن ينوب عنك", 0, 250),
                'bodyAr' => "لا يستطيع {$standIn} استخدام مساحة العمل الآن، فيبقى ما يصلك بانتظارك حتى عودتك في {$backAr}. اختر «لقد عدت»، ثم اختر شخصًا آخر.",
            ] + $data,
        ]);

        $others = array_values(array_diff($this->administrators($tenantId), [$awayId, $standInId]));
        foreach ($others as $profileId) {
            $this->notifications->dispatch($tenantId, $profileId, self::GONE, [
                'channels' => ['in_app', 'email'],
                'subject' => mb_substr("Nobody stands in for {$away} now", 0, 250),
                'body' => "{$away} is away until {$back}, and {$standIn}, who decided for them, can't use this workspace now. What comes to {$away} waits. Ask them to choose somebody else.",
                'data' => [
                    'subjectAr' => mb_substr("لا أحد ينوب عن {$away} الآن", 0, 250),
                    'bodyAr' => "يستمر غياب {$away} حتى {$backAr}، ولا يستطيع {$standIn} الذي ينوب عنه استخدام مساحة العمل الآن. ما يصل إلى {$away} يبقى بالانتظار. اطلب منه اختيار شخص آخر.",
                ] + $data,
            ]);
        }

        return 1 + count($others);
    }

    /** @return list<int> the owners, and whoever looks after delegations */
    private function administrators(int $tenantId): array
    {
        $owners = $this->db->prepare(
            "SELECT o.profile_id FROM workspace_owners o
              WHERE o.tenant_id = :tenant_id
                AND EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = o.tenant_id AND m.profile_id = o.profile_id AND m.status = 'active')
              ORDER BY o.profile_id LIMIT 50"
        );
        $owners->execute([':tenant_id' => $tenantId]);

        return array_values(array_unique([
            ...$this->recipients->profilesHolding($tenantId, CorePermissions::DELEGATION_MANAGE),
            ...array_map(intval(...), $owners->fetchAll(PDO::FETCH_COLUMN)),
        ]));
    }

    /**
     * @param non-empty-list<int> $ids
     * @return array<int, string>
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

        return array_map(static fn (string $name): string => $name !== '' ? $name : 'A colleague', PrivatePeople::names($this->db, $names, $tenantId));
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
