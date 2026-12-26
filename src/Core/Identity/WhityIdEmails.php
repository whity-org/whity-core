<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Core\Db\DbBool;

/**
 * The other proved addresses a person holds on their Whity ID (WHIT-1547, WID-60).
 *
 * Owner, 6 Dec 2026: one account can be a member of several workspaces that
 * accept only some email domains. Whity ID proves each address by a code sent
 * to it and sends the list in its `whity_emails` claim; this keeps the person's
 * core profile in step with it, on every sign-in through the operator's
 * (global-trust) provider.
 *
 * THE TAKEOVER RULES. Nothing here decides WHO is signing in: the linker
 * already did that, from `(iss, sub)` or the main verified `email`
 * ({@see FederatedIdentityLinker}). These addresses only ever attach to the
 * profile that was found, and:
 *
 *   1. An address another profile holds CONFIRMED is skipped. Never moved,
 *      never merged, never linked: that profile may be somebody else's, or the
 *      person's own older account, and joining two accounts is not a side effect
 *      of signing in.
 *   2. An address another profile holds UNCONFIRMED is a pending claim, and is
 *      released (#2245), exactly as the linker does for the main address. An
 *      unconfirmed SIGN-IN address of another account is skipped instead.
 *   3. An address this profile already holds unconfirmed is confirmed: Whity ID
 *      has just proved it.
 *   4. Only `source = whity_id` rows are removed when the claim stops listing
 *      them. An address the person confirmed in core is never touched, and the
 *      primary is never removed.
 *   5. Only a GLOBAL-trust provider gets here (the caller checks). A
 *      workspace's own provider never writes to a person's addresses.
 *
 * A removed address stops being the one any workspace knows the person by
 * (`memberships.contact_email` back to NULL, the main address) and the
 * workspace's audit log says so. The membership itself stays (owner, 6 Dec).
 */
final class WhityIdEmails
{
    public const SOURCE = 'whity_id';

    public const CLAIM = 'whity_emails';

    /** The most a claim is read for, matching Whity ID's own limit with room. */
    private const MAX = 20;

    public function __construct(
        private readonly PDO $db,
        private readonly ?TenantEmailDomainPolicyService $domainPolicy = null,
        private readonly ?\Whity\Core\Audit\AuditLoggerInterface $audit = null,
    ) {
    }

    /**
     * The addresses a claim lists, normalised, without the main one. Null when
     * the claim is absent (the scope was not granted): then nothing is changed.
     *
     * @param array<string, mixed> $claims
     * @return list<string>|null
     */
    public static function fromClaims(array $claims, ?string $mainEmail): ?array
    {
        if (!array_key_exists(self::CLAIM, $claims) || !is_array($claims[self::CLAIM])) {
            return null;
        }

        $main = $mainEmail !== null ? strtolower(trim($mainEmail)) : null;
        $out = [];
        foreach (array_slice($claims[self::CLAIM], 0, self::MAX) as $value) {
            if (!is_string($value)) {
                continue;
            }
            $email = strtolower(trim($value));
            if ($email === '' || strlen($email) > 255 || !\Whity\Http\Validation\Field::isEmail($email) || $email === $main) {
                continue;
            }
            $out[$email] = true;
        }

        return array_keys($out);
    }

    /**
     * Bring the profile's Whity ID addresses in step with the claim.
     *
     * `$mainEmail` is the claim's own main address. The claim never repeats it,
     * so without it an address the person has just made their main one in
     * Whity ID would look removed, and be taken off their profile (WHIT-1549).
     *
     * @param list<string> $emails
     * @param int|null $link the linked sign-in the person has just used
     * @return array{added: list<string>, removed: list<string>, skipped: list<string>}
     */
    public function sync(int $profileId, array $emails, ?string $mainEmail = null, ?int $link = null): array
    {
        // Whity ID has just proved them. First, before any is added: an account
        // somebody else typed starts afresh, and keeps only what is the person's.
        $accounts = new ProfileProvisioner($this->db);
        $main = $mainEmail === null ? '' : strtolower(trim($mainEmail));
        $hadMain = $main !== '' && $accounts->verifiedOwner($main) === $profileId;
        foreach ($emails as $email) {
            if ($accounts->verifiedOwner($email) === $profileId) {
                $accounts->addressShown($profileId, $email, ProfileProvisioner::SHOWN_BY_PROVIDER, $link);
            }
        }

        // The main one is proved by the same sign-in: put back if a fresh start took it.
        if ($hadMain) {
            $this->attach($profileId, $main, $link);
        }

        $added = [];
        $skipped = [];

        foreach ($emails as $email) {
            $outcome = $this->attach($profileId, $email, $link);
            if ($outcome === 'added') {
                $added[] = $email;
            } elseif ($outcome === 'skipped') {
                $skipped[] = $email;
            }
        }

        $removed = $this->detachMissing(
            $profileId,
            $mainEmail !== null ? [...$emails, strtolower(trim($mainEmail))] : $emails,
        );

        // After the writes, so a policy failure can never undo them. The same
        // DNS-proven domain rule as an address confirmed in core.
        if ($this->domainPolicy !== null) {
            foreach ($added as $email) {
                try {
                    $this->domainPolicy->applyToVerifiedEmail($email, $profileId);
                } catch (\Throwable $e) {
                    \Whity\Core\Log\ScrubbedErrorLog::failure('[whity-id emails] domain policy failed for profile ' . $profileId, $e);
                }
            }
        }

        return ['added' => $added, 'removed' => $removed, 'skipped' => $skipped];
    }

    /** @return 'added'|'confirmed'|'kept'|'skipped' */
    private function attach(int $profileId, string $email, ?int $link): string
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        // In any case (WHIT-1590); a confirmed row first should duplicates remain.
        $email = EmailAddress::normalise($email);
        $stmt = $this->db->prepare(
            'SELECT id, profile_id, verified FROM profile_emails WHERE ' . EmailAddress::MATCH . ' ORDER BY verified DESC, id ASC LIMIT 1'
        );
        $stmt->execute([$email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row !== false && (int) $row['profile_id'] === $profileId) {
            if (DbBool::of($row['verified'] ?? false)) {
                return 'kept';
            }
            // Rule 3: Whity ID has just proved it.
            $this->db->prepare('UPDATE profile_emails SET verified = TRUE WHERE id = ? AND profile_id = ? AND shown_by IS NOT NULL')->execute([(int) $row['id'], $profileId]);
            (new ProfileProvisioner($this->db))->addressShown($profileId, $email, ProfileProvisioner::SHOWN_BY_PROVIDER, $link);

            return 'confirmed';
        }

        if ($row !== false) {
            if (DbBool::of($row['verified'] ?? false)) {
                return 'skipped'; // Rule 1.
            }
            try {
                (new ProfileProvisioner($this->db))->releaseUnconfirmedClaim($email); // Rule 2.
            } catch (UnconfirmedEmailClaimException) {
                return 'skipped';
            }
        }

        try {
            $this->db->prepare(
                'INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, source, created_at)
                 VALUES (?, ?, FALSE, FALSE, NULL, ?, NOW())'
            )->execute([$profileId, $email, self::SOURCE]);
        } catch (\PDOException) {
            // Somebody took it between the read and the write: rule 1 again.
            return 'skipped';
        }
        // Shown the one way every address is, so an account somebody else typed starts afresh here too.
        (new ProfileProvisioner($this->db))->addressShown($profileId, $email, ProfileProvisioner::SHOWN_BY_PROVIDER, $link);

        return 'added';
    }

    /**
     * @param list<string> $keep
     * @return list<string>
     */
    private function detachMissing(int $profileId, array $keep): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, email FROM profile_emails WHERE profile_id = ? AND source = ? AND is_primary = FALSE'
        );
        $stmt->execute([$profileId, self::SOURCE]);

        $removed = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $email = (string) $row['email'];
            if (in_array($email, $keep, true)) {
                continue;
            }
            $this->db->prepare('DELETE FROM profile_emails WHERE id = ? AND profile_id = ? AND is_primary = FALSE')
                ->execute([(int) $row['id'], $profileId]);
            $removed[] = $email;
            $this->forgetAsContact($profileId, $email);
        }

        return $removed;
    }

    /** Workspaces that knew the person by this address fall back to the main one, and are told. */
    private function forgetAsContact(int $profileId, string $email): void
    {
        // @tenant-guard-ignore: a person's own address leaving their account, across every workspace that used it; each is logged under its own tenant below
        $stmt = $this->db->prepare('SELECT id, tenant_id FROM memberships WHERE profile_id = ? AND contact_email = ?');
        $stmt->execute([$profileId, $email]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return;
        }

        // @tenant-guard-ignore: same rows as above, by id
        $this->db->prepare('UPDATE memberships SET contact_email = NULL WHERE profile_id = ? AND contact_email = ?')
            ->execute([$profileId, $email]);

        foreach ($rows as $row) {
            try {
                $this->audit?->record('membership.contact_email.removed', [
                    'tenant_id' => (int) $row['tenant_id'],
                    'target_type' => 'membership',
                    'target_id' => (int) $row['id'],
                    'metadata' => ['profile_id' => $profileId, 'reason' => 'removed_from_whity_id'],
                ]);
            } catch (\Throwable $e) {
                \Whity\Core\Log\ScrubbedErrorLog::failure('[whity-id emails] audit failed', $e);
            }
        }
    }
}
