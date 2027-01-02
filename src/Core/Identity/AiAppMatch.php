<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Auth\TwoFactorPolicyResolver;
use Whity\Core\Db\DbBool;
use Whity\Core\Delegation\DelegationRepository;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;

/**
 * Who an AI app may work for without the person linking their account first
 * (WHIT-2340): the one rule behind the provider's question, the link it asks
 * for, and the counts the operator sees, so they can never disagree.
 *
 * The sign-in provider (Whity ID) says which address a person has shown there.
 * It is matched with an address the same person has shown HERE. Only that: an
 * address an administrator typed, one saved before the proof was recorded, and
 * one two accounts share prove nothing and match nobody.
 *
 * An AI app connected through the provider does not pass this installation's
 * own second step, and a match is made on an address alone. So these people are
 * never matched and link their account themselves, signed in here:
 *  - anyone in the System workspace;
 *  - administrators: an owner of any workspace, or anyone with a privileged
 *    permission ({@see CustomerSafeRole::isPrivilegedPermission()}) in any
 *    workspace. Read wider than what they may do today: a suspended membership,
 *    a role held at one record and a permission lent for a while count too;
 *  - anyone with two-step on, or who must turn it on in a workspace of theirs
 *    ({@see TwoFactorPolicyResolver}), whether or not their time to do so is up;
 *  - anyone who has another sign-in account linked.
 *
 * It creates no account and no session.
 */
final class AiAppMatch
{
    /** Would be matched. */
    public const MATCH = 'match';

    /** Has an account at the provider linked already. */
    public const LINKED = 'linked';

    /** Links by hand, and why. The first that fits, in this order. */
    public const OPERATOR = 'operator';
    public const ADMINISTRATOR = 'administrator';
    public const TWO_STEP = 'two_step';
    public const OTHER_ACCOUNT = 'other_account';
    public const ADDRESS = 'address';

    public const BY_HAND = [self::OPERATOR, self::ADMINISTRATOR, self::TWO_STEP, self::OTHER_ACCOUNT, self::ADDRESS];

    /**
     * Whose memberships count, in the matching, the counts and the provider's
     * list: a workspace's staff and its customers. The one place to change that.
     */
    private const KINDS = "am.kind IN ('member', 'customer')";

    /** People who can use this installation today; `p` is profiles. */
    private const PERSON = "COALESCE(p.status, 'active') = 'active'
        AND COALESCE(p.auth_method, '') <> 'service'
        AND EXISTS (SELECT 1 FROM memberships am WHERE am.profile_id = p.id AND am.status = 'active' AND am.tenant_id <> 0 AND " . self::KINDS . ')';

    /** An address its owner has shown they hold, and nobody else has; `e` is profile_emails. */
    private const SHOWN = "e.verified = TRUE AND e.email_conflict = FALSE AND e.vouched_at IS NULL
        AND e.shown_by IN ('" . ProfileProvisioner::SHOWN_BY_LINK . "', '" . ProfileProvisioner::SHOWN_BY_CODE . "', '"
        . ProfileProvisioner::SHOWN_BY_PROVIDER . "', '" . ProfileProvisioner::SHOWN_BY_EARLIER . "')
        AND NOT EXISTS (SELECT 1 FROM profile_emails o WHERE LOWER(o.email) = LOWER(e.email) AND o.id <> e.id)";

    public function __construct(
        private readonly PDO $db,
        private readonly RoleChecker $roles,
        private readonly TwoFactorPolicyResolver $twoStep,
    ) {
    }

    /**
     * The operator's choice, and only while people may link the provider here at
     * all: with both single sign-on and "for AI apps only" off, nobody who isn't
     * matched could link by hand, and the provider has no business here.
     */
    public function on(): bool
    {
        $settings = new GlobalSettingsRepository($this->db);

        return $settings->get(SettingsRegistry::AI_APP_EMAIL_MATCH) === 'true'
            && ($settings->get(SettingsRegistry::SSO_ENABLED) !== 'false'
                || $settings->get(SettingsRegistry::SSO_LINK_ONLY) === 'true');
    }

    /** The one person this address may be matched with, or null. Says nothing about why not. */
    public function find(string $issuer, string $email): ?int
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $stmt = $this->db->prepare('SELECT e.profile_id FROM profile_emails e WHERE LOWER(e.email) = LOWER(?) AND ' . self::SHOWN . ' LIMIT 1');
        $stmt->execute([EmailAddress::normalise($email)]);
        $found = $stmt->fetchColumn();
        if ($found === false) {
            return null;
        }
        $profileId = (int) $found;

        return ($this->standings($issuer, $profileId)[$profileId] ?? null) === self::MATCH ? $profileId : null;
    }

    /**
     * How many people there are of each kind. Never who.
     *
     * @return array{match: int, linked: int, by_hand: array<string, int>}
     */
    public function counts(string $issuer): array
    {
        $found = array_count_values($this->standings($issuer));
        $byHand = [];
        foreach (self::BY_HAND as $reason) {
            $byHand[$reason] = $found[$reason] ?? 0;
        }

        return ['match' => $found[self::MATCH] ?? 0, 'linked' => $found[self::LINKED] ?? 0, 'by_hand' => $byHand];
    }

    /**
     * The people the provider may know: who can use this installation and has
     * shown the address they are listed with. Nobody of the System workspace.
     *
     * @return array{people: list<array{id: string, name: string, email: string, language: string|null}>, next: string|null}
     */
    public function people(int $after, int $limit): array
    {
        // The provider's list is about people across every workspace (ADR 0005 §1); profiles and profile_emails are GLOBAL.
        // Memberships only say that a person belongs somewhere, and not to the System workspace
        $stmt = $this->db->prepare(
            'SELECT x.id, x.display_name, x.language_code, x.email FROM (
                SELECT p.id, p.display_name, p.language_code,
                       (SELECT e.email FROM profile_emails e WHERE e.profile_id = p.id AND ' . self::SHOWN . '
                         ORDER BY e.is_primary DESC, e.id ASC LIMIT 1) AS email
                  FROM profiles p
                 WHERE p.id > :after AND ' . self::PERSON . '
                   AND NOT EXISTS (SELECT 1 FROM memberships sm WHERE sm.profile_id = p.id AND sm.tenant_id = 0)
             ) x
             WHERE x.email IS NOT NULL
             ORDER BY x.id LIMIT ' . ($limit + 1)
        );
        $stmt->execute([':after' => $after]);
        $people = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $language = trim((string) ($row['language_code'] ?? ''));
            $people[] = [
                'id'       => (string) $row['id'],
                'name'     => (string) ($row['display_name'] ?? ''),
                'email'    => EmailAddress::normalise((string) $row['email']),
                'language' => $language === '' ? null : $language,
            ];
        }
        $more = count($people) > $limit;
        $people = array_slice($people, 0, $limit);

        return ['people' => $people, 'next' => $more && $people !== [] ? $people[count($people) - 1]['id'] : null];
    }

    /**
     * Where each person stands, or one person.
     *
     * @return array<int, string> profile id => one of the constants above
     */
    private function standings(string $issuer, ?int $only = null): array
    {
        // A person's own memberships in every workspace decide whether an address may speak for them (ADR 0005 §1)
        $stmt = $this->db->prepare(
            'SELECT p.id, p.two_factor_enabled, p.auth_method,
                    (SELECT COUNT(*) FROM memberships sm WHERE sm.profile_id = p.id AND sm.tenant_id = 0) AS operator,
                    (SELECT COUNT(*) FROM external_identities g WHERE g.profile_id = p.id AND g.provider_id IS NULL AND g.issuer = :issuer) AS linked,
                    (SELECT COUNT(*) FROM external_identities a WHERE a.profile_id = p.id) AS accounts,
                    (SELECT COUNT(*) FROM profile_emails e WHERE e.profile_id = p.id AND ' . self::SHOWN . ') AS shown
               FROM profiles p
              WHERE ' . self::PERSON . ($only === null ? '' : ' AND p.id = :only')
        );
        $stmt->execute([':issuer' => $issuer] + ($only === null ? [] : [':only' => $only]));
        $administrators = $this->administrators($only);
        $policed = $this->inWorkspacesWithTwoStepRules($only);

        $standings = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $id = (int) $row['id'];
            $standings[$id] = match (true) {
                (int) $row['linked'] > 0 => self::LINKED,
                (int) $row['operator'] > 0 => self::OPERATOR,
                isset($administrators[$id]) => self::ADMINISTRATOR,
                DbBool::of($row['two_factor_enabled'] ?? false) || $this->mustTurnOnTwoStep($id, $policed[$id] ?? []) => self::TWO_STEP,
                // 'idp': somebody else's provider governs the account, whatever became of its link.
                (int) $row['accounts'] > 0 || $row['auth_method'] === AuthMethod::IDP => self::OTHER_ACCOUNT,
                (int) $row['shown'] === 0 => self::ADDRESS,
                default => self::MATCH,
            };
        }

        return $standings;
    }

    /**
     * Everybody's memberships in the workspaces that have any rule about
     * two-step, so the resolver is asked only where it could say yes.
     *
     * @return array<int, list<array{tenant: int, unit: int|null}>>
     */
    private function inWorkspacesWithTwoStepRules(?int $only): array
    {
        $stmt = $this->db->prepare(
            'SELECT am.profile_id, am.tenant_id, am.ou_id FROM memberships am
              WHERE am.status = \'active\' AND am.tenant_id <> 0 AND ' . self::KINDS . ' AND EXISTS (SELECT 1 FROM two_factor_policies t WHERE t.tenant_id = am.tenant_id)'
            . ($only === null ? '' : ' AND am.profile_id = ' . $only)
        );
        $stmt->execute();
        $memberships = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $memberships[(int) $row['profile_id']][] = ['tenant' => (int) $row['tenant_id'], 'unit' => $row['ou_id'] === null ? null : (int) $row['ou_id']];
        }

        return $memberships;
    }

    /** @param list<array{tenant: int, unit: int|null}> $memberships */
    private function mustTurnOnTwoStep(int $profileId, array $memberships): bool
    {
        foreach ($memberships as $at) {
            if ($this->twoStep->isEnforced($at['tenant'], $profileId, $at['unit'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Who runs a workspace, or part of one: its owners, and everybody a
     * privileged permission reaches, by their role, their unit's roles, a role
     * at one record, or a permission lent to them or to their role.
     *
     * @return array<int, true>
     */
    private function administrators(?int $only): array
    {
        $mine = $only === null ? '' : ' AND profile_id = ' . $only;
        $found = [];

        // @tenant-guard-ignore: owning ANY workspace counts, so every workspace is read
        foreach ($this->rows('SELECT DISTINCT profile_id FROM workspace_owners WHERE 1 = 1' . $mine) as $row) {
            $found[(int) $row['profile_id']] = true;
        }

        $lent = [];
        $now = gmdate('Y-m-d H:i:s');
        // @tenant-guard-ignore: each row is judged with its own workspace below
        foreach ($this->rows(
            'SELECT tenant_id, grantee_type, grantee_id, permission FROM permission_delegations
              WHERE revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)',
            [$now]
        ) as $row) {
            if (!CustomerSafeRole::isPrivilegedPermission((string) $row['permission'])) {
                continue;
            }
            if ($row['grantee_type'] === DelegationRepository::GRANTEE_ROLE) {
                $lent[(int) $row['tenant_id']][(int) $row['grantee_id']] = true;
            } elseif ($only === null || $only === (int) $row['grantee_id']) {
                $found[(int) $row['grantee_id']] = true;
            }
        }

        $known = [];
        $power = function (int $tenantId, ?int $roleId, ?int $ouId) use (&$known, $lent): bool {
            return $known[$tenantId . ':' . $roleId . ':' . $ouId] ??= (function () use ($tenantId, $roleId, $ouId, $lent): bool {
                $roleIds = $this->roles->roleIdsAt($tenantId, $roleId, $ouId);
                foreach ($roleIds as $id) {
                    if (isset($lent[$tenantId][$id])) {
                        return true;
                    }
                }
                foreach ($this->roles->permissionsOfRoles($roleIds, $tenantId) as $permission) {
                    if (CustomerSafeRole::isPrivilegedPermission($permission)) {
                        return true;
                    }
                }

                return false;
            })();
        };

        // A role at one record, for one person or for everybody in the workspace.
        $everybody = [];
        // @tenant-guard-ignore: each row is judged with its own workspace
        foreach ($this->rows(
            'SELECT DISTINCT tenant_id, role_id, profile_id FROM resource_role_assignments WHERE profile_id IS NULL'
            . ($only === null ? ' OR profile_id IS NOT NULL' : ' OR profile_id = ' . $only)
        ) as $row) {
            if (!$power((int) $row['tenant_id'], (int) $row['role_id'], null)) {
                continue;
            }
            if ($row['profile_id'] === null) {
                $everybody[(int) $row['tenant_id']] = true;
            } else {
                $found[(int) $row['profile_id']] = true;
            }
        }

        // @tenant-guard-ignore: each membership is judged with its own workspace; whatever its status, so a suspended administrator counts
        foreach ($this->rows('SELECT profile_id, tenant_id, role_id, ou_id FROM memberships WHERE 1 = 1' . $mine) as $row) {
            $id = (int) $row['profile_id'];
            $tenantId = (int) $row['tenant_id'];
            if (isset($found[$id])) {
                continue;
            }
            if (isset($everybody[$tenantId]) || $power(
                $tenantId,
                $row['role_id'] === null ? null : (int) $row['role_id'],
                $row['ou_id'] === null ? null : (int) $row['ou_id'],
            )) {
                $found[$id] = true;
            }
        }

        return $found;
    }

    /**
     * @param list<mixed> $with
     * @return \Generator<int, array<string, mixed>>
     */
    private function rows(string $sql, array $with = []): \Generator
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($with);
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            yield $row;
        }
    }
}
