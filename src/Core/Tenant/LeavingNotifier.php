<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

use PDO;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Notification\NotificationDispatcher;

/**
 * Tells a workspace's owners and admins that somebody on the staff left
 * (WHIT-1366), and what of theirs now needs somebody. In the app only.
 */
final class LeavingNotifier
{
    public const TYPE = 'workspace.member_left';

    private const WORDS = [
        'en' => [
            'subject' => '%s left %s',
            'plain' => 'They no longer have access. What they made stays here under their name.',
            'conversations' => 'Conversations with nobody assigned now: %d.',
            'bookings' => 'Upcoming bookings still under their name: %d. Give them to someone else in the calendar.',
        ],
        'ar' => [
            'subject' => 'غادر %s مساحة العمل %s',
            'plain' => 'لم يعد بإمكانه الدخول. ويبقى كل ما أنشأه هنا باسمه.',
            'conversations' => 'محادثات لم يعد لها مسؤول: %d.',
            'bookings' => 'حجوزات قادمة ما زالت باسمه: %d. أسندها إلى شخص آخر من التقويم.',
        ],
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $dispatcher,
        private readonly FrontendUrls $urls,
        private readonly ?BrandedEmailSender $mail = null,
    ) {
    }

    public function left(int $tenantId, int $profileId, int $conversations, int $bookings): void
    {
        $w = self::WORDS[$this->language($tenantId)];
        $lines = [$w['plain']];
        if ($conversations > 0) {
            $lines[] = sprintf($w['conversations'], $conversations);
        }
        if ($bookings > 0) {
            $lines[] = sprintf($w['bookings'], $bookings);
        }
        $path = $bookings > 0 ? '/calendar' : ($conversations > 0 ? '/messages' : '/admin/users');
        $subject = sprintf($w['subject'], $this->nameOf('SELECT display_name FROM profiles WHERE id = :id', $profileId), $this->nameOf('SELECT name FROM tenants WHERE id = :id', $tenantId));

        foreach (self::adminsOf($this->db, $tenantId, $profileId) as $adminId) {
            try {
                $this->dispatcher->dispatch($tenantId, $adminId, self::TYPE, [
                    'channels' => ['in_app'],
                    'subject'  => $subject,
                    'body'     => implode("\n", $lines),
                    'data'     => [
                        'profile_id'    => $profileId,
                        'conversations' => $conversations,
                        'bookings'      => $bookings,
                        'url'           => $this->urls->base() . $path,
                    ],
                ]);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[leaving-notifier] to profile ' . $adminId, $e);
            }
        }
    }

    /** @return list<int> The owners, and the active staff who hold the base `admin` role. */
    public static function adminsOf(PDO $db, int $tenantId, int $exceptProfileId): array
    {
        $stmt = $db->prepare(
            "SELECT DISTINCT m.profile_id
               FROM memberships m
               LEFT JOIN roles r ON r.id = m.role_id
               LEFT JOIN workspace_owners o ON o.tenant_id = m.tenant_id AND o.profile_id = m.profile_id
              WHERE m.tenant_id = :t AND m.status = 'active' AND m.kind = 'member' AND m.profile_id <> :p
                AND (o.profile_id IS NOT NULL OR (r.name = 'admin' AND r.tenant_id IS NULL))
              ORDER BY m.profile_id"
        );
        $stmt->execute([':t' => $tenantId, ':p' => $exceptProfileId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function nameOf(string $sql, int $id): string
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $name = $stmt->fetchColumn();

        return is_string($name) ? $name : '';
    }

    private function language(int $tenantId): string
    {
        try {
            return $this->mail?->language($tenantId) === 'ar' ? 'ar' : 'en';
        } catch (\Throwable) {
            return 'en';
        }
    }
}
