<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Auth\SessionService;
use Whity\Core\Mail\ReaderLanguage;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\Jobs\AccountFreshStartEmailJob;

/**
 * The first moment an account is certainly its owner's (WHIT-1910).
 *
 * Until a person shows they hold the address, whoever typed it or its password
 * may have been signed in as them. What such a person can leave behind ends
 * here, whichever way the address was shown: the password, sessions, devices,
 * connected apps, linked sign-ins, the second step, keys, feeds, unfinished
 * recoveries and other addresses. The person's work, memberships and settings
 * stay.
 *
 * When the person had shown the address before and an administrator then set a
 * password, only what was added since that moment ends, and the second step they
 * already had stays: nobody gets past it with a password alone.
 *
 * When the address they showed is one they added beside the typed one, the typed
 * one stays: whoever holds it may still show it, and the account starts afresh
 * once more, the added address included.
 *
 * They get a notice in each workspace and one email that say it.
 *
 * Runs in the caller's transaction ({@see ProfileProvisioner::addressShown()}).
 */
final class AccountFreshStart
{
    public const NOTICE = 'account.fresh_start';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param int         $keepEmailId    the profile_emails row that was shown
     * @param int|null    $keepLink       the external_identities row the person has just used
     * @param string|null $since          when an administrator changed the sign-in of an
     *                                    address that had been shown before; null: everything ends
     * @param bool        $keepSecondStep the second step is still the one from before that moment
     * @param bool        $besideTyped    the address was added by the person; the typed one stays as it is
     */
    public function begin(int $profileId, int $keepEmailId, ?int $keepLink = null, ?string $since = null, bool $keepSecondStep = false, bool $besideTyped = false): void
    {
        if ((new AuthMethod($this->db))->of($profileId) === AuthMethod::SERVICE) {
            return;
        }
        $keepSecondStep = $keepSecondStep && $since !== null;
        // Some rows are dated to the second: one made in that second counts as later.
        $from = $since === null ? '0001-01-01 00:00:00' : substr($since, 0, 19);
        // Keys and apps are dated in UTC by the code, the rest by the database's own clock.
        $fromUtc = $since === null ? $from : $this->inUtc($from);

        // Every statement is keyed by the one person's own profile, whatever workspace the row is in.
        // Sessions and AI apps' tokens from before the change have ended with it already (token_epoch).
        (new SessionService($this->db))->revokeAllForProfile($profileId);
        $this->db->prepare('DELETE FROM external_identities WHERE profile_id = ? AND id <> ? AND created_at >= ?')->execute([$profileId, $keepLink ?? 0, $from]);
        (new AuthMethod($this->db))->forgetOwnCredentials($profileId, $keepSecondStep, $since !== null);
        if (!$keepSecondStep) {
            // Backup_codes is keyed by the one person's own profile
            $this->db->prepare('DELETE FROM backup_codes WHERE profile_id = ?')->execute([$profileId]);
        }
        // The person's OWN sign-in codes, browsers and unfinished recoveries, in every workspace
        foreach ([
            'DELETE FROM native_sign_in_codes WHERE profile_id = ?',
            'DELETE FROM push_devices WHERE profile_id = ?',
            "DELETE FROM password_resets WHERE profile_id = ? AND (consumed_at IS NULL OR status = 'awaiting_approval')",
            "DELETE FROM two_factor_recovery_requests WHERE profile_id = ? AND status IN ('pending_confirmation', 'pending')",
        ] as $sql) {
            $this->db->prepare($sql)->execute([$profileId]);
        }
        // @tenant-guard-ignore: the person's OWN keys, connected apps and calendar address, in every workspace
        foreach ([
            'DELETE FROM push_subscriptions WHERE profile_id = ? AND updated_at >= ?' => $from,
            'UPDATE api_keys SET revoked_at = CURRENT_TIMESTAMP WHERE profile_id = ? AND created_at >= ? AND revoked_at IS NULL' => $fromUtc,
            'UPDATE feed_keys SET revoked_at = CURRENT_TIMESTAMP WHERE profile_id = ? AND created_at >= ? AND revoked_at IS NULL' => $fromUtc,
            'UPDATE mcp_connected_apps SET revoked_at = CURRENT_TIMESTAMP WHERE profile_id = ? AND first_used_at >= ? AND revoked_at IS NULL' => $fromUtc,
            'UPDATE calendar_staff SET feed_token_hash = NULL WHERE profile_id = ? AND updated_at >= ? AND feed_token_hash IS NOT NULL' => min($from, $fromUtc),
        ] as $sql => $moment) {
            $this->db->prepare($sql)->execute([$profileId, $moment]);
        }
        $this->keepOnlyTheirAddresses($profileId, $keepEmailId, $from, $since !== null, $besideTyped);
        $this->tell($profileId, $since !== null, $besideTyped ? $keepEmailId : null);
    }

    /** A moment from the database's clock, in UTC, whatever time zone the connection is in. */
    private function inUtc(string $moment): string
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return $moment;
        }
        $stmt = $this->db->prepare(
            "SELECT to_char((CAST(? AS TIMESTAMP) AT TIME ZONE current_setting('TimeZone')) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')"
        );
        $stmt->execute([$moment]);

        return (string) $stmt->fetchColumn();
    }

    /** A moment from the database's clock, in UTC, whatever time zone the connection is in. */
    private function inUtc(string $moment): string
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return $moment;
        }
        $stmt = $this->db->prepare(
            "SELECT to_char((CAST(? AS TIMESTAMP) AT TIME ZONE current_setting('TimeZone')) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')"
        );
        $stmt->execute([$moment]);

        return (string) $stmt->fetchColumn();
    }

    /**
     * An address added since the account was typed may be the typist's, and it
     * can sign in, so it goes. One the person had shown before that is theirs
     * still; any other that was there before stays, and is confirmed again.
     */
    private function keepOnlyTheirAddresses(int $profileId, int $keep, string $from, bool $shownBefore, bool $besideTyped): void
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $this->db->prepare('DELETE FROM profile_emails WHERE profile_id = ? AND id <> ? AND vouched_by_tenant_id IS NULL AND created_at >= ?')->execute([$profileId, $keep, $from]);
        if ($shownBefore) {
            // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
            $this->db->prepare(
                'UPDATE profile_emails SET shown_by = ?, vouched_by_tenant_id = NULL, vouched_at = NULL, vouched_second_step = NULL
                  WHERE profile_id = ? AND id <> ? AND verified = TRUE AND vouched_at IS NOT NULL'
            )->execute([ProfileProvisioner::SHOWN_BY_EARLIER, $profileId, $keep]);
        }
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $this->db->prepare(
            'UPDATE profile_emails SET verified = FALSE, is_primary = FALSE, vouched_by_tenant_id = NULL, vouched_at = NULL, vouched_second_step = NULL
              WHERE profile_id = ? AND id <> ? AND shown_by IS NULL' . ($besideTyped ? ' AND vouched_by_tenant_id IS NULL' : '')
        )->execute([$profileId, $keep]);
        // Their main address stays the main one; without one, it is the address they have just shown.
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $this->db->prepare(
            'UPDATE profile_emails SET is_primary = TRUE
              WHERE id = ? AND NOT EXISTS (SELECT 1 FROM profile_emails o WHERE o.profile_id = ? AND o.is_primary = TRUE)'
        )->execute([$keep, $profileId]);
        // @tenant-guard-ignore: the person's OWN memberships across every workspace; only a removed address goes.
        $this->db->prepare(
            'UPDATE memberships SET contact_email = NULL
              WHERE profile_id = ? AND contact_email IS NOT NULL
                AND LOWER(contact_email) NOT IN (SELECT LOWER(email) FROM profile_emails WHERE profile_id = ? AND verified = TRUE)'
        )->execute([$profileId, $profileId]);
    }

    private function tell(int $profileId, bool $sinceChange, ?int $addedEmailId): void
    {
        [$subject, $body] = self::words(ReaderLanguage::of($this->db, $profileId) === 'ar', $sinceChange, $addedEmailId !== null);
        // @tenant-guard-ignore: the person's OWN memberships across every workspace
        $stmt = $this->db->prepare("SELECT DISTINCT tenant_id FROM memberships WHERE profile_id = ? AND status = 'active' ORDER BY tenant_id");
        $stmt->execute([$profileId]);
        $workspaces = array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
        $notices = new NotificationRepository($this->db);
        foreach ($workspaces as $tenantId) {
            $notices->create($tenantId, $profileId, self::NOTICE, ['subject' => $subject, 'body' => $body]);
        }
        (new JobRepository($this->db))->enqueue($workspaces[0] ?? 0, AccountFreshStartEmailJob::NAME, [
            'profile_id' => $profileId,
            'workspace_id' => $workspaces[0] ?? 0,
            'since_change' => $sinceChange,
            'added_email_id' => $addedEmailId,
        ]);
    }

    /** @return array{string, string} the subject and the sentences, for the notice and the email */
    public static function words(bool $arabic, bool $sinceChange, bool $added = false): array
    {
        if ($added) {
            return $arabic
                ? ['بدأ الدخول إلى حسابك من جديد', 'أكّدت بريدًا أضفته إلى حسابك. كان شخص آخر قد كتب البريد الأول للحساب ولم يؤكّده أحد بعد، فأوقفنا كلمة المرور السابقة وكل طرق الدخول السابقة. يمكنك اختيار كلمة مرور جديدة عبر البريد الذي أكّدته.']
                : ['Your sign-in started afresh', 'You confirmed an email address that you added. Somebody else had typed the first address of your account and nobody has confirmed that one yet, so the old password and every earlier way of signing in have stopped working. You can choose a new password through the address you confirmed.'];
        }
        if ($sinceChange) {
            return $arabic
                ? ['بدأ الدخول إلى حسابك من جديد', 'أكّدت أن هذا البريد لك. كان أحد المسؤولين قد غيّر طريقة دخولك، فأوقفنا كلمة المرور السابقة وكل طريقة دخول أُضيفت إلى حسابك منذ ذلك الوقت. اختر كلمة مرور جديدة إن لم تكن قد اخترتها.']
                : ['Your sign-in started afresh', 'You confirmed this email address is yours. An administrator had changed how you sign in, so the earlier password and every way of signing in added to your account since then have stopped working. Choose a new password if you have not done so.'];
        }

        return $arabic
            ? ['بدأ الدخول إلى حسابك من جديد', 'أكّدت أن هذا البريد لك. كان شخص آخر قد كتبه عند إنشاء حسابك أو تغييره، فأوقفنا كلمة المرور القديمة وكل طرق الدخول السابقة. اختر كلمة مرور جديدة إن لم تكن قد اخترتها.']
            : ['Your sign-in started afresh', 'You confirmed this email address is yours. Somebody else had typed it when your account was made or changed, so the old password and every earlier way of signing in have stopped working. Choose a new password if you have not done so.'];
    }
}
