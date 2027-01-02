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

    /** Whose people the operator shares: a workspace's own, or its customers too. */
    public const MEMBERS = 'members';
    public const MEMBERS_AND_CUSTOMERS = 'members_customers';

    /** People who can use this installation today, customers included; `p` is profiles. {@see self::person()} */
    private const PERSON = "COALESCE(p.status, 'active') = 'active'
        AND COALESCE(p.auth_method, '') <> 'service'
        AND EXISTS (SELECT 1 FROM memberships am WHERE am.profile_id = p.id AND am.status = 'active' AND am.tenant_id <> 0)";

    /** ...and a member somewhere. Somebody who is a member and a customer is a member. */
    private const MEMBER = "EXISTS (SELECT 1 FROM memberships mm WHERE mm.profile_id = p.id AND mm.status = 'active' AND mm.tenant_id <> 0 AND mm.kind = 'member')";

    private const OPERATES = 'EXISTS (SELECT 1 FROM memberships sm WHERE sm.profile_id = p.id AND sm.tenant_id = 0)';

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

    /** Whose people are shared and matched. Anything but the wider choice means members only. */
    public function who(): string
    {
        return (new GlobalSettingsRepository($this->db))->get(SettingsRegistry::AI_APP_EMAIL_MATCH_WHO) === self::MEMBERS_AND_CUSTOMERS
            ? self::MEMBERS_AND_CUSTOMERS
            : self::MEMBERS;
    }

    /**
     * Whether a saved link still counts for AI apps. One the person made, by
     * hand or by signing in, always does, and nothing is read for it. One made
     * by matching does not while its person is somebody who must link by hand
     * for what they may do here: an operator, an administrator, or two-step.
     * Asked on each use, so it follows a change of role at once. A new address,
     * and the operator's choices, change nothing about a link that is made.
     *
     * @param array<string, mixed> $link a row of {@see ExternalIdentityRepository}
     */
    public function holds(array $link): bool
    {
        if (($link['linked_via'] ?? null) === null) {
            return true;
        }
        $profileId = (int) $link['profile_id'];
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT p.id, p.two_factor_enabled, ' . self::OPERATES . ' AS operator FROM profiles p WHERE p.id = ?');
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $this->mustLinkByHand($profileId)($row) === null;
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

        $person = $this->standings($issuer, $profileId)[$profileId] ?? null;
        if ($person === null || (!$person['member'] && $this->who() === self::MEMBERS)) {
            return null;
        }

        return $person['standing'] === self::MATCH ? $profileId : null;
    }

    /**
     * How many people there are of each kind, for both choices of whom to share.
     * Never who. `shared` is the length of the list {@see self::people()} gives.
     *
     * @return array{members: array{shared: int, match: int, linked: int, by_hand: array<string, int>}, members_customers: array{shared: int, match: int, linked: int, by_hand: array<string, int>}}
     */
    public function counts(string $issuer): array
    {
        $none = ['shared' => 0, 'match' => 0, 'linked' => 0, 'by_hand' => array_fill_keys(self::BY_HAND, 0)];
        $counts = [self::MEMBERS => $none, self::MEMBERS_AND_CUSTOMERS => $none];
        foreach ($this->standings($issuer) as $person) {
            foreach ($person['member'] ? [self::MEMBERS, self::MEMBERS_AND_CUSTOMERS] : [self::MEMBERS_AND_CUSTOMERS] as $who) {
                $counts[$who]['shared'] += $person['shared'] ? 1 : 0;
                match ($person['standing']) {
                    self::MATCH => $counts[$who]['match']++,
                    self::LINKED => $counts[$who]['linked']++,
                    default => $counts[$who]['by_hand'][$person['standing']]++,
                };
            }
        }

        return $counts;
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
                 WHERE p.id > :after AND ' . self::PERSON . ($this->who() === self::MEMBERS ? ' AND ' . self::MEMBER : '') . '
                   AND NOT ' . self::OPERATES . '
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
     * Where each person stands, or one person: customers too, whatever the
     * operator chose, with whether they are a member and would be listed.
     *
     * @return array<int, array{standing: string, member: bool, shared: bool}> by profile id; `standing` is one of the constants above
     */
    private function standings(string $issuer, ?int $only = null): array
    {
        // A person's own memberships in every workspace decide whether an address may speak for them (ADR 0005 §1)
        $stmt = $this->db->prepare(
            'SELECT p.id, p.two_factor_enabled, p.auth_method, ' . self::OPERATES . ' AS operator, ' . self::MEMBER . ' AS member,
                    EXISTS (SELECT 1 FROM external_identities g WHERE g.profile_id = p.id AND g.provider_id IS NULL AND g.issuer = :issuer) AS linked,
                    EXISTS (SELECT 1 FROM external_identities h WHERE h.profile_id = p.id AND h.provider_id IS NULL AND h.issuer = :by_hand_issuer AND h.linked_via IS NULL) AS linked_by_hand,
                    EXISTS (SELECT 1 FROM external_identities a WHERE a.profile_id = p.id) AS accounts,
                    EXISTS (SELECT 1 FROM profile_emails e WHERE e.profile_id = p.id AND ' . self::SHOWN . ') AS shown
               FROM profiles p
              WHERE ' . self::PERSON . ($only === null ? '' : ' AND p.id = :only')
        );
        $stmt->execute([':issuer' => $issuer, ':by_hand_issuer' => $issuer] + ($only === null ? [] : [':only' => $only]));
        $mustLinkByHand = $this->mustLinkByHand($only);

        $standings = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $shown = DbBool::of($row['shown']);
            $standings[(int) $row['id']] = [
                // First a link the person made, which always holds; then what forbids matching, and a matched link with it.
                'standing' => DbBool::of($row['linked_by_hand']) ? self::LINKED : ($mustLinkByHand($row) ?? match (true) {
                    DbBool::of($row['linked']) => self::LINKED,
                    // 'idp': somebody else's provider governs the account, whatever became of its link.
                    DbBool::of($row['accounts']) || $row['auth_method'] === AuthMethod::IDP => self::OTHER_ACCOUNT,
                    !$shown => self::ADDRESS,
                    default => self::MATCH,
                }),
                'member' => DbBool::of($row['member']),
                'shared' => $shown && !DbBool::of($row['operator']),
            ];
        }

        return $standings;
    }

    /**
     * Who must link by hand for what they may do here, and why: the first that
     * fits, or null. For everybody, or cheaply for one person. Each part is
     * read only when a row needs it.
     *
     * @return \Closure(array<string, mixed>): ?string takes a row with `id`, `operator` and `two_factor_enabled`
     */
    private function mustLinkByHand(?int $only): \Closure
    {
        $administrators = null;
        $required = null;

        return function (array $row) use ($only, &$administrators, &$required): ?string {
            $id = (int) $row['id'];
            if (DbBool::of($row['operator'])) {
                return self::OPERATOR;
            }
            $administrators ??= $this->administrators($only);
            if (isset($administrators[$id])) {
                return self::ADMINISTRATOR;
            }
            if (DbBool::of($row['two_factor_enabled'] ?? false)) {
                return self::TWO_STEP;
            }
            $required ??= $this->mustTurnOnTwoStep($only);

            return isset($required[$id]) ? self::TWO_STEP : null;
        };
    }

    /**
     * Who must turn on two-step in a workspace of theirs. The resolver decides;
     * it is asked only about workspaces that have any rule.
     *
     * @return array<int, true>
     */
    private function mustTurnOnTwoStep(?int $only): array
    {
        $units = [];
        // Each membership is judged with its own workspace below
        foreach ($this->rows(
            "SELECT am.profile_id, am.tenant_id, am.ou_id FROM memberships am
              WHERE am.status = 'active' AND EXISTS (SELECT 1 FROM two_factor_policies t WHERE t.tenant_id = am.tenant_id)"
            . ($only === null ? '' : ' AND am.profile_id = ' . $only)
        ) as $row) {
            $units[(int) $row['tenant_id']][(int) $row['profile_id']] = $row['ou_id'] === null ? null : (int) $row['ou_id'];
        }
        $required = [];
        foreach ($units as $tenantId => $people) {
            foreach ($this->twoStep->enforcedAmong($tenantId, $people) as $profileId) {
                $required[$profileId] = true;
            }
        }

        return $required;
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

        // For one person, only what is lent or assigned where they belong.
        $theirs = $only === null ? '' : ' AND tenant_id IN (SELECT tenant_id FROM memberships WHERE profile_id = ' . $only . ')';
        $lent = [];
        $now = gmdate('Y-m-d H:i:s');
        // @tenant-guard-ignore: each row is judged with its own workspace below
        foreach ($this->rows(
            'SELECT tenant_id, grantee_type, grantee_id, permission FROM permission_delegations
              WHERE revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)'
            . ($only === null ? '' : " AND ((grantee_type = 'role'" . $theirs . ') OR (grantee_type <> \'role\' AND grantee_id = ' . $only . '))'),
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
            'SELECT DISTINCT tenant_id, role_id, profile_id FROM resource_role_assignments WHERE '
            . ($only === null ? '1 = 1' : '(profile_id IS NULL' . $theirs . ') OR profile_id = ' . $only)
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
