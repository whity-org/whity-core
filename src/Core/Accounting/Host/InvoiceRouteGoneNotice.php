<?php

declare(strict_types=1);

namespace Whity\Core\Accounting\Host;

use PDO;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Notification\NotificationDispatcher;

/**
 * Tells the person a plugin issues invoices for that they stay drafts, because
 * the approval route chosen in the settings no longer exists. A person issuing
 * one on the screen reads it there. Once, until they have read it. Never throws.
 */
final class InvoiceRouteGoneNotice
{
    public const TYPE = 'accounting.invoice.route_gone';

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $notifications,
    ) {
    }

    /** @param string|null $nobodyAt The step nobody can do (WHIT-1373), when the route is there. */
    public function tell(int $tenantId, int $profileId, ?string $nobodyAt = null): void
    {
        try {
            $waiting = $this->db->prepare(
                'SELECT 1 FROM notifications WHERE tenant_id = :tenant_id AND recipient_profile_id = :profile_id AND type = :type AND read_at IS NULL LIMIT 1'
            );
            $waiting->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':type' => self::TYPE]);
            if ($waiting->fetchColumn() !== false) {
                return;
            }
            $this->notifications->dispatch($tenantId, $profileId, self::TYPE, [
                'channels' => ['in_app', 'email'],
                'subject' => 'Invoices are waiting as drafts',
                'body' => match (true) {
                    $nobodyAt === null => 'The approval route chosen for invoices no longer exists, so they can’t be issued. Choose another one in the settings, or none.',
                    $nobodyAt === '' => 'Nobody can approve them now. Ask an administrator to give somebody the role their approval route asks for.',
                    default => "Nobody can do “{$nobodyAt}” now. Ask an administrator to give somebody this role.",
                },
                'data' => [
                    'subjectAr' => 'الفواتير بانتظارك كمسودات',
                    'bodyAr' => match (true) {
                        $nobodyAt === null => 'مسار الموافقة المختار للفواتير لم يعد موجودًا، لذلك لا يمكن إصدارها. اختر مسارًا آخر في الإعدادات، أو لا تختر أي مسار.',
                        $nobodyAt === '' => 'لا أحد يستطيع الموافقة عليها الآن. اطلب من أحد المسؤولين أن يمنح شخصًا الدور الذي يطلبه مسار الموافقة.',
                        default => "لا أحد يستطيع تنفيذ «{$nobodyAt}» الآن. اطلب من أحد المسؤولين أن يمنح شخصًا هذا الدور.",
                    },
                ],
            ]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[accounting] telling somebody the invoice route is gone failed', $e);
        }
    }
}
