<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\CalendarSettings;
use Whity\Core\Calendar\EmailBookingMessenger;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\WorkspaceOwners;

/**
 * The emails about a workspace that is being deleted (WHIT-1368, design section
 * 36, MW.6 and MW.11):
 *
 *  - its owners: when it starts, three days before the end, when an owner keeps
 *    it, and when everything is gone;
 *  - the other members: when it closes and when it is open again. They are told
 *    nobody's name: a learner or a customer may be among them;
 *  - customers with a booking to come: once, when the 14 days are over. Before
 *    that the email could not be taken back.
 *
 * By email only: there is no workspace to show a notice in. Whoever changed the
 * account can't silence these, so they skip the notification settings.
 */
final class DeletionNotifier
{
    private const WORDS = [
        'en' => [
            'scheduled.subject' => '{workspace} will be deleted on {when}',
            'scheduled.body' => '{who} asked to delete it. It is closed now: only owners can sign in, and nothing in it can change.|Until then any owner can keep it, with everything in it. Afterwards nobody can bring it back.',
            'reminder.subject' => '{workspace} will be deleted in 3 days',
            'reminder.body' => 'On {when} everything in it is deleted: contacts, documents, files, bookings and books. Nobody can bring it back after that.|Download a copy first if you need one. You may have to keep invoices and books by law.',
            'kept.subject' => '{workspace} is open again',
            'kept.body' => '{who} kept it, with everything in it. People sign in again as before.',
            'deleted.subject' => '{workspace} was deleted',
            'deleted.body' => 'Everything in it is gone, as you asked.|{backups}',
            'backups' => 'Backup copies may still hold this workspace until whoever runs this site deletes them.',
            'backups.days' => 'Backup copies are deleted within {days} days.',
            'closed.subject' => '{workspace} is closed',
            'closed.body' => 'You can\'t sign in to it any more, and it will be deleted. Your own account and your other workspaces stay as they are.|If you still need something from it, ask the people you work with there.',
            'open.subject' => '{workspace} is open again',
            'open.body' => 'It will not be deleted. Sign in again as before.',
            'customer.subject' => 'About your booking with {workspace}',
            'customer.body' => '{workspace} closed its online bookings, and your booking on {when} was removed with them.|If you still want to come, please contact {workspace} directly.',
            'cta' => 'Open the workspace\'s page',
            'somebody' => 'Whoever runs this installation',
        ],
        'ar' => [
            'scheduled.subject' => 'ستُحذف {workspace} في {when}',
            'scheduled.body' => 'طلب {who} حذفها. وهي مغلقة الآن: لا يدخلها إلا المالكون، ولا يتغير فيها شيء.|حتى ذلك الموعد يستطيع أي مالك الإبقاء عليها بكل ما فيها. وبعده لا يستطيع أحد استعادتها.',
            'reminder.subject' => 'ستُحذف {workspace} خلال 3 أيام',
            'reminder.body' => 'في {when} يُحذف كل ما فيها: جهات الاتصال والمستندات والملفات والحجوزات والدفاتر. ولا يستطيع أحد استعادتها بعد ذلك.|نزّل نسخة أولًا إن كنت تحتاج إليها. فقد يلزمك القانون بحفظ الفواتير والدفاتر.',
            'kept.subject' => 'عادت {workspace} مفتوحة',
            'kept.body' => 'أبقى عليها {who} بكل ما فيها. ويسجّل الجميع الدخول من جديد كما كانوا.',
            'deleted.subject' => 'حُذفت {workspace}',
            'deleted.body' => 'حُذف كل ما فيها كما طلبتم.|{backups}',
            'backups' => 'قد تبقى بيانات مساحة العمل في النسخ الاحتياطية إلى أن يحذفها من يدير هذا الموقع.',
            'backups.days' => 'عدد الأيام حتى حذف النسخ الاحتياطية، على الأكثر: {days}.',
            'closed.subject' => 'أُغلقت {workspace}',
            'closed.body' => 'لم يعد بإمكانك الدخول إليها، وستُحذف. أما حسابك ومساحات عملك الأخرى فتبقى كما هي.|إن كنت لا تزال تحتاج إلى شيء منها فاسأل من تعمل معهم فيها.',
            'open.subject' => 'عادت {workspace} مفتوحة',
            'open.body' => 'لن تُحذف. سجّل الدخول من جديد كما كنت.',
            'customer.subject' => 'بخصوص حجزك لدى {workspace}',
            'customer.body' => 'أغلقت {workspace} الحجز عبر الإنترنت، وأُزيل معه حجزك في {when}.|إن كنت لا تزال تريد الحضور فتواصل مع {workspace} مباشرة.',
            'cta' => 'افتح صفحة مساحة العمل',
            'somebody' => 'مشغّل المنصة',
        ],
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly BrandedEmailSender $mail,
        private readonly ProfileEmailRepository $emails,
        private readonly SettingsService $settings,
        private readonly FrontendUrls $urls,
    ) {
    }

    public function scheduled(int $tenantId, ?int $byProfileId): void
    {
        $this->toOwners($tenantId, 'scheduled', ['{who}' => $this->person($tenantId, $byProfileId)]);
        $this->toMembers($tenantId, 'closed');
    }

    public function reminder(int $tenantId): void
    {
        $this->toOwners($tenantId, 'reminder');
    }

    public function kept(int $tenantId, ?int $byProfileId): void
    {
        $this->toOwners($tenantId, 'kept', ['{who}' => $this->person($tenantId, $byProfileId)]);
        $this->toMembers($tenantId, 'open');
    }

    /**
     * Tell the next customer with a booking to come, one email each however
     * many they have.
     *
     * @param int $after the booking {@see self} was at
     * @return ?array{id: int, send: \Closure(): void} null when all were told
     */
    public function nextCustomer(int $tenantId, int $after): ?array
    {
        $live = "'" . implode("', '", BookingRepository::LIVE) . "'";
        $stmt = $this->db->prepare(
            "SELECT MIN(id) AS id, LOWER(customer_email) AS email, MIN(starts_at) AS starts_at
               FROM calendar_bookings
              WHERE tenant_id = :t AND starts_at > :now AND status IN ({$live}) AND customer_email <> ''
              GROUP BY LOWER(customer_email) HAVING MIN(id) > CAST(:after AS INTEGER) ORDER BY 1 LIMIT 1"
        );
        $stmt->execute([':t' => $tenantId, ':now' => gmdate('Y-m-d H:i:s'), ':after' => $after]);
        $next = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($next)) {
            return null;
        }

        return ['id' => (int) $next['id'], 'send' => function () use ($tenantId, $next): void {
            $language = $this->mail->language($tenantId);
            $this->send((string) $next['email'], 'customer', $language, [
                '{workspace}' => $this->name($tenantId),
                '{when}' => $this->when($tenantId, (string) $next['starts_at'], $language),
            ]);
        }];
    }

    public function language(int $tenantId): string
    {
        return $this->mail->language($tenantId);
    }

    /**
     * Everything is gone. The name is what it was, and so is the workspace's
     * language, for an owner who has none of their own.
     *
     * @param list<int> $owners
     */
    public function deleted(array $owners, string $name, string $language): void
    {
        foreach ($owners as $profileId) {
            $theirs = $this->languageOf($profileId) ?? $language;
            $this->send($this->emailOf($profileId), 'deleted', $theirs, ['{workspace}' => $name, '{backups}' => $this->backups($theirs)]);
        }
    }

    /** @param array<string, string> $more */
    private function toOwners(int $tenantId, string $what, array $more = []): void
    {
        $owners = array_column((new WorkspaceOwners($this->db))->list($tenantId), 'profile_id');
        foreach ($owners as $profileId) {
            $this->about($tenantId, (int) $profileId, $what, $more, true);
        }
    }

    private function toMembers(int $tenantId, string $what): void
    {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT m.profile_id FROM memberships m
              WHERE m.tenant_id = :t AND m.status = 'active' AND m.kind = 'member'
                AND NOT EXISTS (SELECT 1 FROM workspace_owners o WHERE o.tenant_id = m.tenant_id AND o.profile_id = m.profile_id)
              ORDER BY m.profile_id"
        );
        $stmt->execute([':t' => $tenantId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $profileId) {
            $this->about($tenantId, (int) $profileId, $what, [], false);
        }
    }

    /** @param array<string, string> $more */
    private function about(int $tenantId, int $profileId, string $what, array $more, bool $withPage): void
    {
        $language = $this->languageOf($profileId) ?? $this->mail->language($tenantId);
        if (($more['{who}'] ?? null) === '') {
            $more['{who}'] = self::WORDS[$language === 'ar' ? 'ar' : 'en']['somebody'];
        }
        $stmt = $this->db->prepare('SELECT deletion_purge_at FROM tenants WHERE id = :t');
        $stmt->execute([':t' => $tenantId]);
        $until = $stmt->fetchColumn();
        $this->send($this->emailOf($profileId), $what, $language, $more + [
            '{workspace}' => $this->name($tenantId),
            '{when}' => is_string($until) ? $this->when($tenantId, $until, $language) : '',
        ], $withPage ? $this->urls->base() . '/workspaces/' . $tenantId : null);
    }

    /**
     * As the installation, under the workspace's name: its own settings may be
     * gone by now.
     *
     * @param array<string, string> $words
     */
    private function send(string $email, string $what, string $language, array $words, ?string $page = null): void
    {
        if ($email === '') {
            return;
        }
        $w = self::WORDS[$language === 'ar' ? 'ar' : 'en'];
        $subject = strtr($w[$what . '.subject'], $words);
        $this->mail->send(0, $email, $subject, new EmailContent(
            heading: $subject,
            paragraphs: explode('|', strtr($w[$what . '.body'], $words)),
            ctaLabel: $page === null ? null : $w['cta'],
            ctaUrl: $page,
            language: $language === 'ar' ? 'ar' : 'en',
        ), new EmailOptions(whileClosing: true));
    }

    /** With a number only when the operator has set one. */
    private function backups(string $language): string
    {
        $w = self::WORDS[$language === 'ar' ? 'ar' : 'en'];
        $days = (int) ($this->settings->getGlobal()[SettingsRegistry::WORKSPACES_BACKUP_DAYS] ?? 0);

        return $days > 0 ? strtr($w['backups.days'], ['{days}' => (string) $days]) : $w['backups'];
    }

    private function emailOf(int $profileId): string
    {
        return trim((string) ($this->emails->findPrimaryForProfile($profileId)['email'] ?? ''));
    }

    private function name(int $tenantId): string
    {
        $stmt = $this->db->prepare('SELECT name FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $tenantId]);

        // One line, and never read as the mark between two paragraphs.
        return trim(str_replace(["\r", "\n", '|'], ' ', (string) $stmt->fetchColumn()));
    }

    /** Their own language, or null when they have not chosen one. */
    private function languageOf(int $profileId): ?string
    {
        $stmt = $this->db->prepare('SELECT language_code FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);
        $code = strtolower(trim((string) $stmt->fetchColumn()));

        return match (true) {
            str_starts_with($code, 'ar') => 'ar',
            str_starts_with($code, 'en') => 'en',
            default => null,
        };
    }

    /** An owner's name; empty for the operator, or for somebody without one. */
    private function person(int $tenantId, ?int $profileId): string
    {
        $stmt = $this->db->prepare('SELECT display_name FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);
        $name = trim(str_replace(["\r", "\n", '|'], ' ', (string) $stmt->fetchColumn()));

        return $name !== '' && $profileId !== null && (new WorkspaceOwners($this->db))->isOwner($tenantId, $profileId)
            ? $name
            : '';
    }

    private function when(int $tenantId, string $utc, string $language): string
    {
        $calendar = CalendarSettings::fromSettings($this->settings->effective($tenantId));

        return EmailBookingMessenger::when((new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($calendar->zone), $language === 'ar', $calendar->arabicMonths());
    }
}
