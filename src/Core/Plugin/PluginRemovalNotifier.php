<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use PDO;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\i18n\WorkspaceTimeZone;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * Tells the owners and admins of the workspaces that had a plugin on what
 * happens to it (WHIT-2108): it was removed, it is back, its data is gone. In
 * the Inbox only. A notice that can't be sent never stops the removal.
 *
 * Who hears the end of it is who heard the beginning: the notices themselves
 * are the record, so nothing else has to remember which workspaces those were.
 *
 * The first notice offers no download, because there is none: the plugin's own
 * pages are gone, and the copy of a workspace names an uninstalled plugin's
 * data as missing.
 */
final class PluginRemovalNotifier
{
    public const REMOVED = 'plugin.removed';
    public const BACK = 'plugin.restored';
    public const GONE = 'plugin.data_deleted';

    private const WORDS = [
        'en' => [
            'notices' => [
                'removed' => ['{plugin} was removed from {workspace}', 'Whoever runs this site removed it on {date}. Its screens are gone, and what you saved in it is kept until {end}. After that it is deleted for good. If you still need it, ask them before that day.'],
                'back' => ['{plugin} is back in {workspace}, with everything you saved in it.', ''],
                'back_some' => ['{plugin} is back in {workspace}.', ''],
                'gone' => ['What {plugin} kept in {workspace} was deleted', 'It was removed on {date}, and its time to come back is over. Its data can\'t be brought back. Backup copies may still hold it until whoever runs this site deletes them.'],
                'gone_most' => ['Most of what {plugin} kept in {workspace} was deleted', null],
                'at_once' => ['{plugin} was removed from {workspace}, with its data', 'Whoever runs this site removed it on {date}. What you saved in it is deleted and can\'t be brought back. Backup copies may still hold it until they delete them.'],
                'gone_own' => ['What {plugin} kept in {workspace} was deleted, except files in your own storage', null],
            ],
            'left' => 'A few files stayed, because another plugin with the same name may use them.',
            'own' => 'Files in your own storage are still there; delete them yourselves if you want.',
        ],
        'ar' => [
            'notices' => [
                'removed' => ['أُزيلت إضافة {plugin} من {workspace}', 'أزالها مشغّل المنصة في {date}. اختفت شاشاتها، ويبقى ما حفظته فيها حتى {end}. بعد ذلك يُحذف نهائيًا. إن كنت لا تزال تحتاج إليها فتواصل معه قبل ذلك اليوم.'],
                'back' => ['عادت إضافة {plugin} إلى {workspace} بكل ما حفظته فيها.', ''],
                'back_some' => ['عادت إضافة {plugin} إلى {workspace}.', ''],
                'gone' => ['حُذف ما حفظته إضافة {plugin} في {workspace}', 'أُزيلت في {date} وانتهت مدة استعادتها، ولا يمكن استعادة بياناتها. قد تبقى في النسخ الاحتياطية إلى أن يحذفها مشغّل المنصة.'],
                'gone_most' => ['حُذف معظم ما حفظته إضافة {plugin} في {workspace}', null],
                'at_once' => ['أُزيلت إضافة {plugin} من {workspace} مع بياناتها', 'أزالها مشغّل المنصة في {date}. حُذف ما حفظته فيها ولا يمكن استعادته. قد يبقى في النسخ الاحتياطية إلى أن يحذفها.'],
                'gone_own' => ['حُذف ما حفظته إضافة {plugin} في {workspace}، ما عدا الملفات في مساحة التخزين الخاصة بك', null],
            ],
            'left' => 'بقيت ملفات قليلة، لأن إضافة أخرى بالاسم نفسه قد تستخدمها.',
            'own' => 'الملفات في مساحة التخزين الخاصة بك ما زالت فيها، ويمكنك حذفها بنفسك إن أردت.',
        ],
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $dispatcher,
        private readonly SettingsService $settings,
    ) {
    }

    public static function forInstallation(PDO $pdo): self
    {
        return new self(
            $pdo,
            new NotificationDispatcher(new NotificationRepository($pdo), CoreTransports::make(), new QueueService(new JobRepository($pdo))),
            new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo)),
        );
    }

    /**
     * It is off and kept. Call it once the removal is on record.
     *
     * @param array{en: string, ar: string}|null $title the name people see for it
     */
    public function removed(string $plugin, ?array $title): void
    {
        $this->quietly(function () use ($plugin, $title): void {
            $removal = (new PluginRecords($this->db))->removal($plugin);
            if ($removal !== null) {
                $this->tell($this->using($plugin), self::REMOVED, 'removed', $plugin, $title, (string) $removal['removed_at'], (string) $removal['purge_after']);
            }
        });
    }

    /**
     * It was installed again and works.
     *
     * @param array<string, mixed> $removal the record of the removal that is over
     * @param array{en: string, ar: string}|null $title
     */
    public function back(array $removal, ?array $title): void
    {
        $this->quietly(function () use ($removal, $title): void {
            $plugin = (string) $removal['plugin_name'];
            // A clean-up that failed halfway may have deleted some of it.
            $this->tell($this->told($plugin, (string) $removal['removed_at']), self::BACK, $removal['purge_error'] === null ? 'back' : 'back_some', $plugin, $title, (string) $removal['removed_at']);
        });
    }

    /**
     * Who will be told that the data is gone. Ask before it goes.
     *
     * @param array<string, mixed> $removal
     * @return list<int>
     */
    public function audience(array $removal, bool $atOnce): array
    {
        $who = [];
        $this->quietly(function () use ($removal, $atOnce, &$who): void {
            $plugin = (string) $removal['plugin_name'];
            $since = (string) $removal['removed_at'];
            $who = $atOnce ? $this->using($plugin) : $this->told($plugin, $since);
            if ($who === [] && !$atOnce) {
                // Nobody heard of the removal: one asked for at once that failed the first time.
                $who = $this->using($plugin, $since);
            }
        });

        return $who;
    }

    /**
     * @param list<int> $workspaces from {@see audience()}
     * @param array<string, mixed> $removal
     * @param array{en: string, ar: string}|null $title
     * @param array<int, array{files: int, secrets: int}> $left what stayed, by workspace
     */
    public function gone(array $workspaces, array $removal, ?array $title, array $left, bool $atOnce): void
    {
        $this->quietly(function () use ($workspaces, $removal, $title, $left, $atOnce): void {
            $some = array_values(array_filter($workspaces, static fn (int $id): bool => ($left[$id]['files'] ?? 0) > 0));
            foreach ([[array_values(array_diff($workspaces, $some)), false], [$some, true]] as [$to, $stayed]) {
                $this->tell($to, self::GONE, $atOnce ? 'at_once' : ($stayed ? 'gone_most' : 'gone'), (string) $removal['plugin_name'], $title, (string) $removal['removed_at'], null, $stayed);
            }
        });
    }

    /**
     * @param list<int> $workspaces
     * @param array{en: string, ar: string}|null $title
     */
    private function tell(array $workspaces, string $type, string $words, string $plugin, ?array $title, string $removedAt, ?string $end = null, bool $stayed = false): void
    {
        foreach ($workspaces as $workspace) {
            $this->quietly(function () use ($workspace, $type, $words, $plugin, $title, $removedAt, $end, $stayed): void {
                $settings = $this->settings->effective($workspace);
                $language = str_starts_with(strtolower(trim((string) ($settings[SettingsRegistry::LOCALE] ?? 'en'))), 'ar') ? 'ar' : 'en';
                $say = self::WORDS[$language];
                // The clean-up leaves a workspace's own bucket alone, so the notice must not say that all of it is gone.
                $own = $type === self::GONE && $this->hasItsOwnStorage($workspace);
                [$subject, $body] = $say['notices'][$own && $words === 'gone' ? 'gone_own' : $words];
                $body ??= $say['notices']['gone'][1];
                if ($stayed) {
                    $body .= ' ' . $say['left'];
                }
                if ($own) {
                    $body .= ' ' . $say['own'];
                }
                $fill = [
                    '{plugin}' => $title[$language] ?? $plugin,
                    '{workspace}' => mb_substr($this->nameOf($workspace), 0, 120),
                    '{date}' => $this->day($removedAt, $workspace, $language),
                    '{end}' => $end === null ? '' : $this->day($end, $workspace, $language),
                ];
                foreach ($this->admins($workspace) as $profile) {
                    $this->quietly(fn (): int => $this->dispatcher->dispatch($workspace, $profile, $type, [
                        'channels' => ['in_app'],
                        'push' => false,
                        'subject' => strtr($subject, $fill),
                        'body' => strtr($body, $fill),
                        'data' => ['plugin' => $plugin],
                    ]));
                }
            });
        }
    }

    /** "26 December 2026" where the workspace is, with its country's month names in Arabic. */
    private function day(string $utc, int $workspace, string $language): string
    {
        $day = (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone((new WorkspaceTimeZone($this->settings))->name($workspace)));

        return $language === 'ar'
            ? $day->format('j') . ' ' . (new WorkspaceCountry($this->settings))->arabicMonths($workspace)->name((int) $day->format('n')) . ' ' . $day->format('Y')
            : $day->format('j F Y');
    }

    /** @return list<int> the workspaces that have it on now; those there already at a moment, when one is given */
    private function using(string $plugin, ?string $since = null): array
    {
        $all = (new CodePluginActivation($this->db))->workspacesWith($plugin);
        if ($since === null) {
            return $all;
        }

        return array_values(array_filter($all, function (int $workspace) use ($since): bool {
            $stmt = $this->db->prepare('SELECT 1 FROM tenants WHERE id = :id AND created_at <= :since');
            $stmt->execute([':id' => $workspace, ':since' => $since]);

            return $stmt->fetchColumn() !== false;
        }));
    }

    /** @return list<int> the workspaces that were told of this removal */
    private function told(string $plugin, string $since): array
    {
        // @tenant-guard-ignore: the operator's clean-up spans workspaces; the installation's own notices about one plugin; only the workspaces' ids are used
        $stmt = $this->db->prepare('SELECT tenant_id, data FROM notifications WHERE type = :type AND created_at >= :since ORDER BY tenant_id');
        $stmt->execute([':type' => self::REMOVED, ':since' => $since]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((json_decode((string) $row['data'], true)['plugin'] ?? null) === $plugin) {
                $out[(int) $row['tenant_id']] = (int) $row['tenant_id'];
            }
        }

        return array_values($out);
    }

    /** @return list<int> The owners, and the active staff who hold the base `admin` role. */
    private function admins(int $workspace): array
    {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT m.profile_id
               FROM memberships m
               LEFT JOIN roles r ON r.id = m.role_id
               LEFT JOIN workspace_owners o ON o.tenant_id = m.tenant_id AND o.profile_id = m.profile_id
              WHERE m.tenant_id = :t AND m.status = 'active' AND m.kind = 'member'
                AND (o.profile_id IS NOT NULL OR (r.name = 'admin' AND r.tenant_id IS NULL))
              ORDER BY m.profile_id"
        );
        $stmt->execute([':t' => $workspace]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Set up at some time, also when its plan no longer lets it use it: its files may still be there. */
    private function hasItsOwnStorage(int $workspace): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM tenant_storage_config WHERE tenant_id = :tenant_id');
        $stmt->execute([':tenant_id' => $workspace]);

        return $stmt->fetchColumn() !== false;
    }

    private function nameOf(int $workspace): string
    {
        $stmt = $this->db->prepare('SELECT name FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $workspace]);

        return (string) $stmt->fetchColumn();
    }

    private function quietly(\Closure $do): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[plugin-removal-notifier]', $e);
        }
    }
}
