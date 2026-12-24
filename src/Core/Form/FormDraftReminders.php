<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Calendar\EmailBookingMessenger;
use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\QuietHours;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Reminders to people who started a form and did not send it (WHIT-1762).
 *
 * Only for a form whose owner turned them on (`forms.draft_reminders_since`). One goes
 * when their answers were last saved two days ago, a second when that is seven days
 * ago, and never a third, even if they start over. Somebody who already had an
 * unfinished form when it was turned on gets one, and only if the owner included them.
 *
 * Nobody is reminded who sent this form before, deleted their draft, left the
 * workspace, may not fill the form in any more, or stopped the reminders; nor about a
 * form that is closed. The email and the notice in the app each follow the workspace's
 * and the person's own switches, and both wait for the day: 9:00 to 18:00 where the
 * workspace is, outside the person's quiet hours.
 */
final class FormDraftReminders
{
    public const TYPE = 'form.unfinished';

    private const DAY = 86400;
    private const FIRST_AFTER = 2 * self::DAY;
    private const SECOND_AFTER = 7 * self::DAY;
    /** The second never follows close on a first that went out late. */
    private const BETWEEN = 4 * self::DAY;
    private const FROM_HOUR = 9;
    private const TO_HOUR = 18;
    /** One run's most; the next hour carries on. */
    private const MAX_PER_RUN = 300;

    public function __construct(
        private readonly PDO $db,
        private readonly FormRepository $forms,
        private readonly FormFieldRepository $fields,
        private readonly RoleChecker $roles,
        private readonly ProfileEmailRepository $emails,
        private readonly BrandedEmailSender $sender,
        private readonly SettingsService $settings,
        private readonly NotificationDispatcher $notices,
        /** The app's base URL ("https://app.example.com"). */
        private readonly string $appUrl,
        /** @var (\Closure(): \DateTimeImmutable)|null */
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** Send what is due now. Returns how many people were reminded. */
    public function run(): int
    {
        $now = $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now');
        $quiet = new QuietHours($this->db);
        $sent = 0;
        $day = [];
        foreach ($this->due() as $row) {
            if ($sent >= self::MAX_PER_RUN) {
                break;
            }
            $tenantId = (int) $row['tenant_id'];
            $profileId = (int) $row['profile_id'];
            $day[$tenantId] ??= $this->isDaytime($tenantId, $now);
            if (!$day[$tenantId] || $quiet->isQuiet($tenantId, $profileId, $now->getTimestamp())) {
                continue;
            }
            try {
                $sent += $this->remind($tenantId, (int) $row['form_id'], $profileId, (int) $row['sent_count'], DbBool::of($row['once'])) ? 1 : 0;
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[forms] unfinished-form reminder failed', $e);
            }
        }

        return $sent;
    }

    /**
     * Turn a form's reminders on or off. Off and on again starts afresh: people whose
     * draft is older than that are left alone unless `$includeExisting`.
     */
    public static function turn(PDO $db, int $tenantId, int $formId, bool $on, bool $includeExisting, UnfinishedForms $unfinished): void
    {
        $db->prepare(
            'UPDATE forms SET draft_reminders_since = ' . ($on ? 'COALESCE(draft_reminders_since, NOW())' : 'NULL') . '
              WHERE tenant_id = :tenant_id AND id = :id'
        )->execute([':tenant_id' => $tenantId, ':id' => $formId]);
        if (!$on) {
            $db->prepare(
                'DELETE FROM form_draft_reminders
                  WHERE tenant_id = :tenant_id AND form_id = :form_id AND sent_count = 0 AND stopped_at IS NULL'
            )->execute([':tenant_id' => $tenantId, ':form_id' => $formId]);

            return;
        }
        if (!$includeExisting) {
            return;
        }
        $insert = $db->prepare(
            'INSERT INTO form_draft_reminders (tenant_id, form_id, profile_id, once, stop_token)
             VALUES (:tenant_id, :form_id, :profile_id, TRUE, :token)
             ON CONFLICT (form_id, profile_id) DO NOTHING'
        );
        foreach ($unfinished->started($tenantId, $formId) as $person) {
            if ($person['can_remind']) {
                $insert->execute([':tenant_id' => $tenantId, ':form_id' => $formId, ':profile_id' => $person['profile_id'], ':token' => bin2hex(random_bytes(32))]);
            }
        }
    }

    /**
     * The email's "Stop reminders" link. Returns the language to say so in ('' when the
     * person chose none), or null for a link that is not one. Twice is the same as once.
     */
    public static function stop(PDO $db, string $token): ?string
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return null;
        }
        // @tenant-guard-ignore: the token from the person's own email is the key, and it is unique across workspaces
        $stmt = $db->prepare('UPDATE form_draft_reminders SET stopped_at = COALESCE(stopped_at, NOW()) WHERE stop_token = :token');
        $stmt->execute([':token' => $token]);
        if ($stmt->rowCount() === 0) {
            return null;
        }
        $stmt = $db->prepare(
            // @tenant-guard-ignore: the same token, for the language its owner reads
            'SELECT p.language_code FROM form_draft_reminders r JOIN profiles p ON p.id = r.profile_id WHERE r.stop_token = :token'
        );
        $stmt->execute([':token' => $token]);

        $code = strtolower(substr((string) $stmt->fetchColumn(), 0, 2));

        return in_array($code, ['ar', 'en'], true) ? $code : '';
    }

    /**
     * Everyone the dates say is due, in every workspace. Dates come from the database's
     * clock, which wrote them.
     *
     * @return list<array<string, mixed>>
     */
    private function due(): array
    {
        $now = $this->databaseNow();
        $before = static fn (int $seconds): string => $now->modify('-' . $seconds . ' seconds')->format('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            // A scheduled run spans every workspace; each person is then handled in their own
            "SELECT d.tenant_id, d.form_id, d.profile_id, COALESCE(r.sent_count, 0) AS sent_count, COALESCE(r.once, FALSE) AS once
               FROM forms f
               JOIN form_drafts d ON d.form_id = f.id AND d.tenant_id = f.tenant_id
               LEFT JOIN form_draft_reminders r ON r.form_id = d.form_id AND r.profile_id = d.profile_id AND r.tenant_id = d.tenant_id
              WHERE f.draft_reminders_since IS NOT NULL AND f.status = :status
                AND r.stopped_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM form_submissions s
                                 WHERE s.tenant_id = d.tenant_id AND s.form_id = d.form_id AND s.submitted_by_profile_id = d.profile_id)
                AND (
                      (COALESCE(r.sent_count, 0) = 0 AND d.updated_at <= :first
                        AND (d.updated_at >= f.draft_reminders_since OR r.once = TRUE))
                   OR (r.sent_count = 1 AND r.once = FALSE AND d.updated_at <= :second AND r.last_sent_at <= :between
                        AND d.updated_at >= f.draft_reminders_since)
                )
              ORDER BY d.updated_at, d.id"
        );
        $stmt->execute([
            ':status' => FormStatus::PUBLISHED,
            ':first' => $before(self::FIRST_AFTER),
            ':second' => $before(self::SECOND_AFTER),
            ':between' => $before(self::BETWEEN),
        ]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    private function remind(int $tenantId, int $formId, int $profileId, int $already, bool $once): bool
    {
        $access = new FormFillAccess($this->db, $this->forms, $this->roles);
        $form = $access->isActiveMember($tenantId, $profileId) ? $access->form($tenantId, $profileId, $formId) : null;
        if ($form === null || (($form['public_enabled'] ?? false) === true && !PublicFormLink::acceptsPublicSubmissions($form))) {
            return false; // Closed, or not theirs to fill in any more.
        }
        $draft = (new FormDraftRepository($this->db))->find($tenantId, $profileId, $formId);
        if ($draft === null || !is_array($draft['data'])) {
            return false;
        }
        $token = $this->claim($tenantId, $formId, $profileId, $already);
        if ($token === null) {
            return false;
        }

        ['name' => $name, 'language' => $language] = $this->person($tenantId, $profileId);
        $ar = $language === 'ar';
        $fields = $this->fields->listForForm($tenantId, $formId);
        $sections = FormRenderer::sectionsOf($fields, FormRenderer::sectionMeta($form));
        $at = UnfinishedForms::stoppedAt($sections, $fields, $draft['data'], $draft['step']);
        $title = $at['section'] === null ? null : $sections[$at['section']]['title'];
        $text = new FormReminderText(
            $ar,
            self::in($form['title'] ?? $form['name'], $language) ?: ($ar ? 'نموذج' : 'a form'),
            $this->sender->branding($tenantId)->siteName,
            $name,
            $at,
            self::in($title, $language),
            $this->savedAt($tenantId, $draft['updated_at'], $ar),
            $already === 0 && !$once,
        );

        $path = '/forms/' . $formId;
        $this->notices->dispatch($tenantId, $profileId, self::TYPE, [
            'channels' => ['in_app'],
            'subject' => $text->subject(),
            'body' => $text->notice(),
            'data' => ['url' => $path, 'form_id' => $formId],
            'locale' => $language,
        ]);

        $email = trim((string) ($this->emails->findPrimaryForProfile($profileId)['email'] ?? ''));
        if ($email !== '' && $this->sender->gate()->allows($tenantId, $profileId, self::TYPE)) {
            ['address' => $address, 'replyTo' => $replyTo] = $this->sender->workspaceContact($tenantId, $language);
            // The form's own link name lets somebody who is signed out sign in with a
            // code there and come back to the same step.
            $slug = ($form['public_requires_sign_in'] ?? false) === true ? (string) ($form['public_alias'] ?? $form['public_slug'] ?? '') : '';
            $base = rtrim($this->appUrl, '/');
            $this->sender->send(
                $tenantId,
                $email,
                $text->subject(),
                $text->email($base . $path . ($slug !== '' ? '?form=' . rawurlencode($slug) : ''), $base . '/stop-reminders/' . $token . '?lang=' . ($ar ? 'ar' : 'en'), $address),
                new EmailOptions(replyTo: $replyTo),
            );
        }

        return true;
    }

    /**
     * Count this reminder before it is sent, so two runs at once, or a run that stops
     * half way, never send it twice. Returns the stop link's token, or null when it is
     * not theirs to send any more.
     */
    private function claim(int $tenantId, int $formId, int $profileId, int $already): ?string
    {
        $stmt = $this->db->prepare(
            'INSERT INTO form_draft_reminders (tenant_id, form_id, profile_id, sent_count, last_sent_at, stop_token)
             VALUES (:tenant_id, :form_id, :profile_id, 1, NOW(), :token)
             ON CONFLICT (form_id, profile_id)
             DO UPDATE SET sent_count = form_draft_reminders.sent_count + 1, last_sent_at = NOW()
              WHERE form_draft_reminders.sent_count = :already AND form_draft_reminders.stopped_at IS NULL'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId, ':form_id' => $formId, ':profile_id' => $profileId,
            ':token' => bin2hex(random_bytes(32)), ':already' => $already,
        ]);
        if ($stmt->rowCount() !== 1) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT stop_token FROM form_draft_reminders WHERE tenant_id = :tenant_id AND form_id = :form_id AND profile_id = :profile_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId, ':profile_id' => $profileId]);

        return (string) $stmt->fetchColumn();
    }

    /** @return array{name: string, language: 'ar'|'en'} their own language, else the workspace's */
    private function person(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT p.display_name, p.language_code FROM profiles p
               JOIN memberships m ON m.profile_id = p.id
              WHERE m.tenant_id = :tenant_id AND p.id = :id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $code = strtolower(trim((string) (is_array($row) ? $row['language_code'] : '')));
        $language = match (true) {
            str_starts_with($code, 'ar') => 'ar',
            str_starts_with($code, 'en') => 'en',
            default => $this->sender->language($tenantId) === 'ar' ? 'ar' : 'en',
        };

        return ['name' => trim((string) (is_array($row) ? $row['display_name'] : '')), 'language' => $language];
    }

    private function savedAt(int $tenantId, string $at, bool $arabic): ?string
    {
        try {
            $local = (new \DateTimeImmutable(substr($at, 0, 19), new \DateTimeZone('UTC')))->setTimezone($this->zone($tenantId));
        } catch (\Throwable) {
            return null;
        }

        return EmailBookingMessenger::when($local, $arabic, (new WorkspaceCountry($this->settings))->arabicMonths($tenantId));
    }

    private function isDaytime(int $tenantId, \DateTimeImmutable $now): bool
    {
        $hour = (int) $now->setTimezone($this->zone($tenantId))->format('G');

        return $hour >= self::FROM_HOUR && $hour < self::TO_HOUR;
    }

    private function zone(int $tenantId): \DateTimeZone
    {
        try {
            return new \DateTimeZone((string) ($this->settings->effective($tenantId)[SettingsRegistry::TIMEZONE] ?? 'UTC'));
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

    private function databaseNow(): \DateTimeImmutable
    {
        $stmt = $this->db->query('SELECT NOW()');

        return new \DateTimeImmutable($stmt === false ? 'now' : (string) $stmt->fetchColumn());
    }

    /** @param array<string, string>|\stdClass|null $text */
    private static function in(mixed $text, string $language): string
    {
        $text = is_array($text) ? $text : [];

        return trim(($text[$language] ?? '') !== '' ? $text[$language] : LocalizedText::resolve($text));
    }
}
