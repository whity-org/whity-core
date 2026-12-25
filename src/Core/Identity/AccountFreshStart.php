<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Auth\SessionService;
use Whity\Core\Notification\NotificationRepository;

/**
 * The first moment an account is certainly its owner's (WHIT-1910).
 *
 * Until a person shows they hold the address, whoever typed it or its password
 * may have been signed in as them. What such a person can leave behind ends
 * here, whichever way the address was shown: the password, sessions, devices,
 * connected apps, linked sign-ins, the second step, keys, feeds, unfinished
 * recoveries and other addresses. The person's work, memberships and settings
 * stay. They get a notice in each workspace that says it in one sentence.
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
     * @param int      $keepEmailId the profile_emails row that was shown
     * @param int|null $keepLink    the external_identities row the person has just used
     */
    public function begin(int $profileId, int $keepEmailId, ?int $keepLink = null): void
    {
        if ((new AuthMethod($this->db))->of($profileId) === AuthMethod::SERVICE) {
            return;
        }

        // Every statement is keyed by the one person's own profile, whatever workspace the row is in.
        (new SessionService($this->db))->revokeAllForProfile($profileId);
        $this->db->prepare('DELETE FROM external_identities WHERE profile_id = ? AND id <> ?')->execute([$profileId, $keepLink ?? 0]);
        (new AuthMethod($this->db))->forgetOwnCredentials($profileId);
        // @tenant-guard-ignore: the person's OWN devices, keys, connected apps and calendar address, in every workspace
        foreach ([
            'DELETE FROM backup_codes WHERE profile_id = ?',
            'DELETE FROM native_sign_in_codes WHERE profile_id = ?',
            'DELETE FROM push_devices WHERE profile_id = ?',
            'DELETE FROM push_subscriptions WHERE profile_id = ?',
            "DELETE FROM password_resets WHERE profile_id = ? AND (consumed_at IS NULL OR status = 'awaiting_approval')",
            "DELETE FROM two_factor_recovery_requests WHERE profile_id = ? AND status IN ('pending_confirmation', 'pending')",
            'UPDATE api_keys SET revoked_at = CURRENT_TIMESTAMP WHERE profile_id = ? AND revoked_at IS NULL',
            'UPDATE feed_keys SET revoked_at = CURRENT_TIMESTAMP WHERE profile_id = ? AND revoked_at IS NULL',
            'UPDATE mcp_connected_apps SET revoked_at = CURRENT_TIMESTAMP WHERE profile_id = ? AND revoked_at IS NULL',
            'UPDATE calendar_staff SET feed_token_hash = NULL WHERE profile_id = ? AND feed_token_hash IS NOT NULL',
        ] as $sql) {
            $this->db->prepare($sql)->execute([$profileId]);
        }
        $this->keepOnlyTheirAddresses($profileId, $keepEmailId);
        $this->tell($profileId);
    }

    /**
     * An address added since the account was typed may be the typist's, and it
     * can sign in. One that was there before stays, and is confirmed again.
     */
    private function keepOnlyTheirAddresses(int $profileId, int $keep): void
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $this->db->prepare('DELETE FROM profile_emails WHERE profile_id = ? AND id <> ? AND vouched_by_tenant_id IS NULL')->execute([$profileId, $keep]);
        $this->db->prepare('UPDATE profile_emails SET verified = FALSE, is_primary = FALSE, vouched_by_tenant_id = NULL WHERE profile_id = ? AND id <> ?')->execute([$profileId, $keep]);
        $this->db->prepare('UPDATE profile_emails SET is_primary = TRUE WHERE id = ?')->execute([$keep]);
        // @tenant-guard-ignore: the person's OWN memberships across every workspace; only a removed address goes.
        $this->db->prepare(
            'UPDATE memberships SET contact_email = NULL
              WHERE profile_id = ? AND contact_email IS NOT NULL
                AND LOWER(contact_email) NOT IN (SELECT LOWER(email) FROM profile_emails WHERE profile_id = ? AND verified = TRUE)'
        )->execute([$profileId, $profileId]);
    }

    private function tell(int $profileId): void
    {
        $stmt = $this->db->prepare('SELECT language_code FROM profiles WHERE id = ?');
        $stmt->execute([$profileId]);
        $arabic = str_starts_with((string) $stmt->fetchColumn(), 'ar');
        // @tenant-guard-ignore: the person's OWN memberships across every workspace
        $stmt = $this->db->prepare("SELECT DISTINCT tenant_id FROM memberships WHERE profile_id = ? AND status = 'active'");
        $stmt->execute([$profileId]);
        $notices = new NotificationRepository($this->db);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $tenantId) {
            $notices->create((int) $tenantId, $profileId, self::NOTICE, [
                'subject' => $arabic ? 'اختر كلمة مرور جديدة' : 'Choose a new password',
                'body' => $arabic
                    ? 'أكّدت أن هذا البريد لك، فأوقفنا كلمة المرور القديمة وكل طرق الدخول السابقة. اختر كلمة مرور جديدة إن أردت.'
                    : 'You confirmed this email address is yours, so the old password and every earlier way of signing in have stopped working. Choose a new password if you want one.',
            ]);
        }
    }
}
