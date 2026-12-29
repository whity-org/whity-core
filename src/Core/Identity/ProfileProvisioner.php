<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Core\Db\DbBool;

/**
 * Find-or-create the global profile that owns an email address.
 *
 * `profile_emails.email` is globally UNIQUE (ADR 0005 §2), so an email that
 * already has a profile REUSES it — the same person added to a second tenant is
 * one identity with two memberships, never two identities. Creating a duplicate
 * here would not merely be untidy: it would split that person's credentials and
 * token epoch across two rows, so a password change or a forced logout would
 * apply to only one of them.
 *
 * This lives outside the API handlers because BOTH the user-creation path and
 * tenant provisioning need it, and an identity written two slightly different
 * ways is an identity that eventually diverges.
 *
 * Every method here MUST run inside the caller's transaction. A profile without
 * its primary email, or an email without its profile, is a broken identity that
 * no later request can repair — so the caller owns the transaction boundary,
 * because only the caller knows what else has to land with it.
 */
final class ProfileProvisioner
{
    public const SHOWN_BY_LINK = 'link';
    public const SHOWN_BY_CODE = 'code';
    public const SHOWN_BY_PROVIDER = 'provider';
    /** Shown before an administrator changed the sign-in, and the account is its owner's again. */
    public const SHOWN_BY_EARLIER = 'earlier';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The profile id owning `$email`, creating the profile if there is none.
     *
     * The password hash is used ONLY when creating; an existing profile keeps
     * the credential it already had. Silently re-hashing someone's password
     * because an administrator typed one into a provisioning form would be a
     * credential reset disguised as a membership grant.
     *
     * @param string $email        The address, already validated by the caller.
     * @param string $passwordHash A hash for the profile, when one is created.
     * @param string|null $displayName the new profile's name (WHIT-1534: an invited
     *        contact's name); the part of the address before the @ when null or empty.
     *        An existing profile keeps its own name.
     * @param int|null $vouchedBy the workspace whose administrator typed the address,
     *        when its owner has not shown they hold it ({@see self::provenOwner()}).
     *        Never changes an existing profile.
     * @param string|null $shownBy how the person has just shown they hold it; null: they have not.
     * @return int The profile id, existing or new.
     */
    public function findOrCreate(string $email, string $passwordHash, ?string $displayName = null, ?int $vouchedBy = null, ?string $shownBy = null): int
    {
        // WHIT-1590: one spelling, whatever the caller typed.
        $email = EmailAddress::normalise($email);
        $profileId = $this->verifiedOwner($email);
        if ($profileId !== null) {
            return $profileId;
        }

        // #2245: an address nobody has CONFIRMED belongs to nobody. Release an
        // unconfirmed claim before the new profile takes the address.
        $this->releaseUnconfirmedClaim($email);

        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $profile = $this->db->prepare(
            'INSERT INTO profiles
                 (display_name, password_hash, two_factor_enabled,
                  two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (?, ?, false, 0, 0, NOW(), NOW())'
        );
        $name = trim((string) $displayName);
        $profile->execute([$name !== '' ? mb_substr($name, 0, 255) : self::localPart($email), $passwordHash]);
        $newId = (int) $this->db->lastInsertId();

        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $this->db->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, vouched_by_tenant_id, created_at)
             VALUES (?, ?, true, true, ?, ?, NOW())'
        )->execute([$newId, $email, $shownBy, $vouchedBy]);

        return $newId;
    }

    /**
     * The profile owning `$email` through a CONFIRMED address, or null (#2245).
     *
     * `profile_emails.email` is globally unique, but a row is only a CLAIM until
     * its owner follows the link sent to the address: anyone signed in can add
     * any address to their own account, unconfirmed. Joining that address to a
     * workspace, an invitation or a sign-up on the strength of such a row would
     * hand somebody else's membership to whoever typed it first. So every
     * identity-linking lookup answers only for confirmed rows.
     */
    public function verifiedOwner(string $email): ?int
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2); one
        // address in any case is one row (WHIT-1590). A confirmed row first, in
        // case an install still holds duplicates migration 432 left for the operator.
        $stmt = $this->db->prepare(
            'SELECT profile_id, verified FROM profile_emails WHERE ' . EmailAddress::MATCH . ' ORDER BY verified DESC, id ASC LIMIT 1'
        );
        $stmt->execute([EmailAddress::normalise($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || !DbBool::of($row['verified'] ?? false)) {
            return null;
        }

        return (int) $row['profile_id'];
    }

    /**
     * The profile whose owner has SHOWN they hold `$email`, or null.
     *
     * A confirmed address is enough to sign in with. It is not always proof: a
     * workspace's administrator may have typed it while making the account.
     * That workspace may rely on its own word (`$tenantId`); anything another
     * workspace gives on the strength of an address asks here.
     */
    public function provenOwner(string $email, ?int $tenantId = null): ?int
    {
        $owner = $this->verifiedOwner($email);
        if ($owner === null) {
            return null;
        }
        $origin = $this->originOf($email);

        return $origin['shown'] || ($tenantId !== null && $origin['by'] === $tenantId) ? $owner : null;
    }

    /** The workspace that typed this address, while its owner has not shown they hold it; else null. */
    public function vouchedBy(string $email): ?int
    {
        return $this->originOf($email)['by'];
    }

    /** @return array{shown: bool, by: int|null} */
    private function originOf(string $email): array
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $stmt = $this->db->prepare(
            'SELECT shown_by, vouched_by_tenant_id FROM profile_emails WHERE ' . EmailAddress::MATCH . ' ORDER BY verified DESC, id ASC LIMIT 1'
        );
        $stmt->execute([EmailAddress::normalise($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'shown' => $row !== false && $row['shown_by'] !== null,
            'by' => $row === false || $row['vouched_by_tenant_id'] === null ? null : (int) $row['vouched_by_tenant_id'],
        ];
    }

    /**
     * An administrator has set how this person signs in, so from now on the
     * account is their word again: other workspaces wait until the person shows
     * the address once more. Sign-in itself goes on as before.
     *
     * For an address its owner had shown, the moment and the second step of that
     * moment are kept, so that only what was added since ends later
     * ({@see AccountFreshStart}). A second change keeps the first moment, and an
     * address shown between the two is nobody's for certain.
     *
     * A shown address without a moment to go by is not the administrator's word
     * either, so it is left with no origin: it is never taken for a typed one.
     *
     * @param bool $addressToo the address itself was typed: nothing earlier counts
     */
    public function typedByAdministrator(int $profileId, int $tenantId, bool $addressToo = false): void
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $typed = $this->db->prepare('SELECT 1 FROM profile_emails WHERE profile_id = ? AND shown_by IS NULL AND vouched_by_tenant_id IS NOT NULL LIMIT 1');
        $typed->execute([$profileId]);
        $certain = $typed->fetchColumn() === false && !$addressToo;
        $moment = $certain ? 'CURRENT_TIMESTAMP' : 'NULL';
        $typist = $certain ? '?' : 'CASE WHEN shown_by IS NOT NULL THEN NULL ELSE CAST(? AS INTEGER) END';
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $this->db->prepare(
            "UPDATE profile_emails
                SET vouched_at = CASE WHEN shown_by IS NOT NULL THEN {$moment} ELSE vouched_at END,
                    vouched_second_step = CASE WHEN shown_by IS NOT NULL THEN ? ELSE vouched_second_step END,
                    vouched_by_tenant_id = {$typist},
                    shown_by = NULL
              WHERE profile_id = ?"
        )->execute([$this->secondStepOf($profileId), $tenantId, $profileId]);
        if ($addressToo) {
            // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
            $this->db->prepare('UPDATE profile_emails SET vouched_at = NULL, vouched_second_step = NULL WHERE profile_id = ?')
                ->execute([$profileId]);
        }
    }

    /** A hash that stays the same while the person's second step does; null: it is off. */
    private function secondStepOf(int $profileId): ?string
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT two_factor_secret FROM profiles WHERE id = ? AND two_factor_enabled = TRUE');
        $stmt->execute([$profileId]);
        $secret = $stmt->fetchColumn();

        return is_string($secret) && $secret !== '' ? hash('sha256', $secret) : null;
    }

    /**
     * This person has just shown they hold the address: a code or link sent to
     * it, or a trusted provider. The one place that writes it.
     *
     * When somebody else could have been using the account until now, because
     * they typed its address or password, everything they may have left on it
     * ends in the same step ({@see AccountFreshStart}). So does the first address
     * a person adds and shows while the account's own was typed and never shown:
     * only then is anybody certain to be there. The typed address stays as it is.
     *
     * @param string   $how      one of the SHOWN_BY_ values
     * @param int|null $keepLink the linked sign-in this person has just used
     * @return bool whether the account had such a fresh start
     */
    public function addressShown(int $profileId, string $email, string $how, ?int $keepLink = null): bool
    {
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }
        try {
            // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
            $stmt = $this->db->prepare(
                'SELECT id, verified, vouched_by_tenant_id, vouched_at, vouched_second_step FROM profile_emails
                  WHERE profile_id = ? AND shown_by IS NULL AND ' . EmailAddress::MATCH . ' LIMIT 1'
            );
            $stmt->execute([$profileId, EmailAddress::normalise($email)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $fresh = false;
            if ($row !== false) {
                $write = $this->db->prepare(
                    'UPDATE profile_emails
                        SET verified = TRUE, shown_by = ?, vouched_by_tenant_id = NULL, vouched_at = NULL, vouched_second_step = NULL
                      WHERE id = ? AND shown_by IS NULL'
                );
                $write->execute([$how, (int) $row['id']]);
                $besideTyped = $row['vouched_by_tenant_id'] === null && $this->hasTypedAddress($profileId);
                // An address the person added and had not confirmed yet is only theirs.
                $fresh = $write->rowCount() === 1
                    && (DbBool::of($row['verified'] ?? false) || $row['vouched_by_tenant_id'] !== null
                        || ($besideTyped && !$this->hasOtherShownAddress($profileId, (int) $row['id'])));
                if ($fresh) {
                    (new AccountFreshStart($this->db))->begin(
                        $profileId,
                        (int) $row['id'],
                        $keepLink,
                        $row['vouched_at'] === null ? null : (string) $row['vouched_at'],
                        $row['vouched_second_step'] !== null && trim((string) $row['vouched_second_step']) === $this->secondStepOf($profileId),
                        $besideTyped,
                    );
                }
            }
            if ($ownTx) {
                $this->db->commit();
            }

            return $fresh;
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Whether an address of this account was typed by an administrator and its owner has never shown it. */
    private function hasTypedAddress(int $profileId): bool
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $stmt = $this->db->prepare('SELECT 1 FROM profile_emails WHERE profile_id = ? AND shown_by IS NULL AND vouched_by_tenant_id IS NOT NULL AND vouched_at IS NULL LIMIT 1');
        $stmt->execute([$profileId]);

        return $stmt->fetchColumn() !== false;
    }

    private function hasOtherShownAddress(int $profileId, int $emailId): bool
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $stmt = $this->db->prepare('SELECT 1 FROM profile_emails WHERE profile_id = ? AND id <> ? AND shown_by IS NOT NULL LIMIT 1');
        $stmt->execute([$profileId, $emailId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Free an address for a new owner who has shown they hold it, or who an
     * administrator is creating (#2245).
     *
     * An unconfirmed SECONDARY address is a pending claim: it is removed (its
     * pending confirmation goes with it), so a squatter can neither take the
     * membership nor block the real owner. An unconfirmed PRIMARY address is
     * somebody's sign-in address that was never confirmed; deleting it would
     * break that account, so this refuses instead. A confirmed address is never
     * touched. Call only after {@see self::verifiedOwner()} returned null.
     *
     * @throws UnconfirmedEmailClaimException when the address is another
     *         account's unconfirmed sign-in address.
     */
    public function releaseUnconfirmedClaim(string $email): void
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $stmt = $this->db->prepare(
            'SELECT id, verified, is_primary FROM profile_emails WHERE ' . EmailAddress::MATCH . ' ORDER BY verified DESC, is_primary DESC, id ASC LIMIT 1'
        );
        $stmt->execute([EmailAddress::normalise($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || DbBool::of($row['verified'] ?? false)) {
            return;
        }
        if (DbBool::of($row['is_primary'] ?? false)) {
            throw new UnconfirmedEmailClaimException();
        }

        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $this->db->prepare('DELETE FROM profile_emails WHERE id = ? AND verified = false AND is_primary = false')
            ->execute([(int) $row['id']]);
    }

    /**
     * The local part of an email, used as a new profile's display name.
     *
     * `strrpos` rather than `strpos`: the local part may itself contain a quoted
     * '@', and the domain may not, so the LAST one is the separator.
     */
    public static function localPart(string $email): string
    {
        $at = strrpos($email, '@');

        return $at !== false ? substr($email, 0, $at) : $email;
    }
}
