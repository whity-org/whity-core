<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Http\FrontendUrls;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Notification\NotificationDispatcher;

/**
 * Tells the person who applied what the platform decided, in the app and by
 * email (WHIT-1519, design section 45 §4.2). It is the one thing written in a
 * vendor's workspace because the owner acted, and it is only these sentences.
 * The email opens the app and does nothing itself (EM.1).
 */
final class VendorNotifier
{
    public const TYPE = 'platform.vendor.decided';
    /** Where a workspace sees its place on a platform. */
    public const PAGE = '/admin/settings/platform';

    /** A subject and a sentence each; {platform} and {workspace} are filled in. */
    private const WORDS = [
        'en' => [
            'approved' => ['{platform} approved {workspace}', '{workspace} can now sell on {platform}.'],
            'refused' => ['{platform} did not accept {workspace}', '{platform} did not accept {workspace}\'s application. You can apply again.'],
            'suspended' => ['{platform} suspended {workspace}', '{workspace} can\'t sell on {platform} for now. Everything else in your workspace works as before.'],
            'resumed' => ['{workspace} can sell on {platform} again', '{platform} ended the suspension of {workspace}.'],
            'removed' => ['{workspace} is no longer on {platform}', '{platform} ended {workspace}\'s membership. Everything else in your workspace works as before.'],
            'reason' => 'What they wrote: {reason}',
            'open' => 'Open Whity',
        ],
        'ar' => [
            'approved' => ['قبلت منصة {platform} مساحة العمل {workspace}', 'تستطيع {workspace} الآن البيع على منصة {platform}.'],
            'refused' => ['لم تقبل منصة {platform} مساحة العمل {workspace}', 'لم تقبل منصة {platform} طلب {workspace}. يمكنك التقديم مرة أخرى.'],
            'suspended' => ['أوقفت منصة {platform} مساحة العمل {workspace} مؤقتًا', 'لا تستطيع {workspace} البيع على منصة {platform} حاليًا. ويعمل كل شيء آخر في مساحة عملك كالمعتاد.'],
            'resumed' => ['تستطيع {workspace} البيع على منصة {platform} من جديد', 'أنهت منصة {platform} إيقاف {workspace}.'],
            'removed' => ['لم تعد {workspace} على منصة {platform}', 'أنهت منصة {platform} عضوية {workspace}. ويعمل كل شيء آخر في مساحة عملك كالمعتاد.'],
            'reason' => 'ما كتبته المنصة: {reason}',
            'open' => 'افتح Whity',
        ],
    ];

    public function __construct(
        private readonly InventoryDb $db,
        private readonly FrontendUrls $urls,
        private readonly ?NotificationDispatcher $dispatcher = null,
        private readonly ?BrandedEmailSender $mail = null,
        private readonly ?ProfileEmailRepository $emails = null,
    ) {
    }

    /**
     * Fail-soft: a message that can't be sent never undoes the decision.
     *
     * @param 'approved'|'refused'|'suspended'|'resumed'|'removed' $what
     */
    public function decided(OwnedPlatform $platform, int $vendorId, string $what, ?string $reason = null): void
    {
        try {
            $vendor = $this->db->one(
                'SELECT v.tenant_id, t.name AS workspace FROM platform_vendors v JOIN tenants t ON t.id = v.tenant_id WHERE v.platform_id = :platform_id AND v.id = :id',
                [':platform_id' => $platform->id, ':id' => $vendorId]
            );
            $owner = $this->db->one('SELECT name FROM platforms WHERE owner_tenant_id = :tenant_id', [':tenant_id' => $platform->ownerTenantId]);
            $person = $vendor === null ? null : $this->applicant((int) $vendor['tenant_id'], $vendorId);
            if ($vendor === null || $owner === null || $person === null) {
                return;
            }
            $this->tell((int) $vendor['tenant_id'], $person, $what, LocalizedText::decode($owner['name']), (string) $vendor['workspace'], $reason);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[platform] a vendor could not be told', $e);
        }
    }

    /** Who last applied or accepted for this workspace, while still in it. */
    private function applicant(int $tenantId, int $vendorId): ?int
    {
        $row = $this->db->one(
            "SELECT a.applicant_profile_id FROM platform_applications a
               JOIN memberships m ON m.profile_id = a.applicant_profile_id AND m.tenant_id = a.tenant_id AND m.status = 'active'
              WHERE a.tenant_id = :tenant_id AND a.platform_vendor_id = :vendor ORDER BY a.id DESC LIMIT 1",
            [':tenant_id' => $tenantId, ':vendor' => $vendorId]
        );

        return InventoryDb::int($row['applicant_profile_id'] ?? null);
    }

    /**
     * @param 'approved'|'refused'|'suspended'|'resumed'|'removed' $what
     * @param array<string, string> $platform its name
     */
    private function tell(int $tenantId, int $profileId, string $what, array $platform, string $workspace, ?string $reason): void
    {
        $language = $this->mail?->language($tenantId) === 'ar' ? 'ar' : 'en';
        $fill = ['{platform}' => $platform[$language] ?? $platform['en'] ?? $platform['ar'] ?? '', '{workspace}' => $workspace, '{reason}' => (string) $reason];
        $words = self::WORDS[$language];
        $subject = strtr($words[$what][0], $fill);
        $paragraphs = [strtr($words[$what][1], $fill)];
        $this->dispatcher?->dispatch($tenantId, $profileId, self::TYPE, [
            'channels' => ['in_app'], 'subject' => $subject, 'body' => implode("\n", $reason === null ? $paragraphs : [...$paragraphs, strtr($words['reason'], $fill)]), 'data' => ['url' => self::PAGE],
        ]);
        $email = trim((string) ($this->emails?->findPrimaryForProfile($profileId)['email'] ?? ''));
        if ($this->mail === null || $email === '') {
            return;
        }
        $this->mail->send($tenantId, $email, $subject, new EmailContent(
            heading: $subject,
            paragraphs: $reason === null ? $paragraphs : [...$paragraphs, trim(strtr($words['reason'], ['{reason}' => '']))],
            ctaLabel: $words['open'],
            ctaUrl: $this->urls->base() . self::PAGE,
            language: $language,
            // What the platform wrote stands apart from our words.
            quote: $reason,
        ));
    }
}
